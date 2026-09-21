<?php

declare(strict_types=1);

namespace App\Rules;

use App\Services\Mail\Contracts\MxResolverInterface;
use App\Support\Email;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Log;

/**
 * Recusa endereço cujo domínio é reservado por RFC ou não publica servidor de e-mail.
 */
class DeliverableEmailDomain implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $domain = is_string($value) ? Email::domain($value) : null;

        if ($domain === null) {
            return;
        }

        if (Email::isReservedDomain($domain)) {
            Log::info('Endereço recusado na entrada: o domínio é reservado e não existe no DNS.', [
                'attribute' => $attribute,
                'domain' => $domain,
            ]);

            $fail("O domínio {$domain} é reservado por padrão e não recebe e-mail. Use um endereço real.");

            return;
        }

        $this->refuseDomainWithoutMailExchanger($attribute, $domain, $fail);
    }

    private function refuseDomainWithoutMailExchanger(string $attribute, string $domain, Closure $fail): void
    {
        $hasMx = app(MxResolverInterface::class)->hasMailExchanger($domain);

        if ($hasMx === null) {
            Log::warning('Domínio de e-mail aceito sem confirmação de MX: a consulta de DNS não concluiu.', [
                'attribute' => $attribute,
                'domain' => $domain,
            ]);

            return;
        }

        if (! $hasMx) {
            Log::info('Endereço recusado na entrada: o domínio não publica servidor de e-mail.', [
                'attribute' => $attribute,
                'domain' => $domain,
            ]);

            $fail("O domínio {$domain} não recebe e-mail. Confira se o endereço está escrito corretamente.");
        }
    }
}
