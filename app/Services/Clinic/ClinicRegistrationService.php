<?php

declare(strict_types=1);

namespace App\Services\Clinic;

use App\DTOs\Clinic\ClinicRegistrationIntentData;
use App\Notifications\ClinicRegistrationConfirmationNotification;
use App\Repositories\Contracts\ClinicRegistrationIntentRepositoryInterface;
use App\Services\Mail\DeliverabilityGuard;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

/**
 * Registra a intenção de cadastro vinda do formulário público e pede a
 * confirmação do endereço informado.
 *
 * Nada de clínica, usuário ou papel nasce aqui: o cadastro só guarda o que foi
 * informado e o aceite dos termos. Quem cria o tenant é a confirmação do link.
 */
class ClinicRegistrationService
{
    private const TOKEN_LENGTH = 64;

    public function __construct(
        private readonly ClinicRegistrationIntentRepositoryInterface $intents,
        private readonly DeliverabilityGuard $deliverability,
    ) {}

    public function register(string $clinicName, string $ownerName, string $email, string $acceptedFromIp): void
    {
        $token = Str::random(self::TOKEN_LENGTH);
        $expireHours = (int) config('auth.registration_intent_expire_hours');

        $intent = $this->intents->create(new ClinicRegistrationIntentData(
            clinicName: $clinicName,
            ownerName: $ownerName,
            email: $email,
            token: $token,
            termsVersion: (string) config('legal.terms_version'),
            termsAcceptedIp: $acceptedFromIp,
            termsAcceptedAt: now(),
            expiresAt: now()->addHours($expireHours),
        ));

        $this->sendConfirmation($intent->email, $clinicName, $token, $expireHours);
    }

    /**
     * O endereço vem da intenção já gravada, que é quem canoniza o que foi
     * digitado. Endereço bloqueado por devolução não recebe nova tentativa, e o
     * cadastro segue adiante: quem se cadastra não fica sabendo o que o provedor
     * registrou sobre aquele endereço.
     */
    private function sendConfirmation(string $address, string $clinicName, string $token, int $expireHours): void
    {
        $notification = new ClinicRegistrationConfirmationNotification($token, $clinicName, $address, $expireHours);

        if (! $this->deliverability->allows($address, $notification::class)) {
            return;
        }

        Notification::route('mail', $address)->notify($notification);
    }
}
