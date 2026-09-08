<?php

declare(strict_types=1);

namespace App\Services\Mail;

use App\Support\Email;
use Illuminate\Support\Facades\Log;

/**
 * Extrai os destinatários do evento do provedor.
 */
class WebhookRecipients
{
    private const MAX_LENGTH = 255;

    private const SAMPLE_LENGTH = 60;

    /**
     * @return list<string>
     */
    public function extract(string $eventId, mixed $to): array
    {
        $candidates = is_array($to) ? $to : [$to];
        $addresses = [];

        foreach ($candidates as $candidate) {
            if (! is_string($candidate)) {
                $this->reportDiscard($eventId, $candidate);

                continue;
            }

            $found = $this->addressesIn($candidate);

            if ($found === []) {
                $this->reportDiscard($eventId, $candidate);

                continue;
            }

            foreach ($found as $address) {
                $addresses[Email::normalize($address)] = $address;
            }
        }

        return array_values($addresses);
    }

    private function addressesIn(string $value): array
    {
        $parts = array_map(
            fn (string $part): string => $this->insideAngles($part),
            explode(',', $value),
        );

        return $this->valid($parts);
    }

    private function insideAngles(string $part): string
    {
        if (preg_match('/<([^<>]+)>/', $part, $matches) === 1) {
            return $matches[1];
        }

        return $part;
    }

    /**
     * @param  list<string>  $candidates
     * @return list<string>
     */
    private function valid(array $candidates): array
    {
        $valid = [];

        foreach ($candidates as $candidate) {
            $address = trim($candidate);

            if (mb_strlen($address) > self::MAX_LENGTH) {
                continue;
            }

            if (filter_var($address, FILTER_VALIDATE_EMAIL) !== false) {
                $valid[] = $address;
            }
        }

        return $valid;
    }

    /**
     * O contexto carrega a forma do valor, e não só o evento: é isso que
     * permite descobrir como o provedor manda o campo de verdade.
     */
    private function reportDiscard(string $eventId, mixed $candidate): void
    {
        Log::info('Destinatário ilegível no evento de entregabilidade, descartado.', [
            'event_id' => $eventId,
            'type' => get_debug_type($candidate),
            'length' => is_string($candidate) ? mb_strlen($candidate) : null,
            'sample' => is_string($candidate) ? mb_substr($candidate, 0, self::SAMPLE_LENGTH) : null,
        ]);
    }
}
