<?php

declare(strict_types=1);

use App\Enums\CommissionType;
use App\Models\Clinic;
use App\Models\Procedure;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

/*
|--------------------------------------------------------------------------
| Procedimento: commission_type no contrato da API
|--------------------------------------------------------------------------
|
| O tipo de comissão é um conjunto fechado do domínio, mas o contrato com o
| cliente é a string crua ("percentage" / "fixed") — tanto na entrada quanto
| na resposta. Valor fora do conjunto é 422 no envelope padrão.
|
*/

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create();

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    $this->admin = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $this->admin->assignRole('admin');
});

// ─── Contrato JSON: a resposta continua entregando string ───────────────────

it('POST /api/v1/procedures devolve commission_type como string', function (string $type): void {
    Passport::actingAs($this->admin);

    $this->postJson('/api/v1/procedures', procedurePayload([
        'commission_type' => $type,
        'commission_value' => 10,
    ]))
        ->assertCreated()
        ->assertJsonPath('data.commission_type', $type);
})->with(['percentage', 'fixed']);

it('GET /api/v1/procedures devolve commission_type como string', function (CommissionType $type): void {
    Procedure::factory()->create([
        'clinic_id' => $this->clinic->id,
        'commission_type' => $type,
        'commission_value' => 10,
    ]);

    Passport::actingAs($this->admin);

    $this->getJson('/api/v1/procedures')
        ->assertOk()
        ->assertJsonPath('data.0.commission_type', $type->value);
})->with([
    'percentual' => CommissionType::Percentage,
    'fixo' => CommissionType::Fixed,
]);

it('PUT /api/v1/procedures/{id} devolve commission_type como string', function (): void {
    $procedure = Procedure::factory()->create([
        'clinic_id' => $this->clinic->id,
        'commission_type' => CommissionType::Percentage,
    ]);

    Passport::actingAs($this->admin);

    $this->putJson("/api/v1/procedures/{$procedure->id}", procedurePayload([
        'name' => $procedure->name,
        'commission_type' => 'fixed',
        'commission_value' => 40,
    ]))
        ->assertOk()
        ->assertJsonPath('data.commission_type', 'fixed');
});

it('POST /api/v1/procedures grava na coluna a string do tipo recebido', function (): void {
    Passport::actingAs($this->admin);

    $response = $this->postJson('/api/v1/procedures', procedurePayload([
        'commission_type' => 'fixed',
        'commission_value' => 40,
    ]))->assertCreated();

    expect(DB::table('procedures')->where('id', $response->json('data.id'))->value('commission_type'))
        ->toBe('fixed');
});

// ─── Validação do commission_type ───────────────────────────────────────────

it('POST /api/v1/procedures devolve 422 para commission_type fora do conjunto aceito', function (mixed $type): void {
    Passport::actingAs($this->admin);

    $this->postJson('/api/v1/procedures', procedurePayload(['commission_type' => $type]))
        ->assertUnprocessable()
        ->assertJsonPath('error', true)
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['details' => ['commission_type']]);
})->with([
    'inexistente' => 'hybrid',
    'maiúsculo' => 'PERCENTAGE',
    'numérico' => 1,
    'array' => fn () => ['percentage'],
    'nulo' => null,
]);

it('POST /api/v1/procedures devolve 422 quando commission_type é omitido', function (): void {
    Passport::actingAs($this->admin);

    $payload = procedurePayload();
    unset($payload['commission_type']);

    $this->postJson('/api/v1/procedures', $payload)
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['details' => ['commission_type']]);
});

it('PUT /api/v1/procedures/{id} devolve 422 para commission_type fora do conjunto aceito', function (): void {
    $procedure = Procedure::factory()->create(['clinic_id' => $this->clinic->id]);

    Passport::actingAs($this->admin);

    $this->putJson("/api/v1/procedures/{$procedure->id}", procedurePayload([
        'name' => $procedure->name,
        'commission_type' => 'hybrid',
    ]))
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['details' => ['commission_type']]);
});

it('não altera o procedimento quando o commission_type enviado é inválido', function (): void {
    $procedure = Procedure::factory()->create([
        'clinic_id' => $this->clinic->id,
        'name' => 'Nome Original',
        'commission_type' => CommissionType::Percentage,
    ]);

    Passport::actingAs($this->admin);

    $this->putJson("/api/v1/procedures/{$procedure->id}", procedurePayload([
        'name' => 'Nome Novo',
        'commission_type' => 'hybrid',
    ]))->assertUnprocessable();

    expect($procedure->fresh()->name)->toBe('Nome Original')
        ->and($procedure->fresh()->commission_type)->toBe(CommissionType::Percentage);
});

// ─── Teto do commission_value depende do tipo ───────────────────────────────

it('não acusa erro no commission_value quando o próprio commission_type é inválido', function (): void {
    Passport::actingAs($this->admin);

    $this->postJson('/api/v1/procedures', procedurePayload([
        'commission_type' => 'hybrid',
        'price' => 100.00,
        'commission_value' => 500, // estouraria os dois tetos, se houvesse tipo
    ]))
        ->assertUnprocessable()
        ->assertJsonStructure(['details' => ['commission_type']])
        ->assertJsonMissingPath('details.commission_value');
});

it('não acusa erro no commission_value quando o commission_type é omitido', function (): void {
    Passport::actingAs($this->admin);

    $payload = procedurePayload(['price' => 100.00, 'commission_value' => 500]);
    unset($payload['commission_type']);

    $this->postJson('/api/v1/procedures', $payload)
        ->assertUnprocessable()
        ->assertJsonMissingPath('details.commission_value');
});

it('aceita comissão percentual de exatamente 100', function (): void {
    Passport::actingAs($this->admin);

    $this->postJson('/api/v1/procedures', procedurePayload([
        'commission_type' => 'percentage',
        'commission_value' => 100,
    ]))->assertCreated();
});

it('recusa comissão percentual acima de 100', function (): void {
    Passport::actingAs($this->admin);

    $this->postJson('/api/v1/procedures', procedurePayload([
        'commission_type' => 'percentage',
        'commission_value' => 100.01,
    ]))
        ->assertUnprocessable()
        ->assertJsonStructure(['details' => ['commission_value']]);
});

it('recusa comissão fixa igual ao preço', function (): void {
    Passport::actingAs($this->admin);

    $this->postJson('/api/v1/procedures', procedurePayload([
        'price' => 100.00,
        'commission_type' => 'fixed',
        'commission_value' => 100.00,
    ]))
        ->assertUnprocessable()
        ->assertJsonStructure(['details' => ['commission_value']]);
});

it('aceita comissão fixa logo abaixo do preço', function (): void {
    Passport::actingAs($this->admin);

    $this->postJson('/api/v1/procedures', procedurePayload([
        'price' => 100.00,
        'commission_type' => 'fixed',
        'commission_value' => 99.99,
    ]))->assertCreated();
});

it('recusa comissão fixa acima do preço também na atualização', function (): void {
    $procedure = Procedure::factory()->create(['clinic_id' => $this->clinic->id]);

    Passport::actingAs($this->admin);

    $this->putJson("/api/v1/procedures/{$procedure->id}", procedurePayload([
        'name' => $procedure->name,
        'price' => 100.00,
        'commission_type' => 'fixed',
        'commission_value' => 150.00,
    ]))
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['details' => ['commission_value']]);
});
