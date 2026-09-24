<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

function vipPatient(string $clinicId, bool $isVip, string $cpf = '52998224725'): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinicId);

    $patient = User::factory()->create([
        'clinic_id' => $clinicId,
        'cpf' => $cpf,
        'birth_date' => '1990-05-20',
        'phone' => '48999990000',
        'gender' => 'female',
        'is_active' => true,
        'is_vip' => $isVip,
    ]);

    $patient->assignRole('client');

    return $patient;
}

function patientPayload(array $overrides = []): array
{
    return array_merge([
        'full_name' => 'Maria Souza',
        'cpf' => '529.982.247-25',
        'birth_date' => '1990-05-20',
        'phone' => '48999990000',
        'gender' => 'female',
    ], $overrides);
}

function vipChanges(User $patient): array
{
    return Activity::query()
        ->where('subject_type', $patient->getMorphClass())
        ->where('subject_id', $patient->id)
        ->where('event', 'updated')
        ->get()
        ->filter(fn (Activity $activity): bool => array_key_exists('is_vip', $activity->properties['attributes'] ?? []))
        ->values()
        ->all();
}

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create();

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    $this->receptionist = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $this->receptionist->assignRole('receptionist');
});

it('POST /api/v1/clients grava is_vip conforme o corpo e false quando o campo não vem', function (array $extra, bool $expected): void {
    Passport::actingAs($this->receptionist);

    $id = $this->postJson('/api/v1/clients', patientPayload($extra))
        ->assertCreated()
        ->assertJsonPath('data.is_vip', $expected)
        ->json('data.id');

    expect(User::find($id)->is_vip)->toBe($expected);
})->with([
    'sem o campo' => [[], false],
    'com true' => [['is_vip' => true], true],
]);

it('PUT /api/v1/clients/{id} grava o is_vip enviado', function (bool $from, bool $to): void {
    $patient = vipPatient($this->clinic->id, $from);

    Passport::actingAs($this->receptionist);

    $this->putJson("/api/v1/clients/{$patient->id}", patientPayload(['is_vip' => $to]))
        ->assertOk()
        ->assertJsonPath('data.is_vip', $to);

    expect($patient->fresh()->is_vip)->toBe($to);
})->with([
    'marca como VIP' => [false, true],
    'desmarca o VIP' => [true, false],
]);

it('PUT /api/v1/clients/{id} completo sem is_vip mantém o paciente VIP', function (): void {
    $patient = vipPatient($this->clinic->id, true);

    Passport::actingAs($this->receptionist);

    $this->putJson("/api/v1/clients/{$patient->id}", patientPayload(['full_name' => 'Nome Atualizado']))
        ->assertOk()
        ->assertJsonPath('data.full_name', 'Nome Atualizado')
        ->assertJsonPath('data.is_vip', true);

    expect($patient->fresh()->is_vip)->toBeTrue();
});

it('expõe is_vip no detalhe e em cada item da listagem de clientes', function (): void {
    $vip = vipPatient($this->clinic->id, true);
    $regular = vipPatient($this->clinic->id, false, '11144477735');

    Passport::actingAs($this->receptionist);

    $this->getJson("/api/v1/clients/{$vip->id}")
        ->assertOk()
        ->assertJsonPath('data.is_vip', true);

    $flags = collect($this->getJson('/api/v1/clients')->assertOk()->json('data'))
        ->mapWithKeys(fn (array $item): array => [$item['id'] => $item['is_vip']])
        ->all();

    expect($flags[$vip->id])->toBeTrue()
        ->and($flags[$regular->id])->toBeFalse();
});

it('recusa is_vip não booleano com 422 VALIDATION_ERROR em details.is_vip', function (string $method, mixed $value): void {
    $patient = vipPatient($this->clinic->id, true);

    Passport::actingAs($this->receptionist);

    $uri = $method === 'post' ? '/api/v1/clients' : "/api/v1/clients/{$patient->id}";
    $payload = patientPayload(['is_vip' => $value, 'cpf' => $method === 'post' ? '111.444.777-35' : '529.982.247-25']);

    $this->json($method, $uri, $payload)
        ->assertStatus(422)
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['details' => ['is_vip']]);

    expect($patient->fresh()->is_vip)->toBeTrue();
})->with(['post', 'put'])->with([
    'string sim' => ['sim'],
    'null' => [null],
]);

it('PUT /api/v1/clients/{id} nega 403 a quem não tem patients.edit e não altera o is_vip', function (): void {
    $patient = vipPatient($this->clinic->id, false);

    $professional = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $professional->assignRole('professional');

    Passport::actingAs($professional);

    $this->putJson("/api/v1/clients/{$patient->id}", patientPayload(['is_vip' => true]))
        ->assertForbidden()
        ->assertJsonPath('code', 'FORBIDDEN');

    expect($patient->fresh()->is_vip)->toBeFalse();
});

it('PUT /api/v1/clients/{id} de paciente de outra clínica devolve 404 e não altera o is_vip dele', function (): void {
    $foreign = vipPatient(Clinic::factory()->create()->id, false);

    Passport::actingAs($this->receptionist);

    $this->putJson("/api/v1/clients/{$foreign->id}", patientPayload(['is_vip' => true]))
        ->assertNotFound()
        ->assertJsonPath('code', 'NOT_FOUND');

    expect(User::withoutGlobalScopes()->find($foreign->id)->is_vip)->toBeFalse();
});

it('registra no activity_log a mudança de is_vip com o valor anterior e o novo', function (): void {
    $patient = vipPatient($this->clinic->id, false);

    Passport::actingAs($this->receptionist);

    $this->putJson("/api/v1/clients/{$patient->id}", patientPayload(['is_vip' => true]))->assertOk();

    $changes = vipChanges($patient);

    expect($changes)->toHaveCount(1)
        ->and($changes[0]->properties['old']['is_vip'])->toBeFalse()
        ->and($changes[0]->properties['attributes']['is_vip'])->toBeTrue()
        ->and($changes[0]->causer_id)->toBe($this->receptionist->id);
});

it('não registra mudança de is_vip no activity_log quando o PUT reenvia o mesmo valor', function (): void {
    $patient = vipPatient($this->clinic->id, true);

    Passport::actingAs($this->receptionist);

    $this->putJson("/api/v1/clients/{$patient->id}", patientPayload(['is_vip' => true]))->assertOk();

    expect(vipChanges($patient))->toBeEmpty();
});
