<?php

declare(strict_types=1);

namespace App\Services\Mail;

use App\Models\UndeliverableAddress;
use App\Repositories\Contracts\UndeliverableAddressRepositoryInterface;
use App\Support\Email;
use Illuminate\Support\Facades\Log;

/**
 * Decide se um endereço ainda recebe e-mail transacional.
 *
 * A guarda roda **antes do despacho**, e não no envio: insistir com uma caixa
 * que o provedor já devolveu não entrega nada e queima a reputação do domínio,
 * derrubando junto os e-mails que não podem falhar, como redefinição de senha.
 *
 * Alcance: a guarda cobre `notify()` e `notifyNow()` do `User`, que são os
 * caminhos que o projeto usa. Despacho pela fachada `Notification::send()` ou
 * por rota anônima (`Notification::route()`) **não** passa por aqui; hoje não
 * existe chamador desses, e fechar essa porta exigiria decorar o dispatcher do
 * framework, que é decisão de arquitetura e não desta task.
 */
class DeliverabilityGuard
{
    public function __construct(
        private readonly UndeliverableAddressRepositoryInterface $addresses,
    ) {}

    /**
     * Consulta sem efeito: para quem precisa decidir antes de agir, como o
     * travamento de conta, que não pode travar sem conseguir avisar o dono.
     */
    public function blocking(string $address): ?UndeliverableAddress
    {
        return $this->addresses->blocking($address);
    }

    /**
     * Recusa registra o motivo no log e devolve falso. O chamador não recebe
     * exceção: e-mail bloqueado não pode derrubar a operação que o originou.
     */
    public function allows(string $address, string $notification): bool
    {
        $record = $this->blocking($address);

        if ($record === null) {
            return true;
        }

        Log::warning('E-mail transacional não despachado: endereço não entregável.', [
            'notification' => $notification,
            'recipient' => Email::normalize($address),
            'classification' => $record->classification->value,
            'blocked_until' => $record->blocked_until?->toIso8601String(),
        ]);

        return false;
    }
}
