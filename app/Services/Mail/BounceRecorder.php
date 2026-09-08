<?php

declare(strict_types=1);

namespace App\Services\Mail;

use App\Enums\BounceClassification;
use App\Models\UndeliverableAddress;
use App\Repositories\Contracts\UndeliverableAddressRepositoryInterface;
use App\Support\Email;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Traduz o evento do provedor em bloqueio de endereço.
 *
 * Três decisões moram aqui. O **prazo**: devolução permanente e reclamação de
 * spam bloqueiam sem prazo, porque caixa inexistente não volta a existir e quem
 * marcou como spam não deve voltar a receber; transitória e indeterminada
 * bloqueiam com prazo, porque caixa cheia volta a receber. A **precedência**:
 * bloqueio sem prazo nunca é rebaixado por evento com prazo, e prazo só é
 * estendido, nunca encurtado. A **idempotência**: o provedor reentrega o evento
 * que não recebeu 200, e a marca de visto é reivindicada antes de gravar e
 * devolvida quando a gravação falha, senão a falha perde o bloqueio para sempre.
 */
class BounceRecorder
{
    /** Precisa cobrir a janela de reentrega do provedor, que é de horas. */
    private const SEEN_EVENT_TTL_HOURS = 24;

    public function __construct(
        private readonly UndeliverableAddressRepositoryInterface $addresses,
    ) {}

    /**
     * @param  list<string>  $recipients
     */
    public function record(string $eventId, string $type, array $recipients, ?string $bounceType): void
    {
        $classification = $this->classificationFor($type, $bounceType);

        if ($classification === null) {
            return;
        }

        if (! $this->claimEvent($eventId)) {
            Log::info('Evento de entregabilidade reentregue pelo provedor, ignorado.', [
                'event_id' => $eventId,
                'type' => $type,
            ]);

            return;
        }

        try {
            // Uma transação para o evento inteiro, com leitura travada por
            // endereço: dois eventos em rajada para o mesmo endereço não são
            // deduplicados pela marca, que é por evento, e sem o lock o
            // transitório sobrescreveria o permanente que acabou de entrar.
            // A transação também evita deixar metade dos destinatários gravada
            // quando a escrita falha no meio do laço.
            DB::transaction(function () use ($eventId, $type, $recipients, $classification): void {
                foreach ($recipients as $recipient) {
                    $this->block($eventId, $type, $recipient, $classification);
                }
            });
        } catch (Throwable $e) {
            // A marca é devolvida para que a reentrega do provedor tenha efeito:
            // sem isso o evento vira "visto" sem nunca ter bloqueado nada.
            $this->releaseEvent($eventId);

            throw $e;
        }
    }

    private function block(string $eventId, string $type, string $recipient, BounceClassification $classification): void
    {
        $address = Email::normalize($recipient);
        $blockedUntil = $this->deadlineFor($classification);
        $existing = $this->addresses->find($address, lock: true);

        if ($this->existingPrevails($existing, $blockedUntil)) {
            Log::info('Bloqueio mantido: o registro atual é mais forte que o evento recebido.', [
                'event_id' => $eventId,
                'type' => $type,
                'recipient' => $address,
                'kept' => $existing->classification->value,
                'kept_until' => $existing->blocked_until?->toIso8601String(),
            ]);

            return;
        }

        $this->addresses->record($address, $classification, $blockedUntil);

        Log::warning('Endereço marcado como não entregável.', [
            'event_id' => $eventId,
            'type' => $type,
            'recipient' => $address,
            'classification' => $classification->value,
            'blocked_until' => $blockedUntil?->toIso8601String(),
        ]);
    }

    /**
     * Nulo quando o evento não é de entregabilidade e deve ser ignorado.
     *
     * Campo de classificação ausente ou desconhecido cai em indeterminado, que
     * é o tratamento menos destrutivo, e não em permanente.
     */
    private function classificationFor(string $type, ?string $bounceType): ?BounceClassification
    {
        return match ($type) {
            'email.complained' => BounceClassification::Permanent,
            'email.bounced' => match (mb_strtolower((string) $bounceType)) {
                'permanent' => BounceClassification::Permanent,
                'transient' => BounceClassification::Transient,
                default => BounceClassification::Undetermined,
            },
            default => null,
        };
    }

    private function deadlineFor(BounceClassification $classification): ?Carbon
    {
        if ($classification === BounceClassification::Permanent) {
            return null;
        }

        return now()->addHours((int) config('mail.deliverability.transient_block_hours'));
    }

    /**
     * O registro atual vence quando bloqueia sem prazo e o evento novo traz
     * prazo, ou quando o prazo atual vai além do novo. Sem essa regra, um
     * evento transitório rebaixaria um bloqueio permanente, e o endereço de
     * quem reclamou de spam voltaria a receber depois do prazo.
     */
    private function existingPrevails(?UndeliverableAddress $existing, ?Carbon $blockedUntil): bool
    {
        if ($existing === null) {
            return false;
        }

        if ($blockedUntil === null) {
            return false;
        }

        return $existing->blocked_until === null
            || $existing->blocked_until->greaterThanOrEqualTo($blockedUntil);
    }

    private function claimEvent(string $eventId): bool
    {
        return Cache::add($this->eventKey($eventId), true, now()->addHours(self::SEEN_EVENT_TTL_HOURS));
    }

    private function releaseEvent(string $eventId): void
    {
        Cache::forget($this->eventKey($eventId));
    }

    private function eventKey(string $eventId): string
    {
        return 'mail:bounce-event:'.$eventId;
    }
}
