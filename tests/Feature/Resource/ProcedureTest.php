<?php

declare(strict_types=1);

use App\DTOs\Resource\ProcedureData;
use App\Enums\CommissionType;
use App\Models\Clinic;
use App\Models\Equipment;
use App\Models\Procedure;
use App\Models\User;
use App\Services\Resource\ProcedureService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create();

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    $this->admin = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $this->admin->assignRole('admin');

    $this->professional = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $this->professional->assignRole('professional');
});

// ─── GET /api/v1/procedures ──────────────────────────────────────────────────

it('GET /api/v1/procedures retorna lista paginada para admin', function (): void {
    Procedure::factory()->count(3)->create(['clinic_id' => $this->clinic->id]);

    Passport::actingAs($this->admin);

    $this->getJson('/api/v1/procedures')
        ->assertOk()
        ->assertJsonStructure(['data', 'meta']);
});

it('GET /api/v1/procedures retorna 403 para não-admin', function (): void {
    Passport::actingAs($this->professional);

    $this->getJson('/api/v1/procedures')->assertForbidden();
});

it('GET /api/v1/procedures não retorna procedimentos de outra clínica', function (): void {
    $otherClinic = Clinic::factory()->create();
    Procedure::factory()->create(['clinic_id' => $otherClinic->id, 'name' => 'Procedimento Outra Clínica']);

    Passport::actingAs($this->admin);

    $response = $this->getJson('/api/v1/procedures')->assertOk();
    $names = collect($response->json('data'))->pluck('name');

    expect($names)->not->toContain('Procedimento Outra Clínica');
});

it('GET /api/v1/procedures filtra por nome', function (): void {
    Procedure::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Limpeza de Pele']);
    Procedure::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Botox']);

    Passport::actingAs($this->admin);

    $response = $this->getJson('/api/v1/procedures?search=Limpeza')->assertOk();

    expect($response->json('data'))->toHaveCount(1)
        ->and($response->json('data.0.name'))->toBe('Limpeza de Pele');
});

it('GET /api/v1/procedures filtra apenas ativos', function (): void {
    Procedure::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Ativo', 'is_active' => true]);
    Procedure::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Inativo', 'is_active' => false]);

    Passport::actingAs($this->admin);

    $response = $this->getJson('/api/v1/procedures?active=true')->assertOk();
    $names = collect($response->json('data'))->pluck('name');

    expect($names)->toContain('Ativo')
        ->and($names)->not->toContain('Inativo');
});

it('GET /api/v1/procedures filtra apenas inativos', function (): void {
    Procedure::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Ativo', 'is_active' => true]);
    Procedure::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Inativo', 'is_active' => false]);

    Passport::actingAs($this->admin);

    $response = $this->getJson('/api/v1/procedures?active=false')->assertOk();
    $names = collect($response->json('data'))->pluck('name');

    expect($names)->toContain('Inativo')
        ->and($names)->not->toContain('Ativo');
});

// ─── POST /api/v1/procedures ─────────────────────────────────────────────────

it('POST /api/v1/procedures cria procedimento e retorna 201', function (): void {
    Passport::actingAs($this->admin);

    $this->postJson('/api/v1/procedures', [
        'name' => 'Limpeza de Pele',
        'duration_minutes' => 60,
        'price' => 150.00,
        'commission_type' => 'percentage',
        'commission_value' => 20,
    ])
        ->assertCreated()
        ->assertJsonPath('data.name', 'Limpeza de Pele')
        ->assertJsonPath('data.duration_minutes', 60)
        ->assertJsonPath('data.is_active', true)
        ->assertJsonStructure(['data' => ['id', 'name', 'price', 'equipment']]);
});

it('POST /api/v1/procedures vincula equipamentos', function (): void {
    $equipment = Equipment::factory()->create(['clinic_id' => $this->clinic->id]);

    Passport::actingAs($this->admin);

    $response = $this->postJson('/api/v1/procedures', [
        'name' => 'Procedimento com Equipamento',
        'duration_minutes' => 45,
        'price' => 200.00,
        'commission_type' => 'fixed',
        'commission_value' => 30,
        'equipment_ids' => [$equipment->id],
    ])->assertCreated();

    expect($response->json('data.equipment'))->toHaveCount(1)
        ->and($response->json('data.equipment.0.id'))->toBe($equipment->id);
});

it('POST /api/v1/procedures retorna 422 para equipamento de outra clínica', function (): void {
    $otherClinic = Clinic::factory()->create();
    $foreignEquipment = Equipment::factory()->create(['clinic_id' => $otherClinic->id]);

    Passport::actingAs($this->admin);

    $this->postJson('/api/v1/procedures', [
        'name' => 'Procedimento Vazado',
        'duration_minutes' => 45,
        'price' => 200.00,
        'commission_type' => 'fixed',
        'commission_value' => 30,
        'equipment_ids' => [$foreignEquipment->id],
    ])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonValidationErrors('equipment_ids.0', 'details');
});

it('POST /api/v1/procedures retorna 422 para nome duplicado na mesma clínica', function (): void {
    Procedure::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Duplicado']);

    Passport::actingAs($this->admin);

    $this->postJson('/api/v1/procedures', [
        'name' => 'Duplicado',
        'duration_minutes' => 30,
        'price' => 100.00,
        'commission_type' => 'percentage',
        'commission_value' => 10,
    ])->assertUnprocessable();
});

it('POST /api/v1/procedures retorna 422 para duration_minutes menor que 15', function (): void {
    Passport::actingAs($this->admin);

    $this->postJson('/api/v1/procedures', [
        'name' => 'Muito Curto',
        'duration_minutes' => 10,
        'price' => 100.00,
        'commission_type' => 'percentage',
        'commission_value' => 10,
    ])->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['details' => ['duration_minutes']]);
});

it('POST /api/v1/procedures retorna 422 para duration_minutes maior que 480', function (): void {
    Passport::actingAs($this->admin);

    $this->postJson('/api/v1/procedures', [
        'name' => 'Muito Longo',
        'duration_minutes' => 500,
        'price' => 100.00,
        'commission_type' => 'percentage',
        'commission_value' => 10,
    ])->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['details' => ['duration_minutes']]);
});

it('POST /api/v1/procedures retorna 422 para price igual a zero', function (): void {
    Passport::actingAs($this->admin);

    $this->postJson('/api/v1/procedures', [
        'name' => 'Gratuito',
        'duration_minutes' => 30,
        'price' => 0,
        'commission_type' => 'percentage',
        'commission_value' => 10,
    ])->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['details' => ['price']]);
});

it('POST /api/v1/procedures retorna 422 quando comissão percentual ultrapassa 100', function (): void {
    Passport::actingAs($this->admin);

    $this->postJson('/api/v1/procedures', [
        'name' => 'Comissão Alta',
        'duration_minutes' => 30,
        'price' => 100.00,
        'commission_type' => 'percentage',
        'commission_value' => 110,
    ])->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['details' => ['commission_value']]);
});

it('POST /api/v1/procedures retorna 422 quando comissão fixa é maior ou igual ao preço', function (): void {
    Passport::actingAs($this->admin);

    $this->postJson('/api/v1/procedures', [
        'name' => 'Comissão Inválida',
        'duration_minutes' => 30,
        'price' => 100.00,
        'commission_type' => 'fixed',
        'commission_value' => 100,
    ])->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['details' => ['commission_value']]);
});

it('POST /api/v1/procedures retorna 403 para não-admin', function (): void {
    Passport::actingAs($this->professional);

    $this->postJson('/api/v1/procedures', [
        'name' => 'Bloqueado',
        'duration_minutes' => 30,
        'price' => 100.00,
        'commission_type' => 'percentage',
        'commission_value' => 10,
    ])->assertForbidden();
});

// ─── PUT /api/v1/procedures/{procedure} ──────────────────────────────────────

it('PUT /api/v1/procedures/{id} atualiza procedimento', function (): void {
    $procedure = Procedure::factory()->create([
        'clinic_id' => $this->clinic->id,
        'name' => 'Antigo',
        'price' => 100.00,
    ]);

    Passport::actingAs($this->admin);

    $this->putJson("/api/v1/procedures/{$procedure->id}", [
        'name' => 'Atualizado',
        'duration_minutes' => 90,
        'price' => 250.00,
        'commission_type' => 'percentage',
        'commission_value' => 15,
        'equipment_ids' => [],
    ])
        ->assertOk()
        ->assertJsonPath('data.name', 'Atualizado')
        ->assertJsonPath('data.duration_minutes', 90)
        ->assertJsonPath('data.price', '250.00');
});

it('PUT /api/v1/procedures/{id} atualiza equipamentos via sync', function (): void {
    $equipA = Equipment::factory()->create(['clinic_id' => $this->clinic->id]);
    $equipB = Equipment::factory()->create(['clinic_id' => $this->clinic->id]);

    $procedure = Procedure::factory()->create(['clinic_id' => $this->clinic->id]);
    $procedure->equipment()->sync([$equipA->id]);

    Passport::actingAs($this->admin);

    $response = $this->putJson("/api/v1/procedures/{$procedure->id}", [
        'name' => $procedure->name,
        'duration_minutes' => $procedure->duration_minutes,
        'price' => $procedure->price,
        'commission_type' => $procedure->commission_type,
        'commission_value' => $procedure->commission_value,
        'equipment_ids' => [$equipB->id],
    ])->assertOk();

    $ids = collect($response->json('data.equipment'))->pluck('id');
    expect($ids)->toContain($equipB->id)
        ->and($ids)->not->toContain($equipA->id);
});

it('PUT /api/v1/procedures/{id} retorna 404 para procedimento de outra clínica', function (): void {
    $otherClinic = Clinic::factory()->create();
    $otherProcedure = Procedure::factory()->create(['clinic_id' => $otherClinic->id]);

    Passport::actingAs($this->admin);

    $this->putJson("/api/v1/procedures/{$otherProcedure->id}", [
        'name' => 'Hack',
        'duration_minutes' => 30,
        'price' => 100.00,
        'commission_type' => 'percentage',
        'commission_value' => 10,
    ])->assertNotFound();
});

it('POST /api/v1/procedures grava a categoria e devolve o rótulo em português', function (string $category, string $label): void {
    Passport::actingAs($this->admin);

    $id = $this->postJson('/api/v1/procedures', [
        'name' => 'Procedimento Categorizado',
        'duration_minutes' => 60,
        'price' => 150.00,
        'commission_type' => 'percentage',
        'commission_value' => 20,
        'category' => $category,
    ])
        ->assertCreated()
        ->assertJsonPath('data.category', $category)
        ->assertJsonPath('data.category_label', $label)
        ->json('data.id');

    expect(Procedure::query()->findOrFail($id)->category?->value)->toBe($category);
})->with([
    ['facial', 'Facial'],
    ['body', 'Corporal'],
    ['technology', 'Tecnologia'],
    ['injectable', 'Injetáveis'],
    ['evaluation', 'Avaliação'],
    ['other', 'Outros'],
]);

it('POST /api/v1/procedures retorna 422 para categoria fora das opções', function (): void {
    Passport::actingAs($this->admin);

    $this->postJson('/api/v1/procedures', [
        'name' => 'Categoria Inventada',
        'duration_minutes' => 60,
        'price' => 150.00,
        'commission_type' => 'percentage',
        'commission_value' => 20,
        'category' => 'capilar',
    ])->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['details' => ['category']]);

    expect(Procedure::query()->where('name', 'Categoria Inventada')->exists())->toBeFalse();
});

it('GET /api/v1/procedures devolve categoria e rótulo nulos para procedimento sem categoria', function (): void {
    Procedure::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Sem Categoria']);

    Passport::actingAs($this->admin);

    $this->getJson('/api/v1/procedures')
        ->assertOk()
        ->assertJsonPath('data.0.name', 'Sem Categoria')
        ->assertJsonPath('data.0.category', null)
        ->assertJsonPath('data.0.category_label', null);
});

it('PUT /api/v1/procedures/{id} troca a categoria do procedimento', function (): void {
    $procedure = Procedure::factory()->create(['clinic_id' => $this->clinic->id, 'category' => 'facial']);

    Passport::actingAs($this->admin);

    $this->putJson("/api/v1/procedures/{$procedure->id}", [
        'name' => $procedure->name,
        'duration_minutes' => $procedure->duration_minutes,
        'price' => $procedure->price,
        'commission_type' => $procedure->commission_type,
        'commission_value' => $procedure->commission_value,
        'category' => 'injectable',
    ])
        ->assertOk()
        ->assertJsonPath('data.category', 'injectable')
        ->assertJsonPath('data.category_label', 'Injetáveis');

    expect($procedure->fresh()->category?->value)->toBe('injectable');
});

it('PUT /api/v1/procedures/{id} sem categoria deixa o procedimento sem categoria', function (): void {
    $procedure = Procedure::factory()->create(['clinic_id' => $this->clinic->id, 'category' => 'facial']);

    Passport::actingAs($this->admin);

    $this->putJson("/api/v1/procedures/{$procedure->id}", [
        'name' => $procedure->name,
        'duration_minutes' => $procedure->duration_minutes,
        'price' => $procedure->price,
        'commission_type' => $procedure->commission_type,
        'commission_value' => $procedure->commission_value,
    ])
        ->assertOk()
        ->assertJsonPath('data.category', null)
        ->assertJsonPath('data.category_label', null);

    expect($procedure->fresh()->category)->toBeNull();
});

// ─── DELETE /api/v1/procedures/{procedure} ───────────────────────────────────

it('DELETE /api/v1/procedures/{id} exclui procedimento e o tira das listagens', function (): void {
    $procedure = Procedure::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Peeling Removido']);

    Passport::actingAs($this->admin);

    $this->deleteJson("/api/v1/procedures/{$procedure->id}")->assertNoContent();

    $this->assertSoftDeleted('procedures', ['id' => $procedure->id]);

    foreach (['/api/v1/procedures', '/api/v1/procedures?active=true', '/api/v1/procedures?active=false'] as $url) {
        $names = collect($this->getJson($url)->assertOk()->json('data'))->pluck('name');
        expect($names)->not->toContain('Peeling Removido');
    }
});

it('DELETE /api/v1/procedures/{id} retorna 404 para procedimento de outra clínica', function (): void {
    $otherClinic = Clinic::factory()->create();
    $otherProcedure = Procedure::factory()->create(['clinic_id' => $otherClinic->id]);

    Passport::actingAs($this->admin);

    $this->deleteJson("/api/v1/procedures/{$otherProcedure->id}")->assertNotFound();
});

// ─── Atomicidade (transação Service → Repository) ────────────────────────────

it('faz rollback do procedimento quando o vínculo de equipamento falha', function (): void {
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    $service = app(ProcedureService::class);

    $data = new ProcedureData(
        name: 'Procedimento Atômico',
        durationMinutes: 60,
        price: 150.0,
        commissionType: CommissionType::Percentage,
        commissionValue: 20.0,
        description: null,
        roomRequired: false,
        availableOnline: false,
        minAge: null,
        maxAge: null,
        equipmentIds: [(string) Str::uuid()], // equipamento inexistente → viola FK no sync
        professionalIds: [],
    );

    expect(fn () => $service->create($this->admin, $data))
        ->toThrow(QueryException::class);

    expect(Procedure::where('name', 'Procedimento Atômico')->exists())->toBeFalse();
});
