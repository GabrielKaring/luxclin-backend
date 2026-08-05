<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\Procedure;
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

    $this->professional = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $this->professional->assignRole('professional');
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

/**
 * Payload mínimo válido de procedimento, com os campos extras mesclados.
 *
 * @param  array<string, mixed>  $extra
 * @return array<string, mixed>
 */
function procedurePayload(array $extra = []): array
{
    return array_merge([
        'name' => 'Limpeza de Pele',
        'duration_minutes' => 60,
        'price' => 150.00,
        'commission_type' => 'percentage',
        'commission_value' => 20,
    ], $extra);
}

// ─── POST /api/v1/procedures — caminho feliz ─────────────────────────────────

it('POST /procedures vincula profissional habilitado e persiste em procedure_professional', function (): void {
    Passport::actingAs($this->admin);

    $response = $this->postJson('/api/v1/procedures', procedurePayload([
        'professional_ids' => [$this->professional->id],
    ]))->assertCreated();

    $this->assertDatabaseHas('procedure_professional', [
        'procedure_id' => $response->json('data.id'),
        'user_id' => $this->professional->id,
    ]);
});

it('POST /procedures devolve os profissionais vinculados no corpo da resposta', function (): void {
    Passport::actingAs($this->admin);

    $response = $this->postJson('/api/v1/procedures', procedurePayload([
        'professional_ids' => [$this->professional->id],
    ]))->assertCreated();

    expect($response->json('data.professionals'))->toHaveCount(1)
        ->and($response->json('data.professionals.0.id'))->toBe($this->professional->id)
        ->and($response->json('data.professionals.0.name'))->toBe($this->professional->name);
});

it('POST /procedures aceita usuário com papel owner como profissional habilitado', function (): void {
    $owner = userWithRoleIn($this->clinic, 'owner');

    Passport::actingAs($this->admin);

    $response = $this->postJson('/api/v1/procedures', procedurePayload([
        'professional_ids' => [$owner->id],
    ]))->assertCreated();

    $this->assertDatabaseHas('procedure_professional', [
        'procedure_id' => $response->json('data.id'),
        'user_id' => $owner->id,
    ]);
});

it('POST /procedures vincula mais de um profissional de uma vez', function (): void {
    $second = userWithRoleIn($this->clinic, 'professional');

    Passport::actingAs($this->admin);

    $response = $this->postJson('/api/v1/procedures', procedurePayload([
        'professional_ids' => [$this->professional->id, $second->id],
    ]))->assertCreated();

    expect(collect($response->json('data.professionals'))->pluck('id')->sort()->values()->all())
        ->toBe(collect([$this->professional->id, $second->id])->sort()->values()->all());
});

// ─── POST /api/v1/procedures — papéis recusados ──────────────────────────────

it('POST /procedures recusa usuário sem o papel necessário na clínica', function (string $role): void {
    $user = userWithRoleIn($this->clinic, $role);

    Passport::actingAs($this->admin);

    $this->postJson('/api/v1/procedures', procedurePayload([
        'professional_ids' => [$user->id],
    ]))
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonValidationErrors('professional_ids.0', 'details');

    $this->assertDatabaseMissing('procedure_professional', ['user_id' => $user->id]);
})->with(['client', 'receptionist', 'admin']);

it('POST /procedures recusa usuário da clínica sem nenhum papel atribuído', function (): void {
    $roleless = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);

    Passport::actingAs($this->admin);

    $this->postJson('/api/v1/procedures', procedurePayload([
        'professional_ids' => [$roleless->id],
    ]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('professional_ids.0', 'details');
});

// ─── POST /api/v1/procedures — isolamento entre clínicas ─────────────────────

it('POST /procedures recusa profissional de outra clínica', function (): void {
    $otherClinic = Clinic::factory()->create();
    $foreign = userWithRoleIn($otherClinic, 'professional');

    Passport::actingAs($this->admin);

    $this->postJson('/api/v1/procedures', procedurePayload([
        'professional_ids' => [$foreign->id],
    ]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('professional_ids.0', 'details');

    $this->assertDatabaseMissing('procedure_professional', ['user_id' => $foreign->id]);
});

it('POST /procedures recusa usuário da clínica cujo papel professional foi atribuído em outra clínica', function (): void {
    $otherClinic = Clinic::factory()->create();
    $registrar = app(PermissionRegistrar::class);

    // Usuário desta clínica, mas com o papel gravado no team da outra clínica.
    $user = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $registrar->setPermissionsTeamId($otherClinic->id);
    $user->assignRole('professional');
    $registrar->setPermissionsTeamId($this->clinic->id);

    Passport::actingAs($this->admin);

    $this->postJson('/api/v1/procedures', procedurePayload([
        'professional_ids' => [$user->id],
    ]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('professional_ids.0', 'details');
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

it('POST /procedures recusa id inexistente em professional_ids', function (): void {
    Passport::actingAs($this->admin);

    $this->postJson('/api/v1/procedures', procedurePayload([
        'professional_ids' => [(string) Str::uuid()],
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
    'uuid truncado' => '11111111-1111-4111-8111',
    'inteiro' => 42,
    'string vazia' => '',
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

it('POST /procedures cria procedimento sem vínculos quando professional_ids é omitido', function (): void {
    Passport::actingAs($this->admin);

    $response = $this->postJson('/api/v1/procedures', procedurePayload())->assertCreated();

    expect($response->json('data.professionals'))->toBe([]);
});

it('POST /procedures aceita professional_ids null sem estourar erro de servidor', function (): void {
    Passport::actingAs($this->admin);

    $response = $this->postJson('/api/v1/procedures', procedurePayload([
        'professional_ids' => null,
        'equipment_ids' => null,
    ]))->assertCreated();

    expect($response->json('data.professionals'))->toBe([])
        ->and($response->json('data.equipment'))->toBe([]);
});

it('POST /procedures aceita professional_ids vazio', function (): void {
    Passport::actingAs($this->admin);

    $response = $this->postJson('/api/v1/procedures', procedurePayload([
        'professional_ids' => [],
    ]))->assertCreated();

    expect($response->json('data.professionals'))->toBe([]);
});

// ─── PUT /api/v1/procedures/{id} ─────────────────────────────────────────────

it('PUT /procedures substitui os vínculos de profissionais via sync', function (): void {
    $novo = userWithRoleIn($this->clinic, 'professional');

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

it('PUT /procedures omitindo professional_ids também apaga os vínculos existentes', function (): void {
    $procedure = Procedure::factory()->create(['clinic_id' => $this->clinic->id]);
    $procedure->professionals()->attach($this->professional->id);

    Passport::actingAs($this->admin);

    $this->putJson("/api/v1/procedures/{$procedure->id}", procedurePayload([
        'name' => $procedure->name,
    ]))
        ->assertOk()
        ->assertJsonPath('data.professionals', []);
});

it('PUT /procedures recusa profissional de outra clínica e preserva os vínculos atuais', function (): void {
    $otherClinic = Clinic::factory()->create();
    $foreign = userWithRoleIn($otherClinic, 'professional');

    $procedure = Procedure::factory()->create(['clinic_id' => $this->clinic->id]);
    $procedure->professionals()->attach($this->professional->id);

    Passport::actingAs($this->admin);

    $this->putJson("/api/v1/procedures/{$procedure->id}", procedurePayload([
        'name' => $procedure->name,
        'professional_ids' => [$foreign->id],
    ]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('professional_ids.0', 'details');

    expect($procedure->professionals()->pluck('users.id')->all())
        ->toBe([$this->professional->id]);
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

// ─── Integração com o lookup de profissionais do procedimento ────────────────

it('profissional vinculado pelo CRUD aparece no lookup GET /procedures/{id}/professionals', function (): void {
    Passport::actingAs($this->admin);

    $procedureId = $this->postJson('/api/v1/procedures', procedurePayload([
        'professional_ids' => [$this->professional->id],
    ]))->assertCreated()->json('data.id');

    $this->getJson("/api/v1/procedures/{$procedureId}/professionals")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $this->professional->id);
});
