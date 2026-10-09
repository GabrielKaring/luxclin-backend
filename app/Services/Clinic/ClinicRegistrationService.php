<?php

declare(strict_types=1);

namespace App\Services\Clinic;

use App\DTOs\Clinic\ClinicRegistrationIntentData;
use App\Jobs\ProcessClinicRegistration;
use App\Notifications\ClinicRegistrationAccountExistsNotification;
use App\Notifications\ClinicRegistrationConfirmationNotification;
use App\Repositories\Contracts\ClinicRegistrationIntentRepositoryInterface;
use App\Repositories\Contracts\UserRepositoryInterface;
use App\Services\Mail\DeliverabilityGuard;
use App\Support\Email;
use Carbon\CarbonInterface;
use Illuminate\Notifications\Notification as BaseNotification;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

/**
 * Registra a intenção de cadastro vinda do formulário público, pede a
 * confirmação do endereço informado e, quando o link é aberto, a confirma.
 */
class ClinicRegistrationService
{
    private const TOKEN_LENGTH = 64;

    public function __construct(
        private readonly ClinicRegistrationIntentRepositoryInterface $intents,
        private readonly UserRepositoryInterface $users,
        private readonly DeliverabilityGuard $deliverability,
        private readonly ClinicProvisioningService $provisioning,
    ) {}

    public function register(string $clinicName, string $ownerName, string $email, string $acceptedFromIp): void
    {
        ProcessClinicRegistration::dispatch($clinicName, $ownerName, $email, $acceptedFromIp, now());
    }

    public function process(string $clinicName, string $ownerName, string $email, string $acceptedFromIp, CarbonInterface $acceptedAt): void
    {
        $address = Email::normalize($email);

        if ($this->users->emailExistsIncludingTrashed($address)) {
            $this->send($address, new ClinicRegistrationAccountExistsNotification($address));

            return;
        }

        $token = Str::random(self::TOKEN_LENGTH);
        $expireHours = (int) config('auth.registration_intent_expire_hours');

        $this->intents->create(new ClinicRegistrationIntentData(
            clinicName: $clinicName,
            ownerName: $ownerName,
            email: $address,
            token: $token,
            termsVersion: (string) config('legal.terms_version'),
            termsAcceptedIp: $acceptedFromIp,
            termsAcceptedAt: $acceptedAt,
            expiresAt: $acceptedAt->copy()->addHours($expireHours),
        ));

        $this->send($address, new ClinicRegistrationConfirmationNotification($token, $clinicName, $address, $expireHours));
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

    private function send(string $address, BaseNotification $notification): void
    {
        if (! $this->deliverability->allows($address, $notification::class)) {
            return;
        }

        Notification::route('mail', $address)->notify($notification);
    }
}
