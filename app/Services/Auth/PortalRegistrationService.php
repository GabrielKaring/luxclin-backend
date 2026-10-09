<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\DTOs\Portal\PortalRegistrationIntentData;
use App\Jobs\ProcessPortalRegistration;
use App\Notifications\PortalRegistrationAccountExistsNotification;
use App\Notifications\PortalRegistrationConfirmationNotification;
use App\Repositories\Contracts\ClinicRepositoryInterface;
use App\Repositories\Contracts\PortalRegistrationIntentRepositoryInterface;
use App\Repositories\Contracts\UserRepositoryInterface;
use App\Services\Clinic\ClinicTrialService;
use App\Services\Mail\DeliverabilityGuard;
use App\Support\Cpf;
use App\Support\Email;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PortalRegistrationService
{
    private const TOKEN_LENGTH = 64;

    public function __construct(
        private readonly PortalRegistrationIntentRepositoryInterface $intents,
        private readonly UserRepositoryInterface $users,
        private readonly ClinicRepositoryInterface $clinics,
        private readonly ClinicTrialService $trial,
        private readonly DeliverabilityGuard $deliverability,
    ) {}

    /**
     * A recusa da clínica fica na requisição porque responde pelo estado da
     * clínica, igual para qualquer pessoa. O que depende do endereço vai para o
     * job, para a resposta não mudar com ele.
     *
     * @throws ValidationException quando a clínica ainda não concluiu o cadastro ou está com o teste gratuito vencido
     */
    public function register(string $clinicId, string $name, string $email, string $cpf, ?string $phone): void
    {
        $this->ensureClinicAcceptsRegistrations($clinicId);

        ProcessPortalRegistration::dispatch($clinicId, $name, $email, $cpf, $phone);
    }

    public function process(string $clinicId, string $name, string $email, string $cpf, ?string $phone): void
    {
        $clinic = $this->clinics->find($clinicId);

        if ($clinic === null) {
            return;
        }

        $address = Email::normalize($email);

        if ($this->users->emailExistsIncludingTrashed($address)) {
            $this->deliverability->notifyAddress($address, new PortalRegistrationAccountExistsNotification($address));

            return;
        }

        $token = Str::random(self::TOKEN_LENGTH);
        $expireHours = (int) config('auth.registration_intent_expire_hours');

        $this->intents->save(new PortalRegistrationIntentData(
            clinicId: $clinicId,
            name: $name,
            email: $address,
            cpf: Cpf::digits($cpf),
            phone: $phone,
            token: $token,
            expiresAt: now()->addHours($expireHours),
        ));

        $this->deliverability->notifyAddress($address, new PortalRegistrationConfirmationNotification($token, $clinic->name, $address, $expireHours));
    }

    /**
     * @return int quantas intenções vencidas foram apagadas
     */
    public function discardExpired(): int
    {
        return $this->intents->deleteExpiredBy(now());
    }

    /**
     * @throws ValidationException
     */
    private function ensureClinicAcceptsRegistrations(string $clinicId): void
    {
        $clinic = $this->clinics->find($clinicId);

        if ($clinic === null) {
            return;
        }

        if (! $clinic->onboarding_step->isCompleted()) {
            throw ValidationException::withMessages([
                'clinic_id' => ['Esta clínica ainda não está atendendo pelo portal.'],
            ]);
        }

        if (! $this->trial->allowsWrites($clinic)) {
            throw ValidationException::withMessages([
                'clinic_id' => ['Esta clínica não está aceitando novos cadastros pelo portal.'],
            ]);
        }
    }
}
