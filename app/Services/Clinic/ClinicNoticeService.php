<?php

declare(strict_types=1);

namespace App\Services\Clinic;

use App\DTOs\Clinic\NoticeRecipients;
use App\Enums\ClinicNotice;
use App\Enums\NoticeDelivery;
use App\Enums\OperatorAlertType;
use App\Models\Clinic;
use App\Models\ClinicNoticeMark;
use App\Repositories\Contracts\ClinicNoticeMarkRepositoryInterface;
use App\Repositories\Contracts\ClinicRepositoryInterface;
use App\Services\Observability\OperatorAlerter;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

// Um aviso por marco e ciclo: decide com a clínica travada, despacha fora da transação e grava a marca
// depois. Falha antes do despacho não deixa nem e-mail nem marca; falha ao gravar a marca, ou dois despachos
// simultâneos, deixam e-mail sem marca. O aviso de evento que não sai fica pendente para a rotina tentar de
// novo. Nenhuma falha daqui chega a quem chamou.
class ClinicNoticeService
{
    public function __construct(
        private readonly ClinicRepositoryInterface $clinics,
        private readonly ClinicNoticeMarkRepositoryInterface $marks,
        private readonly ClinicRecipientService $recipients,
        private readonly OperatorAlerter $alerter,
    ) {}

    public function marked(string $clinicId, ClinicNotice $notice, string $cycleKey): bool
    {
        return $this->marks->exists($clinicId, $notice, $cycleKey);
    }

    // O aviso sai depois do commit de quem chamou: a fila não espera o commit, e o aviso de uma mudança
    // desfeita não pode sair. O $payload é o que remonta o aviso na nova tentativa.
    public function sendAfterCommit(string $clinicId, ClinicNotice $notice, string $cycleKey, array $payload, Closure $compose): void
    {
        DB::afterCommit(function () use ($clinicId, $notice, $cycleKey, $payload, $compose): void {
            $this->attempt($clinicId, $notice, $cycleKey, $compose, fn () => $this->holdForRetry($clinicId, $notice, $cycleKey, $payload));
        });
    }

    // $compose recebe a clínica travada e devolve a notificação, ou null quando o aviso não é mais devido.
    public function send(string $clinicId, ClinicNotice $notice, string $cycleKey, Closure $compose): NoticeDelivery
    {
        return $this->attempt($clinicId, $notice, $cycleKey, $compose, null);
    }

    // Uma nova tentativa por dia: o que já foi tentado hoje espera o dia seguinte.
    public function pendingRetries(CarbonInterface $now): Collection
    {
        return $this->marks->pendingAttemptedBefore($now->copy()->startOfDay());
    }

    // $composerFor recebe o payload e devolve o $compose. O payload é relido com a clínica travada, onde cada
    // evento o grava: um evento novo depois da leitura da rotina vale, e a falha não regrava o payload.
    public function retry(ClinicNoticeMark $pending, Closure $composerFor): NoticeDelivery
    {
        [$clinicId, $notice, $cycleKey] = [$pending->clinic_id, $pending->notice, $pending->cycle_key];

        $delivery = $this->attempt(
            $clinicId,
            $notice,
            $cycleKey,
            function (Clinic $clinic) use ($clinicId, $notice, $cycleKey, $composerFor): ?Notification {
                $payload = $this->marks->pendingPayload($clinicId, $notice, $cycleKey);

                return $payload === null ? null : $composerFor($payload)($clinic);
            },
            fn () => $this->holdForRetry($clinicId, $notice, $cycleKey, null),
        );

        if ($delivery === NoticeDelivery::Skipped) {
            $this->marks->release($pending);
        }

        return $delivery;
    }

    private function attempt(string $clinicId, ClinicNotice $notice, string $cycleKey, Closure $compose, ?Closure $holdForRetry): NoticeDelivery
    {
        try {
            $delivery = $this->deliver($clinicId, $notice, $cycleKey, $compose);
            $retryable = $delivery === NoticeDelivery::Undelivered;
        } catch (Throwable $e) {
            Log::error('Aviso por e-mail à clínica não enviado.', [
                'clinic_id' => $clinicId,
                'notice' => $notice->value,
                'cycle_key' => $cycleKey,
                'exception' => $e,
            ]);

            [$delivery, $retryable] = [NoticeDelivery::Failed, true];
        }

        if ($retryable && $holdForRetry !== null) {
            $holdForRetry();
        }

        return $delivery;
    }

    private function deliver(string $clinicId, ClinicNotice $notice, string $cycleKey, Closure $compose): NoticeDelivery
    {
        $chosen = DB::transaction(function () use ($clinicId, $notice, $cycleKey, $compose): ?array {
            $clinic = $this->clinics->findForUpdate($clinicId);

            if ($clinic === null || $this->marks->sent($clinicId, $notice, $cycleKey)) {
                return null;
            }

            $notification = $compose($clinic);

            return $notification === null ? null : [$notification, $this->recipients->noticeRecipients($clinicId)];
        });

        if ($chosen === null) {
            return NoticeDelivery::Skipped;
        }

        [$notification, $recipients] = $chosen;

        if ($recipients === null) {
            $this->alertUndelivered($clinicId, $notice);

            return NoticeDelivery::Undelivered;
        }

        return $this->dispatch($clinicId, $notice, $cycleKey, $notification, $recipients);
    }

    private function dispatch(string $clinicId, ClinicNotice $notice, string $cycleKey, Notification $notification, NoticeRecipients $recipients): NoticeDelivery
    {
        $delivered = 0;

        try {
            foreach ($recipients->users as $user) {
                $delivered += $user->notify($notification) ? 1 : 0;
            }
        } catch (Throwable $e) {
            if ($delivered === 0) {
                throw $e;
            }

            Log::error('Aviso por e-mail à clínica despachado só a parte dos destinatários: os demais ficam sem ele, para não repetir a quem já recebeu.', [
                'clinic_id' => $clinicId,
                'notice' => $notice->value,
                'cycle_key' => $cycleKey,
                'exception' => $e,
            ]);

            return $this->record($clinicId, $notice, $cycleKey, $delivered, $recipients->admin, NoticeDelivery::Failed);
        }

        if ($delivered === 0) {
            Log::warning('Aviso por e-mail à clínica não despachado: os destinatários escolhidos deixaram de receber e-mail.', [
                'clinic_id' => $clinicId,
                'notice' => $notice->value,
            ]);

            return NoticeDelivery::Undelivered;
        }

        return $this->record($clinicId, $notice, $cycleKey, $delivered, $recipients->admin, $recipients->admin ? NoticeDelivery::SentToAdmin : NoticeDelivery::Sent);
    }

    private function record(string $clinicId, ClinicNotice $notice, string $cycleKey, int $delivered, bool $toAdmin, NoticeDelivery $delivery): NoticeDelivery
    {
        try {
            $recorded = DB::transaction(function () use ($clinicId, $notice, $cycleKey, $delivered, $toAdmin): bool {
                $this->clinics->findForUpdate($clinicId);

                return $this->marks->record($clinicId, $notice, $cycleKey, $delivered, $toAdmin, now());
            });
        } catch (Throwable $e) {
            Log::error('Aviso por e-mail à clínica despachado sem marca: ele pode sair de novo.', [
                'clinic_id' => $clinicId,
                'notice' => $notice->value,
                'cycle_key' => $cycleKey,
                'exception' => $e,
            ]);

            return NoticeDelivery::Failed;
        }

        if (! $recorded) {
            Log::warning('Aviso por e-mail à clínica despachado duas vezes: outro despacho do mesmo aviso gravou a marca antes.', [
                'clinic_id' => $clinicId,
                'notice' => $notice->value,
                'cycle_key' => $cycleKey,
            ]);
        }

        return $delivery;
    }

    private function holdForRetry(string $clinicId, ClinicNotice $notice, string $cycleKey, ?array $payload): void
    {
        try {
            $abandoned = DB::transaction(function () use ($clinicId, $notice, $cycleKey, $payload): ?ClinicNoticeMark {
                if ($this->clinics->findForUpdate($clinicId) === null) {
                    return null;
                }

                $pending = $this->marks->recordAttempt($clinicId, $notice, $cycleKey, $payload, now());

                if ($pending === null || $pending->attempts < (int) config('billing.notices.max_attempts')) {
                    return null;
                }

                $this->marks->abandon($pending, now());

                return $pending;
            });
        } catch (Throwable $e) {
            Log::error('Aviso por e-mail à clínica sem nova tentativa: a pendência não foi gravada.', [
                'clinic_id' => $clinicId,
                'notice' => $notice->value,
                'cycle_key' => $cycleKey,
                'exception' => $e,
            ]);

            return;
        }

        if ($abandoned !== null) {
            $this->alertAbandoned($abandoned);
        }
    }

    private function alertUndelivered(string $clinicId, ClinicNotice $notice): void
    {
        $this->alerter->alert(
            OperatorAlertType::ClinicNoticeUndelivered,
            $clinicId.':'.$notice->value,
            "Aviso por e-mail à clínica não enviado ({$notice->label()}): nenhum owner ou admin ativo recebe e-mail. Conferir os usuários da clínica e os endereços devolvidos.",
            ['clinic_id' => $clinicId, 'notice' => $notice->value],
        );
    }

    private function alertAbandoned(ClinicNoticeMark $mark): void
    {
        $this->alerter->alert(
            OperatorAlertType::ClinicNoticeAbandoned,
            $mark->clinic_id.':'.$mark->notice->value.':'.$mark->cycle_key,
            "Aviso por e-mail à clínica abandonado ({$mark->notice->label()}): não saiu em {$mark->attempts} tentativas e não será tentado de novo. Conferir o log, os usuários da clínica e a configuração de e-mail.",
            ['clinic_id' => $mark->clinic_id, 'notice' => $mark->notice->value, 'cycle_key' => $mark->cycle_key, 'attempts' => $mark->attempts],
        );
    }
}
