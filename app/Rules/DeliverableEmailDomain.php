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
 *
 * Age **antes** do despacho, e é a metade que falta à defesa que age depois: o
 * registro de endereço não entregável só aprende com a devolução, e devolução
 * acumulada é justamente o que queima a reputação do domínio. Aqui o erro de
 * digitação morre no formulário, com o operador ainda olhando para o campo.
 *
 * Não substitui aquela defesa nem é substituída por ela: domínio válido com
 * caixa inexistente passa por aqui e só se revela na devolução.
 *
 * Consulta que não conclui **aceita** o endereço. Recusar por instabilidade de
 * rede alheia derrubaria o convite de quem digitou certo, e o custo de aceitar
 * é uma devolução que a outra metade da defesa já sabe tratar.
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
