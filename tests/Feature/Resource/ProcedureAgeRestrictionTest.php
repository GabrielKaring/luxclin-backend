<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\Procedure;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create();

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    $this->admin = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $this->admin->assignRole('admin');
});

function ageRestrictionPayload(array $overrides = []): array
{
    return array_merge([
        'name' => 'Procedimento '.uniqid(),
        'duration_minutes' => 60,
        'price' => 150.00,
        'commission_type' => 'percentage',
        'commission_value' => 20,
    ], $overrides);
}

describe('gravação e leitura dos três estados válidos de restrição etária', function (): void {
    it('cria procedimento com min_age e max_age nulos quando não informados', function (): void {
        Passport::actingAs($this->admin);

        $this->postJson('/api/v1/procedures', ageRestrictionPayload())
            ->assertCreated()
            ->assertJsonPath('data.min_age', null)
            ->assertJsonPath('data.max_age', null);
    });

    it('cria procedimento com min_age preenchido e max_age nulo, sem teto de idade', function (): void {
        Passport::actingAs($this->admin);

        $this->postJson('/api/v1/procedures', ageRestrictionPayload(['min_age' => 18]))
            ->assertCreated()
            ->assertJsonPath('data.min_age', 18)
            ->assertJsonPath('data.max_age', null);
    });

    it('cria procedimento com faixa etária fechada', function (): void {
        Passport::actingAs($this->admin);

        $this->postJson('/api/v1/procedures', ageRestrictionPayload(['min_age' => 12, 'max_age' => 17]))
            ->assertCreated()
            ->assertJsonPath('data.min_age', 12)
            ->assertJsonPath('data.max_age', 17);
    });

    it('edita procedimento para preencher faixa etária previamente não declarada', function (): void {
        $procedure = Procedure::factory()->create(['clinic_id' => $this->clinic->id]);

        Passport::actingAs($this->admin);

        $this->putJson("/api/v1/procedures/{$procedure->id}", ageRestrictionPayload([
            'name' => $procedure->name,
            'min_age' => 5,
            'max_age' => 10,
        ]))
            ->assertOk()
            ->assertJsonPath('data.min_age', 5)
            ->assertJsonPath('data.max_age', 10);

        expect($procedure->fresh()->min_age)->toBe(5)
            ->and($procedure->fresh()->max_age)->toBe(10);
    });
});

describe('validação HTTP da restrição etária', function (): void {
    it('recusa max_age menor que min_age com 422', function (): void {
        Passport::actingAs($this->admin);

        $this->postJson('/api/v1/procedures', ageRestrictionPayload(['min_age' => 30, 'max_age' => 20]))
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_ERROR')
            ->assertJsonStructure(['details' => ['max_age']]);
    });

    it('recusa max_age preenchido sem min_age apontando o erro em min_age', function (): void {
        Passport::actingAs($this->admin);

        $response = $this->postJson('/api/v1/procedures', ageRestrictionPayload(['max_age' => 20]))
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_ERROR');

        expect($response->json('details'))
            ->toHaveKey('min_age')
            ->not->toHaveKey('max_age');
    });

    it('aceita os limites 0 e 120 nos dois campos', function (): void {
        Passport::actingAs($this->admin);

        $this->postJson('/api/v1/procedures', ageRestrictionPayload(['min_age' => 0, 'max_age' => 120]))
            ->assertCreated()
            ->assertJsonPath('data.min_age', 0)
            ->assertJsonPath('data.max_age', 120);
    });

    it('recusa idade acima de 120 com 422', function (): void {
        Passport::actingAs($this->admin);

        $this->postJson('/api/v1/procedures', ageRestrictionPayload(['min_age' => 121]))
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_ERROR')
            ->assertJsonStructure(['details' => ['min_age']]);
    });

    it('recusa idade negativa com 422', function (): void {
        Passport::actingAs($this->admin);

        $this->postJson('/api/v1/procedures', ageRestrictionPayload(['min_age' => -1]))
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_ERROR')
            ->assertJsonStructure(['details' => ['min_age']]);
    });
});

it('recusa no banco a escrita direta de max_age sem min_age correspondente', function (): void {
    expect(fn () => Procedure::factory()->create([
        'clinic_id' => $this->clinic->id,
        'min_age' => null,
        'max_age' => 10,
    ]))->toThrow(QueryException::class);
});
