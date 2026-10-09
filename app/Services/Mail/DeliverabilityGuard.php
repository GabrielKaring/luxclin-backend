<?php

declare(strict_types=1);

namespace App\Services\Mail;

use App\Models\UndeliverableAddress;
use App\Repositories\Contracts\UndeliverableAddressRepositoryInterface;
use App\Support\Email;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification as Notifier;

class DeliverabilityGuard
{
    public const BLOCKED_ADDRESS_MESSAGE = 'Este e-mail foi devolvido pelo provedor e não recebe mensagens. Confirme o endereço com a pessoa.';

    public function __construct(
        private readonly UndeliverableAddressRepositoryInterface $addresses,
    ) {}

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

    public function notifyAddress(string $address, Notification $notification): void
    {
        if (! $this->allows($address, $notification::class)) {
            return;
        }

        Notifier::route('mail', $address)->notify($notification);
    }
}
