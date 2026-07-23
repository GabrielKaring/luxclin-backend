<?php

declare(strict_types=1);

namespace App\Services\Clinic;

use App\Models\Clinic;
use App\Models\User;
use App\Repositories\Contracts\ClinicRepositoryInterface;
use Illuminate\Database\Eloquent\ModelNotFoundException;

class ClinicSettingsService
{
    public function __construct(
        private readonly ClinicRepositoryInterface $clinics,
    ) {}

    /**
     * Configuração da clínica do ator (fuso e janela de funcionamento).
     *
     * @throws ModelNotFoundException
     */
    public function show(User $actor): Clinic
    {
        return $this->clinics->find($actor->clinic_id) ?? throw new ModelNotFoundException;
    }

    /**
     * Atualiza a configuração da própria clínica do ator. O escopo pelo
     * `clinic_id` do ator garante que nenhuma outra clínica é alcançável.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws ModelNotFoundException
     */
    public function update(User $actor, array $data): Clinic
    {
        return $this->clinics->update($this->show($actor), $data);
    }
}
