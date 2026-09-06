<?php

declare(strict_types=1);

namespace App\Services\Mail;

use App\Support\Email;
use Illuminate\Support\Facades\Log;

/**
 * Extrai os destinatários do evento do provedor.
 *
 * Existe porque a forma do campo é imposta de fora: o provedor pode mandar uma
 * string única, uma lista, o formato com nome (`Maria <maria@x.com>`) ou vários
 * endereços numa string só. Recusar o que não se reconhece custaria caro,
 * porque 4xx em evento legítimo faz o provedor reentregar em laço para sempre;
 * então o que não dá para ler é descartado **com a forma registrada**, e o
 * evento segue como recebido. O registro é o que torna a degradação
 * observável: descarte silencioso nunca ensina qual é a forma real.
 */
class WebhookRecipients
{
    /** Teto da coluna `undeliverable_addresses.address`. */
    private const MAX_LENGTH = 255;

    /** Quanto do valor ilegível vai para o log, para não despejar payload inteiro. */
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
                // A chave é a forma canônica: sem isso `Joao@x.com` e
                // `joao@x.com` no mesmo evento atravessam como dois
                // destinatários e o mesmo endereço é gravado duas vezes.
                $addresses[Email::normalize($address)] = $address;
            }
        }

        return array_values($addresses);
    }

    /**
     * Aceita o endereço puro, o formato com nome, e a mistura dos dois numa
     * string só.
     *
     * A ordem importa: separa por vírgula **primeiro** e só então extrai o par
     * de sinais de cada parte. Fazer o contrário deixa o caminho da vírgula
     * inalcançável quando existe qualquer `Nome <endereço>` no valor, e aí o
     * endereço puro da mesma string desaparece sem nem passar pelo registro de
     * descarte, porque a extração encontrou algo.
     *
     * @return list<string>
     */
    private function addressesIn(string $value): array
    {
        $parts = array_map(
            fn (string $part): string => $this->insideAngles($part),
            explode(',', $value),
        );

        return $this->valid($parts);
    }

    /**
     * O endereço entre sinais, quando a parte vem no formato com nome; a parte
     * inteira, quando não vem.
     */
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
