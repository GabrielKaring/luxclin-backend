<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\Procedure;
use App\Repositories\Contracts\ProcedureRepositoryInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create();
    $this->repository = app(ProcedureRepositoryInterface::class);
});

it('devolve procedimentos ativos e inativos da clínica dentre os ids pedidos, ignorando id não pedido', function (): void {
    $active = Procedure::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $inactive = Procedure::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => false]);
    $notRequested = Procedure::factory()->create(['clinic_id' => $this->clinic->id]);

    $found = $this->repository->findManyForClinic($this->clinic->id, [$active->id, $inactive->id]);

    expect($found->pluck('id')->sort()->values()->all())
        ->toBe(collect([$active->id, $inactive->id])->sort()->values()->all())
        ->and($found->pluck('id'))->not->toContain($notRequested->id);
});

it('não devolve procedimento excluído por soft delete mesmo pedido pelo id', function (): void {
    $procedure = Procedure::factory()->create(['clinic_id' => $this->clinic->id]);
    $procedure->delete();

    $found = $this->repository->findManyForClinic($this->clinic->id, [$procedure->id]);

    expect($found)->toBeEmpty();
});

it('não devolve procedimento de outra clínica mesmo com id correspondente na lista pedida', function (): void {
    $otherClinic = Clinic::factory()->create();
    $foreign = Procedure::factory()->create(['clinic_id' => $otherClinic->id]);

    $found = $this->repository->findManyForClinic($this->clinic->id, [$foreign->id]);

    expect($found)->toBeEmpty();
});
