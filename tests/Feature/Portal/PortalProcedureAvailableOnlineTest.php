<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\Procedure;
use App\Models\Room;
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
 * LUX-159: `available_online` é o interruptor da clínica para dizer o que o
 * paciente pode marcar sozinho. O portal precisa recusar o procedimento
 * desligado; a recepção, que agenda em nome da clínica, não é afetada.
 */
beforeEach(function (): void {
    // 12:00 UTC = 09:00 em São Paulo, dentro da janela 08:00–18:00 da clínica:
    // os horários abaixo ficam determinísticos e sempre no futuro.
    Carbon::setTestNow('2026-09-09 12:00:00');

    PortalFixtures::boot($this);
});

/**
 * Mensagem específica do card: o procedimento existe e está ativo, apenas não é
 * agendável pelo paciente.
 */
const OFFLINE_PROCEDURE_MESSAGE = 'Este procedimento não está disponível para agendamento online.';

/** Mensagem genérica de procedimento inexistente/inativo, que o card separa da acima. */
const UNKNOWN_PROCEDURE_MESSAGE = 'Procedimento não encontrado ou inativo.';

/**
 * Procedimento ativo da clínica do teste, com o profissional já habilitado, e
 * com `available_online` no valor informado.
 */
function procedureAvailableOnline(bool $availableOnline, array $overrides = []): Procedure
{
    /** @var TestCase $test */
    $test = test();

    $procedure = Procedure::factory()->create([
        'clinic_id' => $test->clinic->id,
        'duration_minutes' => 60,
        'equipment_id' => null,
        'is_active' => true,
        'available_online' => $availableOnline,
        ...$overrides,
    ]);

    PortalFixtures::enableProfessional($procedure, $test->professional);

    return $procedure;
}

/** Dispara o POST do portal como o cliente autenticado, num horário válido. */
function postPortalWithProcedure(string $procedureId): TestResponse
{
    /** @var TestCase $test */
    $test = test();

    Passport::actingAs($test->client);

    return $test->postJson('/api/v1/portal/appointments', [
        'professional_id' => $test->professional->id,
        'procedure_id' => $procedureId,
        'starts_at' => '2026-09-10T09:00:00',
    ]);
}

// ─── CA 01 — portal recusa procedimento fora do agendamento online ───────────

it('recusa no portal o agendamento de procedimento com available_online = false', function (): void {
    $offline = procedureAvailableOnline(false);

    postPortalWithProcedure($offline->id)
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonValidationErrors('procedure_id', 'details');

    $this->assertDatabaseCount('appointments', 0);
});

it('devolve no portal a mensagem própria do procedimento offline, não a de inexistente', function (): void {
    $offline = procedureAvailableOnline(false);

    $response = postPortalWithProcedure($offline->id)->assertUnprocessable();

    // A distinção é o ponto do card: o procedimento existe e está ativo.
    expect($response->json('details.procedure_id'))
        ->toBe([OFFLINE_PROCEDURE_MESSAGE])
        ->not->toContain(UNKNOWN_PROCEDURE_MESSAGE);
});

it('recusa no portal o procedimento offline antes de cobrar o vínculo do profissional', function (): void {
    // Profissional da clínica sem vínculo com o procedimento: o motivo devolvido
    // ainda precisa ser o interruptor online, que é a recusa mais específica.
    $offline = procedureAvailableOnline(false);
    $offline->professionals()->detach();

    $response = postPortalWithProcedure($offline->id)->assertUnprocessable();

    expect($response->json('details.procedure_id'))->toBe([OFFLINE_PROCEDURE_MESSAGE]);
});

// ─── CA 02 / CA 04 — o caminho feliz do portal segue intacto ─────────────────

it('cria pelo portal o agendamento de procedimento com available_online = true', function (): void {
    $online = procedureAvailableOnline(true);

    postPortalWithProcedure($online->id)
        ->assertCreated()
        ->assertJsonPath('data.procedure.id', $online->id);

    $this->assertDatabaseHas('appointments', [
        'client_id' => $this->client->id,
        'procedure_id' => $online->id,
        'status' => 'pending',
    ]);
});

it('deixa de recusar no portal assim que a clínica liga o available_online do procedimento', function (): void {
    $procedure = procedureAvailableOnline(false);

    postPortalWithProcedure($procedure->id)->assertUnprocessable();

    $procedure->forceFill(['available_online' => true])->save();

    postPortalWithProcedure($procedure->id)->assertCreated();

    $this->assertDatabaseCount('appointments', 1);
});

// ─── Caminhos estranhos: precedência das outras recusas ──────────────────────

it('mantém a mensagem genérica no portal para procedimento inativo e offline', function (): void {
    // Inativo não existe para o agendamento: não pode ganhar a mensagem que
    // afirma que o procedimento está apenas indisponível online.
    $procedure = procedureAvailableOnline(false, ['is_active' => false]);

    $response = postPortalWithProcedure($procedure->id)->assertUnprocessable();

    expect($response->json('details.procedure_id'))->toBe([UNKNOWN_PROCEDURE_MESSAGE]);
});

it('recusa no portal por tenant, não pelo interruptor online, procedimento offline de outra clínica', function (): void {
    $otherClinic = Clinic::factory()->create();

    $foreign = Procedure::factory()->create([
        'clinic_id' => $otherClinic->id,
        'duration_minutes' => 60,
        'equipment_id' => null,
        'available_online' => false,
    ]);

    $response = postPortalWithProcedure($foreign->id)->assertUnprocessable();

    // O isolamento de tenant vem primeiro: nada na resposta pode revelar o
    // estado de um procedimento de outra clínica.
    expect($response->json('details.procedure_id'))
        ->toBe(['O registro informado não pertence à sua clínica.'])
        ->not->toContain(OFFLINE_PROCEDURE_MESSAGE);

    $this->assertDatabaseCount('appointments', 0);
});

// ─── CA 03 — a recepção não é afetada pelo interruptor do portal ─────────────

it('permite à recepção agendar procedimento com available_online = false', function (array $roles): void {
    $offline = procedureAvailableOnline(false);

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    $staff = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $staff->assignRole($roles);

    $room = Room::factory()->create(['clinic_id' => $this->clinic->id]);

    Passport::actingAs($staff);

    $this->postJson('/api/v1/appointments', [
        'client_id' => $this->client->id,
        'professional_id' => $this->professional->id,
        'procedure_id' => $offline->id,
        'room_id' => $room->id,
        'starts_at' => '2026-09-10T09:00:00-03:00',
    ])->assertCreated();

    $this->assertDatabaseHas('appointments', [
        'client_id' => $this->client->id,
        'procedure_id' => $offline->id,
        'room_id' => $room->id,
    ]);
})->with([
    'recepcionista' => [['receptionist']],
    'admin' => [['admin']],
    'owner' => [['owner']],
]);

// ─── O interruptor vindo do fluxo real de cadastro da clínica ────────────────
//
// Os cenários acima nascem da factory, cujo default é `true`. O contrato de
// cadastro tem o default oposto (`false`): procedimento novo só entra no portal
// depois que a clínica liga o interruptor. Sem os casos abaixo, uma inversão
// desse default passaria despercebida — a factory mascararia a regressão.

/** Admin da clínica do teste, para exercitar o cadastro de procedimentos. */
function portalClinicAdmin(): User
{
    /** @var TestCase $test */
    $test = test();

    app(PermissionRegistrar::class)->setPermissionsTeamId($test->clinic->id);

    $admin = User::factory()->create(['clinic_id' => $test->clinic->id, 'is_active' => true]);
    $admin->assignRole('admin');

    return $admin;
}

/** Cadastra um procedimento pela API administrativa, com o profissional já vinculado. */
function createProcedureViaApi(array $extra = []): TestResponse
{
    /** @var TestCase $test */
    $test = test();

    Passport::actingAs(portalClinicAdmin());

    return $test->postJson('/api/v1/procedures', [
        'name' => 'Procedimento Cadastrado pela Clínica',
        'duration_minutes' => 60,
        'price' => 150.00,
        'commission_type' => 'percentage',
        'commission_value' => 20,
        'professional_ids' => [$test->professional->id],
        ...$extra,
    ]);
}

it('cadastra procedimento com o interruptor online desligado quando a clínica não informa available_online', function (): void {
    createProcedureViaApi()
        ->assertCreated()
        ->assertJsonPath('data.available_online', false);
});

it('recusa no portal o procedimento recém-cadastrado cujo available_online a clínica não ligou', function (): void {
    $created = createProcedureViaApi()->assertCreated();

    $response = postPortalWithProcedure($created->json('data.id'))->assertUnprocessable();

    expect($response->json('details.procedure_id'))->toBe([OFFLINE_PROCEDURE_MESSAGE]);

    $this->assertDatabaseCount('appointments', 0);
});

it('aceita no portal o procedimento cadastrado já com available_online = true', function (): void {
    $created = createProcedureViaApi(['available_online' => true])->assertCreated();

    postPortalWithProcedure($created->json('data.id'))->assertCreated();

    $this->assertDatabaseHas('appointments', [
        'client_id' => $this->client->id,
        'procedure_id' => $created->json('data.id'),
    ]);
});
