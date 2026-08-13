<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\ClinicalRecord;
use App\Models\Procedure;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

function makeProductInputMember(string $clinicId, string $role): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinicId);

    $user = User::factory()->create(['clinic_id' => $clinicId, 'is_active' => true]);
    $user->assignRole($role);

    return $user;
}

/**
 * Atendimento em andamento do profissional do cenário, em horário próprio.
 *
 * A tabela appointments tem constraint GiST contra sobreposição por
 * profissional, e cada atendimento admite um único prontuário — então cada
 * cenário precisa do seu horário e do seu atendimento.
 */
function makeProductInputAppointment(object $ctx): Appointment
{
    static $slot = 0;

    $startsAt = CarbonImmutable::parse('2026-02-09 08:00:00')->addHours($slot++);

    return Appointment::factory()->create([
        'clinic_id' => $ctx->clinic->id,
        'client_id' => $ctx->client->id,
        'professional_id' => $ctx->professional->id,
        'procedure_id' => $ctx->procedure->id,
        'status' => AppointmentStatus::InProgress,
        'starts_at' => $startsAt,
        'ends_at' => $startsAt->addHour(),
    ]);
}

function makeProductInputDraft(object $ctx, array $attributes = []): ClinicalRecord
{
    return ClinicalRecord::factory()->create(array_merge([
        'clinic_id' => $ctx->clinic->id,
        'appointment_id' => makeProductInputAppointment($ctx)->id,
        'client_id' => $ctx->client->id,
        'professional_id' => $ctx->professional->id,
        'status' => ClinicalRecord::STATUS_DRAFT,
    ], $attributes));
}

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create();
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    $this->professional = makeProductInputMember($this->clinic->id, 'professional');
    $this->client = makeProductInputMember($this->clinic->id, 'client');
    $this->procedure = Procedure::factory()->create(['clinic_id' => $this->clinic->id, 'duration_minutes' => 60]);
});

// ─── Criação ─────────────────────────────────────────────────────────────────

it('recusa a criação com produto aplicado em branco e aponta o índice do item recusado', function (): void {
    $appointment = makeProductInputAppointment($this);

    Passport::actingAs($this->professional);

    $details = $this->postJson("/api/v1/appointments/{$appointment->id}/records", [
        'notes' => 'Evolução: paciente sem intercorrências.',
        'applied_products' => ['Vitamina C', '', '   ', "\t\n"],
    ])
        ->assertStatus(422)
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->json('details');

    // O item preenchido não é acusado; cada item em branco é, pela sua posição
    // na lista — é o que permite ao formulário marcar a linha certa.
    expect($details)->toHaveKeys(['applied_products.1', 'applied_products.2', 'applied_products.3']);
    expect($details)->not->toHaveKey('applied_products.0');
    expect($details)->not->toHaveKey('applied_products');

    foreach (['applied_products.1', 'applied_products.2', 'applied_products.3'] as $key) {
        expect($details[$key])->not->toBeEmpty();
        expect($details[$key][0])->toBeString()->not->toStartWith('validation.');
    }

    // Um item recusado derruba a requisição inteira: nem o produto válido entra.
    expect(ClinicalRecord::query()->count())->toBe(0);
});

it('aceita a criação sem lista de produtos, com lista vazia e com nome cercado de espaços', function (): void {
    Passport::actingAs($this->professional);

    $withoutField = makeProductInputAppointment($this);
    $emptyList = makeProductInputAppointment($this);
    $paddedName = makeProductInputAppointment($this);

    $this->postJson("/api/v1/appointments/{$withoutField->id}/records", [
        'notes' => 'Sessão sem produto aplicado.',
    ])
        ->assertCreated()
        ->assertJsonPath('data.applied_products', []);

    $this->postJson("/api/v1/appointments/{$emptyList->id}/records", [
        'notes' => 'Sessão sem produto aplicado.',
        'applied_products' => [],
    ])
        ->assertCreated()
        ->assertJsonPath('data.applied_products', []);

    // Espaço nas pontas é digitação, não conteúdo em branco: o nome entra limpo.
    $this->postJson("/api/v1/appointments/{$paddedName->id}/records", [
        'notes' => 'Sessão com produto aplicado.',
        'applied_products' => ['  Ácido hialurônico  '],
    ])
        ->assertCreated()
        ->assertJsonPath('data.applied_products', ['Ácido hialurônico']);
});

// ─── Atualização ─────────────────────────────────────────────────────────────

it('recusa a atualização com produto aplicado em branco e preserva o rascunho como estava', function (): void {
    $record = makeProductInputDraft($this, [
        'notes' => 'Texto original.',
        'applied_products' => ['Ácido hialurônico'],
    ]);

    Passport::actingAs($this->professional);

    $details = $this->putJson("/api/v1/records/{$record->id}", [
        'notes' => 'Texto revisado.',
        'applied_products' => ['Vitamina C', '  ', ''],
    ])
        ->assertStatus(422)
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->json('details');

    expect($details)->toHaveKeys(['applied_products.1', 'applied_products.2']);
    expect($details)->not->toHaveKey('applied_products.0');

    // A recusa é total: nem os produtos válidos nem a evolução são gravados.
    $record->refresh();
    expect($record->notes)->toBe('Texto original.');
    expect($record->applied_products)->toBe(['Ácido hialurônico']);
});

it('aceita a atualização sem lista de produtos, com lista vazia e com nome cercado de espaços', function (): void {
    Passport::actingAs($this->professional);

    $withoutField = makeProductInputDraft($this, ['applied_products' => ['Vitamina C']]);
    $emptyList = makeProductInputDraft($this, ['applied_products' => ['Vitamina C']]);
    $paddedName = makeProductInputDraft($this, ['applied_products' => ['Vitamina C']]);

    $this->putJson("/api/v1/records/{$withoutField->id}", ['notes' => 'Evolução revisada.'])
        ->assertOk()
        ->assertJsonPath('data.notes', 'Evolução revisada.');

    $this->putJson("/api/v1/records/{$emptyList->id}", [
        'notes' => 'Evolução revisada.',
        'applied_products' => [],
    ])
        ->assertOk()
        ->assertJsonPath('data.applied_products', []);

    $this->putJson("/api/v1/records/{$paddedName->id}", [
        'notes' => 'Evolução revisada.',
        'applied_products' => ['  Ácido hialurônico  '],
    ])
        ->assertOk()
        ->assertJsonPath('data.applied_products', ['Ácido hialurônico']);

    expect($emptyList->fresh()->applied_products)->toBe([]);
    expect($paddedName->fresh()->applied_products)->toBe(['Ácido hialurônico']);
});
