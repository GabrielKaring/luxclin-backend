<?php

declare(strict_types=1);

use App\Enums\OnboardingStep;
use App\Models\Clinic;
use App\Models\Procedure;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\PortalFixtures;
use Tests\TestCase;

uses(RefreshDatabase::class);

/**
 * A vitrine do portal: o cliente só pode enxergar o que a clínica dele liberou
 * para agendamento online. Tudo o mais — procedimento desligado, inativo, de
 * outra clínica ou dado financeiro interno — fica fora da resposta.
 */
beforeEach(function (): void {
    // 12:00 UTC = 09:00 em São Paulo, dentro da janela 08:00–18:00 da clínica:
    // os horários usados no agendamento ficam determinísticos e no futuro.
    Carbon::setTestNow('2026-09-09 12:00:00');

    PortalFixtures::boot($this);
});

const PORTAL_PROCEDURES_URL = '/api/v1/portal/procedures';

/** Chaves que o contrato do portal permite no item de procedimento. */
const PORTAL_PROCEDURE_KEYS = ['id', 'name', 'description', 'duration_minutes', 'price'];

/** Procedimento da clínica do teste, agendável online e com o profissional do fixture, salvo indicação contrária. */
function portalProcedure(array $overrides = []): Procedure
{
    /** @var TestCase $test */
    $test = test();

    $procedure = portalProcedureWithoutProfessional($overrides);

    PortalFixtures::enableProfessional($procedure, $test->professional);

    return $procedure;
}

function portalProcedureWithoutProfessional(array $overrides = []): Procedure
{
    /** @var TestCase $test */
    $test = test();

    return Procedure::factory()->create([
        'clinic_id' => $test->clinic->id,
        'equipment_id' => null,
        'is_active' => true,
        'available_online' => true,
        ...$overrides,
    ]);
}

function clinicProfessional(string $clinicId, bool $active = true): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinicId);

    return tap(User::factory()->create(['clinic_id' => $clinicId, 'is_active' => $active]))
        ->assignRole('professional');
}

/** Dispara o GET da vitrine como o cliente do fixture (ou outro informado). */
function getPortalProcedures(?User $as = null): TestResponse
{
    /** @var TestCase $test */
    $test = test();

    Passport::actingAs($as ?? $test->client);

    return $test->getJson(PORTAL_PROCEDURES_URL);
}

/** Ids devolvidos pela vitrine, na ordem em que vieram. */
function listedProcedureIds(TestResponse $response): array
{
    return array_column($response->json('data'), 'id');
}

/** Clínica isolada com um cliente próprio, para exercitar o cruzamento de tenants. */
function otherClinicClient(): User
{
    $clinic = Clinic::factory()->create();

    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $client = User::factory()->create(['clinic_id' => $clinic->id, 'is_active' => true]);
    $client->assignRole('client');

    return $client;
}

// ─── Vitrine devolve os procedimentos liberados para agendamento online ──────

it('lista para o cliente os procedimentos ativos e liberados online da própria clínica', function (): void {
    $outro = portalProcedure();

    $response = getPortalProcedures()->assertOk();

    expect(listedProcedureIds($response))
        ->toEqualCanonicalizing([$this->procedure->id, $outro->id]);
});

it('devolve no item da vitrine os dados de exibição do procedimento', function (): void {
    $this->procedure->forceFill([
        'name' => 'Limpeza de Pele',
        'description' => 'Higienização profunda da pele.',
        'duration_minutes' => 45,
        'price' => 180.00,
    ])->save();

    getPortalProcedures()
        ->assertOk()
        ->assertJsonPath('data.0.id', $this->procedure->id)
        ->assertJsonPath('data.0.name', 'Limpeza de Pele')
        ->assertJsonPath('data.0.description', 'Higienização profunda da pele.')
        ->assertJsonPath('data.0.duration_minutes', 45)
        ->assertJsonPath('data.0.price', '180.00');
});

it('ordena a vitrine alfabeticamente por nome, não pela ordem de cadastro', function (): void {
    $this->procedure->forceFill(['name' => 'Massagem Modeladora'])->save();

    portalProcedure(['name' => 'Zona de Tratamento']);
    portalProcedure(['name' => 'Aplicacao de Toxina']);

    $response = getPortalProcedures()->assertOk();

    expect(array_column($response->json('data'), 'name'))
        ->toBe(['Aplicacao de Toxina', 'Massagem Modeladora', 'Zona de Tratamento']);
});

// ─── O que a vitrine precisa esconder ────────────────────────────────────────

it('omite da vitrine o procedimento ativo cuja clínica não liberou o agendamento online', function (): void {
    $offline = portalProcedure(['available_online' => false]);

    $response = getPortalProcedures()->assertOk();

    expect(listedProcedureIds($response))
        ->not->toContain($offline->id)
        ->toContain($this->procedure->id);
});

it('omite da vitrine o procedimento inativo, ainda que liberado para agendamento online', function (): void {
    $inativo = portalProcedure(['is_active' => false]);

    $response = getPortalProcedures()->assertOk();

    expect(listedProcedureIds($response))
        ->not->toContain($inativo->id)
        ->toContain($this->procedure->id);
});

it('omite da vitrine o procedimento ativo e liberado online sem profissional ativo da clínica vinculado', function (Closure $link): void {
    $semQuemAtenda = portalProcedureWithoutProfessional();
    $link->call($this, $semQuemAtenda);

    $response = getPortalProcedures()->assertOk();

    expect(listedProcedureIds($response))
        ->not->toContain($semQuemAtenda->id)
        ->toContain($this->procedure->id);
})->with([
    'sem nenhum vínculo' => [function (Procedure $procedure): void {}],
    'só com profissional inativo' => [function (Procedure $procedure): void {
        PortalFixtures::enableProfessional($procedure, clinicProfessional($this->clinic->id, active: false));
    }],
    'só com profissional de outra clínica' => [function (Procedure $procedure): void {
        PortalFixtures::enableProfessional($procedure, clinicProfessional(Clinic::factory()->create()->id));
    }],
]);

it('omite da vitrine o procedimento excluído', function (): void {
    $excluido = portalProcedure();
    $excluido->delete();

    $response = getPortalProcedures()->assertOk();

    expect(listedProcedureIds($response))->not->toContain($excluido->id);
});

it('nunca mostra ao cliente procedimento agendável de outra clínica', function (): void {
    $outraClinica = Clinic::factory()->create();

    $estrangeiro = Procedure::factory()->create([
        'clinic_id' => $outraClinica->id,
        'equipment_id' => null,
        'is_active' => true,
        'available_online' => true,
    ]);
    PortalFixtures::enableProfessional($estrangeiro, clinicProfessional($outraClinica->id));

    $response = getPortalProcedures()->assertOk();

    expect(listedProcedureIds($response))
        ->not->toContain($estrangeiro->id)
        ->toBe([$this->procedure->id]);
});

it('mostra a cada cliente somente a vitrine da própria clínica', function (): void {
    $vizinho = otherClinicClient();

    $doVizinho = Procedure::factory()->create([
        'clinic_id' => $vizinho->clinic_id,
        'equipment_id' => null,
        'is_active' => true,
        'available_online' => true,
    ]);
    PortalFixtures::enableProfessional($doVizinho, clinicProfessional($vizinho->clinic_id));

    expect(listedProcedureIds(getPortalProcedures($vizinho)->assertOk()))
        ->toBe([$doVizinho->id]);

    expect(listedProcedureIds(getPortalProcedures($this->client)->assertOk()))
        ->toBe([$this->procedure->id]);
});

it('devolve lista vazia com 200 para a clínica sem nenhum procedimento agendável', function (): void {
    $semVitrine = otherClinicClient();

    getPortalProcedures($semVitrine)
        ->assertOk()
        ->assertExactJson(['data' => []]);
});

// ─── Dado financeiro interno não vaza pelo portal ────────────────────────────

it('não expõe ao cliente a comissão do procedimento', function (): void {
    $this->procedure->forceFill([
        'commission_type' => 'percentage',
        'commission_value' => 42.50,
    ])->save();

    $response = getPortalProcedures()->assertOk();

    // Prova pelo payload cru: nenhuma chave nem valor de comissão atravessa.
    expect($response->json('data.0'))
        ->not->toHaveKeys(['commission_type', 'commission_value'])
        ->and($response->getContent())
        ->not->toContain('commission')
        ->not->toContain('42.50');
});

it('restringe o item da vitrine às chaves de exibição do contrato', function (): void {
    $response = getPortalProcedures()->assertOk();

    expect(array_keys($response->json('data.0')))
        ->toEqualCanonicalizing(PORTAL_PROCEDURE_KEYS);
});

// ─── Só o cliente autenticado alcança a vitrine ──────────────────────────────

it('recusa a vitrine para quem não tem o papel de cliente', function (string $role): void {
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    $staff = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $staff->assignRole($role);

    getPortalProcedures($staff)
        ->assertForbidden()
        ->assertJsonPath('code', 'FORBIDDEN');
})->with(['owner', 'admin', 'professional', 'receptionist']);

it('recusa a vitrine ao cliente de clínica que ainda não concluiu o cadastro', function (): void {
    PortalFixtures::boot($this, ['onboarding_step' => OnboardingStep::ClinicSetup]);

    getPortalProcedures()
        ->assertForbidden()
        ->assertJsonPath('code', 'ONBOARDING_INCOMPLETE');
});

it('recusa a vitrine para requisição não autenticada', function (): void {
    $this->getJson(PORTAL_PROCEDURES_URL)
        ->assertUnauthorized()
        ->assertJsonPath('code', 'UNAUTHENTICATED');
});

// ─── A vitrine e o agendamento contam a mesma história ───────────────────────

it('aceita no agendamento do portal todo procedimento devolvido pela vitrine', function (): void {
    $segundo = portalProcedure(['duration_minutes' => 60]);
    PortalFixtures::enableProfessional($segundo, $this->professional);

    $listados = listedProcedureIds(getPortalProcedures()->assertOk());

    expect($listados)->toHaveCount(2);

    $horarios = ['2026-09-10T09:00:00', '2026-09-10T11:00:00'];

    foreach ($listados as $indice => $procedureId) {
        Passport::actingAs($this->client);

        $response = $this->postJson('/api/v1/portal/appointments', [
            'professional_id' => $this->professional->id,
            'procedure_id' => $procedureId,
            'starts_at' => $horarios[$indice],
        ]);

        expect($response->json('details.procedure_id'))->toBeNull();

        $response->assertCreated();
    }

    $this->assertDatabaseCount('appointments', 2);
});

it('deixa de listar o procedimento assim que a clínica desliga o agendamento online', function (): void {
    expect(listedProcedureIds(getPortalProcedures()->assertOk()))
        ->toContain($this->procedure->id);

    $this->procedure->forceFill(['available_online' => false])->save();

    expect(listedProcedureIds(getPortalProcedures()->assertOk()))
        ->not->toContain($this->procedure->id);
});
