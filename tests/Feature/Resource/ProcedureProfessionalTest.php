<?php

declare(strict_types=1);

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

    $this->professional = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $this->professional->assignRole('professional');
});

// ─── Relações procedimento ↔ profissional ────────────────────────────────────

it('associa profissionais a um procedimento e consulta quem o executa', function (): void {
    $procedure = Procedure::factory()->create(['clinic_id' => $this->clinic->id]);

    $procedure->professionals()->attach($this->professional->id);

    expect($procedure->professionals()->pluck('users.id')->all())
        ->toBe([$this->professional->id]);
});

it('consulta os procedimentos que um profissional executa pela relação inversa', function (): void {
    $procedures = Procedure::factory()->count(2)->create(['clinic_id' => $this->clinic->id]);

    $this->professional->proceduresAsProfessional()->attach($procedures->pluck('id'));

    expect($this->professional->proceduresAsProfessional()->pluck('procedures.id')->sort()->values()->all())
        ->toBe($procedures->pluck('id')->sort()->values()->all());
});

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

it('seeder não vincula usuários sem papel de profissional', function (): void {
    $client = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $client->assignRole('client');

    Procedure::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);

    $this->seed(ProcedureProfessionalSeeder::class);

    expect($client->proceduresAsProfessional()->count())->toBe(0);
});

it('seeder não vincula profissional inativo', function (): void {
    $inactive = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => false]);
    $inactive->assignRole('professional');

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
