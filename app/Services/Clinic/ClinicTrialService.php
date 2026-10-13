<?php

declare(strict_types=1);

namespace App\Services\Clinic;

use App\DTOs\Billing\ManualSubscriptionGrant;
use App\DTOs\Clinic\DeletionWarning;
use App\Enums\ClinicAccessStatus;
use App\Enums\ClinicRole;
use App\Enums\OperatorAlertType;
use App\Enums\TrialActivity;
use App\Enums\TrialFingerprintKind;
use App\Enums\TrialRoutineOutcome;
use App\Exceptions\ClinicTrialException;
use App\Models\Clinic;
use App\Models\User;
use App\Notifications\TrialDeletionWarningNotification;
use App\Repositories\Contracts\ClinicRepositoryInterface;
use App\Repositories\Contracts\TrialAuditRepositoryInterface;
use App\Repositories\Contracts\UserRepositoryInterface;
use App\Services\Billing\ManualSubscriptionService;
use App\Services\Mail\DeliverabilityGuard;
use App\Services\Observability\OperatorAlerter;
use App\Support\Cnpj;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ClinicTrialService
{
    public function __construct(
        private readonly ClinicRepositoryInterface $clinics,
        private readonly TrialAuditRepositoryInterface $audit,
        private readonly UserRepositoryInterface $users,
        private readonly DeliverabilityGuard $deliverability,
        private readonly OperatorAlerter $alerter,
        private readonly TrialFingerprintService $fingerprints,
        private readonly ManualSubscriptionService $manualSubscriptions,
    ) {}

    public function start(Clinic $clinic, string $ownerEmail): Clinic
    {
        $reused = $this->reusedFingerprint($clinic, $ownerEmail);

        if ($reused !== null) {
            return $this->deny($clinic, $reused);
        }

        return $this->transition($clinic, TrialActivity::Started, [
            'access_status' => ClinicAccessStatus::Trial,
            'trial_ends_at' => now()->addDays((int) config('trial.duration_days')),
        ]);
    }

    public function documentInformed(Clinic $clinic): Clinic
    {
        return DB::transaction(function () use ($clinic): Clinic {
            $this->fingerprints->remember($clinic->id, TrialFingerprintKind::Document, $clinic->document);

            if (! $this->fingerprints->usedByAnotherClinic(TrialFingerprintKind::Document, $clinic->document, $clinic->id)) {
                return $clinic;
            }

            $locked = $this->clinics->findForUpdate($clinic->id);

            if ($locked === null || $this->effectiveStatus($locked) !== ClinicAccessStatus::Trial) {
                return $clinic;
            }

            return $this->deny($locked, TrialFingerprintKind::Document);
        });
    }

    private function reusedFingerprint(Clinic $clinic, string $ownerEmail): ?TrialFingerprintKind
    {
        if ($this->fingerprints->usedByAnotherClinic(TrialFingerprintKind::Email, $ownerEmail, $clinic->id)) {
            return TrialFingerprintKind::Email;
        }

        if ($this->fingerprints->usedByAnotherClinic(TrialFingerprintKind::Document, $clinic->document, $clinic->id)) {
            return TrialFingerprintKind::Document;
        }

        return null;
    }

    private function deny(Clinic $clinic, TrialFingerprintKind $reused): Clinic
    {
        return $this->transition($clinic, TrialActivity::Denied, [
            'access_status' => ClinicAccessStatus::TrialExpired,
            'trial_ends_at' => now(),
        ], $reused);
    }

    public function convert(string $document, ManualSubscriptionGrant $grant): Clinic
    {
        $document = Cnpj::normalize($document);

        return DB::transaction(function () use ($document, $grant): Clinic {
            $clinic = $this->clinics->findByDocumentForUpdate($document);

            if ($clinic === null) {
                throw ClinicTrialException::clinicNotFound($document);
            }

            if (! $clinic->access_status->isConvertible()) {
                throw ClinicTrialException::notInTrial($clinic);
            }

            $clinic = $this->transition($clinic, TrialActivity::Converted, [
                'access_status' => ClinicAccessStatus::Active,
                'trial_deletion_warned_at' => null,
            ]);

            $this->manualSubscriptions->grantTo($clinic, $grant);

            return $clinic;
        });
    }

    public function accessOf(Clinic $clinic): ClinicAccess
    {
        $status = $this->effectiveStatus($clinic);

        return match ($status) {
            ClinicAccessStatus::Trial => new ClinicAccess($status, $clinic->trial_ends_at, null),
            ClinicAccessStatus::TrialExpired => new ClinicAccess($status, $clinic->trial_ends_at, $this->deletionAt($clinic)),
            ClinicAccessStatus::Active => new ClinicAccess($status, null, null),
        };
    }

    public function allowsWrites(Clinic $clinic): bool
    {
        return $this->effectiveStatus($clinic)->allowsWrites();
    }

    private function effectiveStatus(Clinic $clinic): ClinicAccessStatus
    {
        return match ($clinic->access_status) {
            ClinicAccessStatus::Trial => $clinic->trial_ends_at?->isFuture() === false
                ? ClinicAccessStatus::TrialExpired
                : ClinicAccessStatus::Trial,
            ClinicAccessStatus::TrialExpired, ClinicAccessStatus::Active => $clinic->access_status,
        };
    }

    /**
     * @return list<string>
     */
    public function idsDueForExpiration(CarbonInterface $now): array
    {
        return $this->clinics->trialIdsEndedBy($now);
    }

    /**
     * @return list<string>
     */
    public function idsDueForDeletionWarning(CarbonInterface $now): array
    {
        return $this->clinics->expiredTrialIdsAwaitingWarning($this->warningCutoff($now));
    }

    /**
     * Fim de teste até o qual o aviso de eliminação já é devido.
     */
    private function warningCutoff(CarbonInterface $now): CarbonInterface
    {
        return $now->copy()->subDays($this->purgeAfterDays() - $this->warningDays());
    }

    /**
     * @return list<string>
     */
    public function idsDueForPurge(CarbonInterface $now): array
    {
        return $this->clinics->expiredTrialIdsWarnedBy(
            $now->copy()->subDays($this->purgeAfterDays()),
            $now->copy()->subDays($this->warningDays()),
        );
    }

    /**
     * Relê a clínica com lock: uma conversão entre a seleção e a gravação vence.
     */
    public function expire(string $clinicId, CarbonInterface $now): bool
    {
        return DB::transaction(function () use ($clinicId, $now): bool {
            $clinic = $this->clinics->findForUpdate($clinicId);

            if ($clinic === null || ! $this->isDueForExpiration($clinic, $now)) {
                return false;
            }

            $this->transition($clinic, TrialActivity::Expired, [
                'access_status' => ClinicAccessStatus::TrialExpired,
            ]);

            return true;
        });
    }

    public function warnDeletion(string $clinicId, CarbonInterface $now): TrialRoutineOutcome
    {
        $chosen = DB::transaction(
            fn (): TrialRoutineOutcome|DeletionWarning => $this->chooseDeletionWarning($clinicId, $now),
        );

        if ($chosen === TrialRoutineOutcome::Retained) {
            $this->alertRetention($clinicId);
        }

        if ($chosen instanceof TrialRoutineOutcome) {
            return $chosen;
        }

        if (! $this->dispatchDeletionWarning($chosen, $now)) {
            return TrialRoutineOutcome::Unchanged;
        }

        return DB::transaction(
            fn (): TrialRoutineOutcome => $this->recordDeletionWarning($clinicId, $now, $chosen->outcome),
        );
    }

    /**
     * Clínica cujo aviso de eliminação já devia ter saído e que não tem owner nem admin
     * ativo que receba e-mail. Sem o aviso ela nunca é eliminada.
     *
     * @return list<Clinic>
     */
    public function retainedForLackOfRecipient(CarbonInterface $now): array
    {
        return $this->clinics->expiredTrialsAwaitingWarning($this->warningCutoff($now))
            ->reject(fn (Clinic $clinic): bool => $this->deletionWarningRecipient($clinic) !== null)
            ->values()
            ->all();
    }

    private function chooseDeletionWarning(string $clinicId, CarbonInterface $now): TrialRoutineOutcome|DeletionWarning
    {
        $clinic = $this->clinics->findForUpdate($clinicId);

        if ($clinic === null || ! $this->isDueForDeletionWarning($clinic, $now)) {
            return TrialRoutineOutcome::Unchanged;
        }

        $recipient = $this->deletionWarningRecipient($clinic);

        if ($recipient === null) {
            Log::warning('Clínica com teste vencido sem owner ou admin ativo que receba e-mail: aviso de eliminação não enviado, clínica retida.', [
                'clinic_id' => $clinic->id,
            ]);

            return TrialRoutineOutcome::Retained;
        }

        return new DeletionWarning($clinic, $recipient['user'], $recipient['outcome']);
    }

    /**
     * A data prometida sai do mesmo instante que vira a marca: com `trial_deletion_warned_at = $now`,
     * o `deletionAt` da clínica é exatamente o que o e-mail diz.
     *
     * @return bool falso quando a guarda de entregabilidade descartou o endereço depois da escolha
     */
    private function dispatchDeletionWarning(DeletionWarning $warning, CarbonInterface $now): bool
    {
        $clinic = $warning->clinic;

        return $warning->recipient->notify(new TrialDeletionWarningNotification(
            $clinic->name,
            $this->deletionDate($clinic->trial_ends_at, $now),
            $clinic->timezone,
            $warning->recipient->email,
        ));
    }

    /**
     * Uma conversão entre o despacho e a gravação vence: o e-mail já saiu, mas a clínica
     * convertida não recebe marca de eliminação.
     */
    private function recordDeletionWarning(string $clinicId, CarbonInterface $now, TrialRoutineOutcome $outcome): TrialRoutineOutcome
    {
        $clinic = $this->clinics->findForUpdate($clinicId);

        if ($clinic === null || ! $this->isDueForDeletionWarning($clinic, $now)) {
            Log::warning('Aviso de eliminação despachado, mas a clínica mudou antes da gravação: nada gravado.', [
                'clinic_id' => $clinicId,
            ]);

            return TrialRoutineOutcome::Unchanged;
        }

        $this->transition($clinic, TrialActivity::DeletionWarned, [
            'trial_deletion_warned_at' => $now,
        ]);

        return $outcome;
    }

    /**
     * Os owners ativos primeiro, do mais antigo para o mais novo; nenhum deles recebendo
     * e-mail, os admins ativos na mesma ordem. Desativado não entra: não consegue entrar
     * para exportar o que o aviso pede.
     *
     * @return array{user: User, outcome: TrialRoutineOutcome}|null
     */
    private function deletionWarningRecipient(Clinic $clinic): ?array
    {
        $owner = $this->firstReachable($clinic, ClinicRole::Owner);

        if ($owner !== null) {
            return ['user' => $owner, 'outcome' => TrialRoutineOutcome::Warned];
        }

        $admin = $this->firstReachable($clinic, ClinicRole::Admin);

        return $admin === null ? null : ['user' => $admin, 'outcome' => TrialRoutineOutcome::WarnedAdmin];
    }

    private function firstReachable(Clinic $clinic, ClinicRole $role): ?User
    {
        return $this->users->allByRoleInClinic($clinic->id, $role->value)->first(
            fn (User $user): bool => $user->is_active && $this->deliverability->blocking($user->email) === null,
        );
    }

    private function alertRetention(string $clinicId): void
    {
        $clinic = $this->clinics->find($clinicId);

        if ($clinic === null) {
            return;
        }

        $this->alerter->alert(
            OperatorAlertType::TrialClinicRetained,
            $clinic->id,
            'Clínica com teste vencido retida: nenhum owner ou admin ativo recebe e-mail, o aviso de eliminação não sai e ela não é eliminada. Lista em clinic:retained-trials.',
            [
                'clinic_id' => $clinic->id,
                'trial_ends_at' => $clinic->trial_ends_at?->toIso8601String(),
                'deletion_due_at' => $this->deletionAt($clinic)?->toIso8601String(),
            ],
        );
    }

    /**
     * O fim + purge_after_days entra na data efetiva mesmo depois do aviso: se o prazo
     * for aumentado depois de avisar, a eliminação respeita o prazo novo.
     */
    public function isDueForPurge(Clinic $clinic, CarbonInterface $now): bool
    {
        $deletionAt = $this->deletionAt($clinic);

        return $clinic->access_status === ClinicAccessStatus::TrialExpired
            && $clinic->trial_deletion_warned_at !== null
            && $deletionAt !== null
            && $deletionAt->lessThanOrEqualTo($now);
    }

    private function isDueForExpiration(Clinic $clinic, CarbonInterface $now): bool
    {
        return $clinic->access_status === ClinicAccessStatus::Trial
            && $clinic->trial_ends_at?->lessThanOrEqualTo($now) === true;
    }

    private function isDueForDeletionWarning(Clinic $clinic, CarbonInterface $now): bool
    {
        $deletionAt = $this->deletionAt($clinic);

        return $clinic->access_status === ClinicAccessStatus::TrialExpired
            && $clinic->trial_deletion_warned_at === null
            && $deletionAt !== null
            && $deletionAt->copy()->subDays($this->warningDays())->lessThanOrEqualTo($now);
    }

    private function deletionAt(Clinic $clinic): ?CarbonInterface
    {
        return $this->deletionDate($clinic->trial_ends_at, $clinic->trial_deletion_warned_at);
    }

    /**
     * Com aviso, a eliminação nunca acontece antes de `warning_days` depois dele, mesmo que o aviso atrase.
     */
    private function deletionDate(?CarbonInterface $trialEndsAt, ?CarbonInterface $warnedAt): ?CarbonInterface
    {
        $deletionAt = $trialEndsAt?->copy()->addDays($this->purgeAfterDays());

        if ($deletionAt === null || $warnedAt === null) {
            return $deletionAt;
        }

        return $deletionAt->max($warnedAt->copy()->addDays($this->warningDays()));
    }

    private function purgeAfterDays(): int
    {
        return (int) config('trial.purge_after_days');
    }

    private function warningDays(): int
    {
        return (int) config('trial.warning_days');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function transition(Clinic $clinic, TrialActivity $activity, array $data, ?TrialFingerprintKind $reused = null): Clinic
    {
        $from = $clinic->access_status;
        $clinic = $this->clinics->update($clinic, $data);

        $this->audit->recordTransition($clinic, $activity, $from, $reused);

        return $clinic;
    }
}
