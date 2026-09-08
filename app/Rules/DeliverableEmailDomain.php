<?php

declare(strict_types=1);

namespace App\Rules;

use App\Services\Mail\Contracts\MxResolverInterface;
use App\Support\Email;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Log;

/**
 * Recusa endereço cujo domínio não publica servidor de e-mail.
 */
class DeliverableEmailDomain implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            return;
        }

        $domain = Email::domain($value);

        if ($domain === null) {
            return;
        }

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
