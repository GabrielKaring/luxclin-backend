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
 * Registra a intenção de cadastro vinda do formulário público, pede a
 * confirmação do endereço informado e, quando o link é aberto, a confirma.
 *
 * O registro não cria clínica, usuário nem papel: só guarda o que foi informado
 * e o aceite dos termos. Quem cria o tenant é a confirmação do link.
 */
class ClinicRegistrationService
{
    private const TOKEN_LENGTH = 64;

    public function __construct(
        private readonly ClinicRegistrationIntentRepositoryInterface $intents,
        private readonly DeliverabilityGuard $deliverability,
        private readonly ClinicProvisioningService $provisioning,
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

    public function confirm(string $token): ?string
    {
        $intent = $this->intents->findByToken($token);

        if ($intent === null) {
            return null;
        }

        return $this->provisioning->provisionConfirmedRegistration(
            $intent->clinic_name,
            $intent->owner_name,
            $intent->email,
        );
    }

    private function sendConfirmation(string $address, string $clinicName, string $token, int $expireHours): void
    {
        $notification = new ClinicRegistrationConfirmationNotification($token, $clinicName, $address, $expireHours);

        if (! $this->deliverability->allows($address, $notification::class)) {
            return;
        }

        Notification::route('mail', $address)->notify($notification);
    }
}
