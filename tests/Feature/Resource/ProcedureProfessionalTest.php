<?php

declare(strict_types=1);

use App\Enums\ClinicRole;
use App\Models\Clinic;
use App\Models\Procedure;
use App\Models\User;
use Database\Seeders\ProcedureProfessionalSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create();

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    $this->professional = User::factory()->professional($this->clinic)->create(['is_active' => true]);
});

// ─── Relações procedimento ↔ profissional ────────────────────────────────────

it('remove os vínculos quando o procedimento é excluído definitivamente', function (): void {
    $procedure = Procedure::factory()->create(['clinic_id' => $this->clinic->id]);
    $procedure->professionals()->attach($this->professional->id);

    $procedure->forceDelete();

    $this->assertDatabaseMissing('procedure_professional', [
        'user_id' => $this->professional->id,
    ]);
});

// ─── ProcedureProfessionalSeeder ─────────────────────────────────────────────

it('seeder vincula profissional ativo aos procedimentos ativos da própria clínica', function (): void {
    $active = Procedure::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    Procedure::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => false]);

    $this->seed(ProcedureProfessionalSeeder::class);

    expect($this->professional->proceduresAsProfessional()->pluck('procedures.id')->all())
        ->toBe([$active->id]);
});

it('seeder não vincula procedimentos de outra clínica', function (): void {
    $otherClinic = Clinic::factory()->create();
    Procedure::factory()->create(['clinic_id' => $otherClinic->id, 'is_active' => true]);

    $this->seed(ProcedureProfessionalSeeder::class);

    expect($this->professional->proceduresAsProfessional()->count())->toBe(0);
});

it('seeder vincula quem tem perfil profissional, qualquer que seja o papel, e ignora quem não tem perfil', function (): void {
    $receptionistWithProfile = User::factory()->professional($this->clinic, ClinicRole::Receptionist)->create(['is_active' => true]);
    $professionalWithoutProfile = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $professionalWithoutProfile->assignRole('professional');

    $procedure = Procedure::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);

    $this->seed(ProcedureProfessionalSeeder::class);

    expect($receptionistWithProfile->proceduresAsProfessional()->pluck('procedures.id')->all())->toBe([$procedure->id])
        ->and($professionalWithoutProfile->proceduresAsProfessional()->count())->toBe(0);
});

it('seeder não vincula profissional inativo', function (): void {
    $inactive = User::factory()->professional($this->clinic)->create(['is_active' => false]);

    Procedure::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);

    $this->seed(ProcedureProfessionalSeeder::class);

    expect($inactive->proceduresAsProfessional()->count())->toBe(0);
});

it('seeder é idempotente ao rodar mais de uma vez', function (): void {
    Procedure::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);

    $this->seed(ProcedureProfessionalSeeder::class);
    $this->seed(ProcedureProfessionalSeeder::class);

    expect($this->professional->proceduresAsProfessional()->count())->toBe(1);
});
