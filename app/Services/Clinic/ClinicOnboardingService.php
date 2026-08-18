<?php

declare(strict_types=1);

namespace App\Services\Clinic;

use App\Enums\OnboardingStep;
use App\Exceptions\ClinicOnboardingException;
use App\Models\Clinic;
use App\Models\User;
use App\Repositories\Contracts\ClinicBusinessHourRepositoryInterface;
use App\Repositories\Contracts\ClinicRepositoryInterface;
use App\Repositories\Contracts\UserRepositoryInterface;
use App\Support\Cpf;
use Closure;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Conduz o cadastro da clínica recém-provisionada, um passo por vez.
 *
 * Cada passo grava só o que lhe pertence e avança o estado na mesma transação:
 * dado gravado sem o passo avançar faria o owner reescrever o que já preencheu,
 * e o contrário o deixaria adiante de um passo que não aconteceu.
 */
class ClinicOnboardingService
{
    public function __construct(
        private readonly ClinicRepositoryInterface $clinics,
        private readonly UserRepositoryInterface $users,
        private readonly ClinicBusinessHourRepositoryInterface $businessHours,
    ) {}

    public function setPassword(User $owner, string $password): Clinic
    {
        return $this->advance($owner, OnboardingStep::SettingPassword, function () use ($owner, $password): array {
            $this->users->update($owner, ['password' => $password]);

            $this->users->markEmailVerified($owner);

            return [];
        });
    }

    /**
     * @param  array{name: string, cpf: string, phone: string}  $data
     */
    public function setProfile(User $owner, array $data): Clinic
    {
        return $this->advance($owner, OnboardingStep::ProfileSetup, function () use ($owner, $data): array {
            $this->users->update($owner, [
                'name' => $data['name'],
                'cpf' => Cpf::digits($data['cpf']),
                'phone' => $data['phone'],
            ]);

            return [];
        });
    }

    /**
     * @param  array{legal_name: string, phone: string, zip_code: string, street: string, number: string, complement?: string|null, district: string, city: string, state: string}  $data
     */
    public function setClinicData(User $owner, array $data): Clinic
    {
        return $this->advance($owner, OnboardingStep::ClinicSetup, fn (): array => [
            'legal_name' => $data['legal_name'],
            'phone' => $data['phone'],
            'zip_code' => $data['zip_code'],
            'street' => $data['street'],
            'number' => $data['number'],
            'complement' => $data['complement'] ?? null,
            'district' => $data['district'],
            'city' => $data['city'],
            'state' => $data['state'],
        ]);
    }

    /**
     * @param  array{timezone: string, opening_time: string, closing_time: string, uses_commission: bool}  $data
     */
    public function setPreferences(User $owner, array $data): Clinic
    {
        return $this->advance($owner, OnboardingStep::Preferences, function (Clinic $clinic) use ($data): array {
            $this->businessHours->applyWindowForClinic(
                $clinic->id,
                $data['opening_time'],
                $data['closing_time'],
            );

            return [
                'timezone' => $data['timezone'],
                'opening_time' => $data['opening_time'],
                'closing_time' => $data['closing_time'],
                'uses_commission' => $data['uses_commission'],
            ];
        });
    }

    /**
     * Grava o passo e avança o estado numa transação só.
     * @param  Closure(Clinic): array<string, mixed>  $write
     *
     * @throws ClinicOnboardingException quando o passo submetido não é o atual
     * @throws ModelNotFoundException
     */
    private function advance(User $owner, OnboardingStep $submitted, Closure $write): Clinic
    {
        $clinic = $this->clinics->find($owner->clinic_id) ?? throw new ModelNotFoundException;

        if (! $clinic->onboarding_step->accepts($submitted)) {
            throw ClinicOnboardingException::stepOutOfOrder($clinic->onboarding_step);
        }

        return DB::transaction(function () use ($clinic, $submitted, $write): Clinic {
            $attributes = $write($clinic);

            $next = $submitted->next() ?? throw new LogicException("O passo {$submitted->value} não tem sucessor.");

            $attributes['onboarding_step'] = $next;

            if ($next->isCompleted()) {
                $attributes['onboarding_completed_at'] = now();
            }

            return $this->clinics->update($clinic, $attributes);
        });
    }
}
