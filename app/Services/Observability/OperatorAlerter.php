<?php

declare(strict_types=1);

namespace App\Services\Observability;

use App\Enums\OperatorAlertType;
use App\Notifications\OperatorAlertNotification;
use App\Services\Mail\DeliverabilityGuard;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

class OperatorAlerter
{
    private const CACHE_PREFIX = 'operator-alert:';

    public function __construct(
        private readonly DeliverabilityGuard $deliverability,
    ) {}

    /**
     * @param  string  $target  O que o alerta identifica (id da clínica, do evento); compõe a chave da janela.
     * @param  array<string, string|int|null>  $context  Sem dado pessoal: vai para o log e para o e-mail.
     * @return bool falso quando o alerta caiu na janela de um anterior
     */
    public function alert(OperatorAlertType $type, string $target, string $description, array $context = []): bool
    {
        if (! $this->isFirstInWindow($type, $target)) {
            return false;
        }

        Log::error($description, ['alert' => $type->value, ...$context]);

        $this->mail($type, $description, $context);

        return true;
    }

    /**
     * Cache fora do ar não pode calar o alerta: na dúvida, ele sai.
     */
    private function isFirstInWindow(OperatorAlertType $type, string $target): bool
    {
        try {
            return Cache::add(
                self::CACHE_PREFIX.$type->value.':'.$target,
                true,
                now()->addMinutes($type->throttleMinutes()),
            );
        } catch (Throwable $e) {
            Log::warning('Janela do alerta ao operador indisponível: alerta enviado sem ela.', [
                'alert' => $type->value,
                'exception' => $e,
            ]);

            return true;
        }
    }

    /**
     * @param  array<string, string|int|null>  $context
     */
    private function mail(OperatorAlertType $type, string $description, array $context): void
    {
        $address = trim((string) config('billing.operator_alert_email'));

        if ($address === '') {
            return;
        }

        try {
            $this->deliverability->notifyAddress($address, new OperatorAlertNotification($type, $description, $context));
        } catch (Throwable $e) {
            Log::error('Alerta ao operador não foi enfileirado para e-mail.', [
                'alert' => $type->value,
                'exception' => $e,
            ]);
        }
    }
}
