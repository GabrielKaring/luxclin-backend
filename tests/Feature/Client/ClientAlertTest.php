<?php

declare(strict_types=1);

use App\Enums\ClientAlertType;
use App\Models\ClientAlert;
use App\Models\Clinic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

function alertMember(Clinic $clinic, string $role): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $user = User::factory()->create(['clinic_id' => $clinic->id]);
    $user->assignRole($role);

    return $user;
}

function alertUrl(User $client, ?string $id = null): string
{
    return '/api/v1/clients/'.$client->id.'/alerts'.($id === null ? '' : '/'.$id);
}

function alertFor(Clinic $clinic, User $client, ClientAlertType $type, string $description): ClientAlert
{
    return ClientAlert::factory()->create([
        'clinic_id' => $clinic->id,
        'client_id' => $client->id,
        'type' => $type,
        'description' => $description,
    ]);
}

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create();
    $this->admin = alertMember($this->clinic, 'admin');
    $this->client = alertMember($this->clinic, 'client');
});

describe('Alertas do paciente', function (): void {
    it('registra uma alergia na ficha do paciente', function (): void {
        Passport::actingAs($this->admin);

        $this->postJson(alertUrl($this->client), [
            'type' => 'allergy',
            'description' => 'Lidocaína tópica',
        ])
            ->assertCreated()
            ->assertJsonPath('data.type', 'allergy')
            ->assertJsonPath('data.label', 'Alergia')
            ->assertJsonPath('data.description', 'Lidocaína tópica');
    });

    it('lista a contraindicação antes da ressalva de conduta', function (): void {
        alertFor($this->clinic, $this->client, ClientAlertType::Caution, 'Pele sensível');
        alertFor($this->clinic, $this->client, ClientAlertType::Allergy, 'Lidocaína tópica');

        Passport::actingAs($this->admin);

        $this->getJson(alertUrl($this->client))
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.type', 'allergy')
            ->assertJsonPath('data.1.type', 'caution');
    });

    it('recusa tipo fora do domínio', function (): void {
        Passport::actingAs($this->admin);

        $this->postJson(alertUrl($this->client), [
            'type' => 'urgente',
            'description' => 'Qualquer coisa',
        ])->assertStatus(422);
    });

    it('corrige a descrição de um alerta', function (): void {
        $alerta = alertFor($this->clinic, $this->client, ClientAlertType::Allergy, 'Lidocaína');

        Passport::actingAs($this->admin);

        $this->putJson(alertUrl($this->client, $alerta->id), [
            'type' => 'allergy',
            'description' => 'Lidocaína tópica e injetável',
        ])
            ->assertOk()
            ->assertJsonPath('data.description', 'Lidocaína tópica e injetável');
    });

    it('remove o alerta da ficha', function (): void {
        $alerta = alertFor($this->clinic, $this->client, ClientAlertType::Caution, 'Pele sensível');

        Passport::actingAs($this->admin);

        $this->deleteJson(alertUrl($this->client, $alerta->id))->assertNoContent();

        expect(ClientAlert::query()->count())->toBe(0);
    });

    it('não alcança alerta de outro paciente pela rota', function (): void {
        $outroPaciente = alertMember($this->clinic, 'client');
        $alerta = alertFor($this->clinic, $outroPaciente, ClientAlertType::Allergy, 'Lidocaína');

        Passport::actingAs($this->admin);

        $this->deleteJson(alertUrl($this->client, $alerta->id))->assertNotFound();

        expect(ClientAlert::query()->count())->toBe(1);
    });

    it('não alcança paciente de outra clínica', function (): void {
        $outraClinica = Clinic::factory()->create();
        $pacienteAlheio = alertMember($outraClinica, 'client');

        Passport::actingAs($this->admin);

        $this->getJson(alertUrl($pacienteAlheio))->assertNotFound();
    });

    it('não entrega alerta de paciente que o profissional não atendeu', function (): void {
        $profissional = alertMember($this->clinic, 'professional');
        alertFor($this->clinic, $this->client, ClientAlertType::Allergy, 'Lidocaína');

        Passport::actingAs($profissional);

        $this->getJson(alertUrl($this->client))->assertNotFound();
    });
});
