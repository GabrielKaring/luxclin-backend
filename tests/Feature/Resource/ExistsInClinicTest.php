<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\Procedure;
use App\Models\User;
use App\Repositories\Contracts\ProcedureRepositoryInterface;
use App\Repositories\Contracts\UserRepositoryInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create();
    $this->otherClinic = Clinic::factory()->create();
});

/*
 * O comportamento de `existsInClinic` vem todo do trait ChecksExistsInClinic,
 * compartilhado pelos quatro repositórios — repetir a matriz em cada um
 * testaria o Eloquent, não o nosso código. Fica aqui só o que nenhum outro
 * teste pega.
 */

it('existsInClinic recusa registro de outra clínica', function (): void {
    $procedure = Procedure::factory()->create(['clinic_id' => $this->otherClinic->id]);

    expect(app(ProcedureRepositoryInterface::class)->existsInClinic($procedure->id, $this->clinic->id))
        ->toBeFalse();
});

it('existsInClinic aceita registro inativo: atividade não é assunto desta checagem', function (): void {
    // Metade da fronteira contra `is_active`; a outra metade é a mensagem
    // específica do Service, coberta em AppointmentResourceCompatibilityTest.
    $procedure = Procedure::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => false]);

    expect(app(ProcedureRepositoryInterface::class)->existsInClinic($procedure->id, $this->clinic->id))
        ->toBeTrue();
});

it('existsInClinic recusa usuário de outra clínica', function (): void {
    // User é o único destes models sem HasTenantScope: o filtro explícito do
    // repositório é a única defesa, sem escopo global de rede.
    $foreign = User::factory()->create(['clinic_id' => $this->otherClinic->id]);

    expect(app(UserRepositoryInterface::class)->existsInClinic($foreign->id, $this->clinic->id))
        ->toBeFalse();
});
