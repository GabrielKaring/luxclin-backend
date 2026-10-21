<?php

declare(strict_types=1);

use App\Enums\ClinicRole;
use App\Models\Clinic;
use App\Models\Procedure;
use App\Models\ProfessionalProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create();

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    $this->admin = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $this->admin->assignRole('admin');

    $this->professional = User::factory()->professional($this->clinic)->create(['is_active' => true]);
});

/**
 * Cria um usuário na clínica informada com o papel atribuído naquele team.
 * Restaura o team corrente para não vazar contexto entre asserções.
 */
function userWithRoleIn(Clinic $clinic, string $role, array $attributes = []): User
{
    /** @var TestCase $test */
    $test = test();

    $registrar = app(PermissionRegistrar::class);

    $user = User::factory()->create(array_merge([
        'clinic_id' => $clinic->id,
        'is_active' => true,
    ], $attributes));

    $registrar->setPermissionsTeamId($clinic->id);
    $user->assignRole($role);
    $registrar->setPermissionsTeamId($test->clinic->id);

    return $user;
}

// ─── POST /api/v1/procedures — caminho feliz ─────────────────────────────────

it('POST /procedures vincula profissional habilitado, persiste em procedure_professional e o devolve no corpo da resposta', function (): void {
    Passport::actingAs($this->admin);

    $response = $this->postJson('/api/v1/procedures', procedurePayload([
        'professional_ids' => [$this->professional->id],
    ]))->assertCreated();

    $this->assertDatabaseHas('procedure_professional', [
        'procedure_id' => $response->json('data.id'),
        'user_id' => $this->professional->id,
    ]);

    expect($response->json('data.professionals'))->toHaveCount(1)
        ->and($response->json('data.professionals.0.id'))->toBe($this->professional->id)
        ->and($response->json('data.professionals.0.name'))->toBe($this->professional->name);
});

it('POST /procedures aceita quem tem perfil profissional, qualquer que seja o papel', function (ClinicRole $role): void {
    $member = User::factory()->professional($this->clinic, $role)->create(['is_active' => true]);

    Passport::actingAs($this->admin);

    $response = $this->postJson('/api/v1/procedures', procedurePayload([
        'professional_ids' => [$member->id],
    ]))->assertCreated();

    $this->assertDatabaseHas('procedure_professional', [
        'procedure_id' => $response->json('data.id'),
        'user_id' => $member->id,
    ]);
})->with([ClinicRole::Owner, ClinicRole::Receptionist]);

// ─── POST /api/v1/procedures — sem perfil profissional ───────────────────────

it('POST /procedures recusa usuário sem perfil profissional na clínica, qualquer que seja o papel', function (string $role): void {
    $user = userWithRoleIn($this->clinic, $role);

    Passport::actingAs($this->admin);

    $response = $this->postJson('/api/v1/procedures', procedurePayload([
        'professional_ids' => [$user->id],
    ]))
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR');

    expect($response->json('details')['professional_ids.0'])->toBe(['O usuário informado não atende nesta clínica.']);
    $this->assertDatabaseMissing('procedure_professional', ['user_id' => $user->id]);
})->with(['admin', 'professional', 'owner']);

// ─── POST /api/v1/procedures — isolamento entre clínicas ─────────────────────

it('POST /procedures recusa profissional de outra clínica', function (): void {
    $otherClinic = Clinic::factory()->create();
    $foreign = User::factory()->professional($otherClinic)->create(['is_active' => true]);

    Passport::actingAs($this->admin);

    $this->postJson('/api/v1/procedures', procedurePayload([
        'professional_ids' => [$foreign->id],
    ]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('professional_ids.0', 'details');

    $this->assertDatabaseMissing('procedure_professional', ['user_id' => $foreign->id]);
});

it('POST /procedures recusa usuário da clínica cujo perfil profissional é de outra clínica', function (): void {
    $otherClinic = Clinic::factory()->create();
    $user = userWithRoleIn($this->clinic, 'professional');
    ProfessionalProfile::factory()->create(['user_id' => $user->id, 'clinic_id' => $otherClinic->id]);

    Passport::actingAs($this->admin);

    $this->postJson('/api/v1/procedures', procedurePayload([
        'professional_ids' => [$user->id],
    ]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('professional_ids.0', 'details');

    $this->assertDatabaseMissing('procedure_professional', ['user_id' => $user->id]);
});

it('POST /procedures recusa profissional removido (soft-delete)', function (): void {
    $this->professional->delete();

    Passport::actingAs($this->admin);

    $this->postJson('/api/v1/procedures', procedurePayload([
        'professional_ids' => [$this->professional->id],
    ]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('professional_ids.0', 'details');
});

it('POST /procedures recusa valor não-uuid em professional_ids com 422, nunca com erro de servidor', function (mixed $valor): void {
    Passport::actingAs($this->admin);

    $this->postJson('/api/v1/procedures', procedurePayload([
        'professional_ids' => [$valor],
    ]))
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonValidationErrors('professional_ids.0', 'details');
})->with([
    'texto solto' => 'abc',
    'inteiro' => 42,
]);

it('POST /procedures aceita uuid em maiúsculas de profissional existente', function (): void {
    Passport::actingAs($this->admin);

    // A guarda de formato não pode estreitar o que já era aceito: uuid é
    // case-insensitive e o registro existe.
    $response = $this->postJson('/api/v1/procedures', procedurePayload([
        'professional_ids' => [Str::upper($this->professional->id)],
    ]))->assertCreated();

    $this->assertDatabaseHas('procedure_professional', [
        'procedure_id' => $response->json('data.id'),
        'user_id' => $this->professional->id,
    ]);
});

it('POST /procedures recusa professional_ids que não é lista', function (): void {
    Passport::actingAs($this->admin);

    $this->postJson('/api/v1/procedures', procedurePayload([
        'professional_ids' => $this->professional->id,
    ]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('professional_ids', 'details');
});

// ─── POST /api/v1/procedures — ausente, null e vazio ─────────────────────────

it('POST /procedures aceita professional_ids null sem estourar erro de servidor', function (): void {
    Passport::actingAs($this->admin);

    $response = $this->postJson('/api/v1/procedures', procedurePayload([
        'professional_ids' => null,
        'equipment_ids' => null,
    ]))->assertCreated();

    expect($response->json('data.professionals'))->toBe([])
        ->and($response->json('data.equipment'))->toBe([]);
});

// ─── PUT /api/v1/procedures/{id} ─────────────────────────────────────────────

it('PUT /procedures substitui os vínculos de profissionais via sync', function (): void {
    $novo = User::factory()->professional($this->clinic)->create(['is_active' => true]);

    $procedure = Procedure::factory()->create(['clinic_id' => $this->clinic->id]);
    $procedure->professionals()->attach($this->professional->id);

    Passport::actingAs($this->admin);

    $response = $this->putJson("/api/v1/procedures/{$procedure->id}", procedurePayload([
        'name' => $procedure->name,
        'professional_ids' => [$novo->id],
    ]))->assertOk();

    $ids = collect($response->json('data.professionals'))->pluck('id');

    expect($ids)->toContain($novo->id)
        ->and($ids)->not->toContain($this->professional->id);
});

it('PUT /procedures com professional_ids vazio apaga todos os vínculos (sync destrutivo)', function (): void {
    $procedure = Procedure::factory()->create(['clinic_id' => $this->clinic->id]);
    $procedure->professionals()->attach($this->professional->id);

    Passport::actingAs($this->admin);

    $this->putJson("/api/v1/procedures/{$procedure->id}", procedurePayload([
        'name' => $procedure->name,
        'professional_ids' => [],
    ]))
        ->assertOk()
        ->assertJsonPath('data.professionals', []);

    $this->assertDatabaseMissing('procedure_professional', [
        'procedure_id' => $procedure->id,
        'user_id' => $this->professional->id,
    ]);
});

// ─── GET /api/v1/procedures ──────────────────────────────────────────────────

it('GET /procedures traz os profissionais vinculados de cada procedimento', function (): void {
    $procedure = Procedure::factory()->create(['clinic_id' => $this->clinic->id]);
    $procedure->professionals()->attach($this->professional->id);

    Passport::actingAs($this->admin);

    $response = $this->getJson('/api/v1/procedures')->assertOk();

    expect($response->json('data.0.professionals'))->toHaveCount(1)
        ->and($response->json('data.0.professionals.0.id'))->toBe($this->professional->id);
});
