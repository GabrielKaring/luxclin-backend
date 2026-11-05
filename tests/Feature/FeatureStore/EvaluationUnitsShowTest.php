<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\FeatureSnapshot;
use App\Models\Procedure;
use App\Models\User;
use App\Services\Ml\FeatureMaterializationService;
use App\Support\ProcedureFeatureKey;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

const EVALUATION_UNITS_TOKEN = 'internal-feature-store-secret-token';

function evaluationUnits(array $query = [], array $headers = [], ?string $token = EVALUATION_UNITS_TOKEN): TestResponse
{
    $url = '/api/internal/feature-store/evaluation-units';

    if ($query !== []) {
        $url .= '?'.http_build_query($query);
    }

    $auth = $token === null ? [] : ['Authorization' => 'Bearer '.$token];

    return test()->getJson($url, array_merge($auth, $headers));
}

function evaluationClient(Clinic $clinic, CarbonImmutable $featureDate): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $client = User::factory()->create([
        'clinic_id' => $clinic->id,
        'created_at' => $featureDate->subYear(),
    ]);
    $client->assignRole('client');

    return $client;
}

function evaluationAppointment(
    User $client,
    Procedure $procedure,
    CarbonImmutable $startsAt,
    AppointmentStatus $status = AppointmentStatus::Completed,
    ?string $clinicId = null,
): Appointment {
    return Appointment::factory()->create([
        'clinic_id' => $clinicId ?? $client->clinic_id,
        'client_id' => $client->id,
        'procedure_id' => $procedure->id,
        'starts_at' => $startsAt,
        'ends_at' => $startsAt->addMinutes(30),
        'status' => $status,
    ]);
}

function evaluationSnapshot(Clinic $clinic, User $client, CarbonImmutable $featureDate): FeatureSnapshot
{
    return FeatureSnapshot::factory()->for($clinic)->on($featureDate)->create(['client_id' => $client->id]);
}

function evaluationReturningClient(Clinic $clinic, Procedure $procedure, CarbonImmutable $featureDate): User
{
    $client = evaluationClient($clinic, $featureDate);
    evaluationAppointment($client, $procedure, $featureDate->subDays(30)->setTime(10, 0));
    evaluationAppointment($client, $procedure, $featureDate->addDays(30)->setTime(10, 0));
    evaluationSnapshot($clinic, $client, $featureDate);

    return $client;
}

beforeEach(function (): void {
    config(['ml.internal_token' => EVALUATION_UNITS_TOKEN]);
    Carbon::setTestNow(Carbon::parse('2026-11-04 12:00:00'));

    $this->clinic = Clinic::factory()->create();
    $this->featureDate = CarbonImmutable::parse('2026-04-01');
    $this->procedureA = Procedure::factory()->create(['clinic_id' => $this->clinic->id]);
    $this->procedureB = Procedure::factory()->create(['clinic_id' => $this->clinic->id]);
    $this->headers = ['X-Tenant-Id' => $this->clinic->id];
    $this->query = ['feature_date' => $this->featureDate->toDateString()];
});

afterEach(function (): void {
    Carbon::setTestNow();
    app(PermissionRegistrar::class)->setPermissionsTeamId(null);
});

describe('unidade de avaliação', function (): void {
    beforeEach(function (): void {
        config(['ml.evaluation_min_units' => 1]);
    });

    it('devolve as features do snapshot materializado em T, sem o atendimento de T+1, que entra só no desfecho', function (): void {
        $client = evaluationClient($this->clinic, $this->featureDate);
        evaluationAppointment($client, $this->procedureA, $this->featureDate->subDays(10)->setTime(10, 0));
        evaluationAppointment($client, $this->procedureA, $this->featureDate->addDay()->setTime(9, 0));

        app(FeatureMaterializationService::class)->materializeForClinic($this->clinic->id, $this->featureDate, minHistoryDays: 0);
        $snapshot = FeatureSnapshot::query()->where('client_id', $client->id)->sole();

        $response = evaluationUnits($this->query, $this->headers)->assertOk();

        expect(array_keys($response->json()))->toBe(['tenant_id', 'feature_date', 'feature_version', 'horizon_days', 'suppressed', 'units'])
            ->and($response->json('tenant_id'))->toBe($this->clinic->id)
            ->and($response->json('feature_date'))->toBe('2026-04-01')
            ->and($response->json('feature_version'))->toBe($snapshot->feature_version)
            ->and($response->json('horizon_days'))->toBe(180)
            ->and($response->json('suppressed'))->toBeFalse()
            ->and($response->json('units'))->toHaveCount(1);

        $unit = $response->json('units.0');

        expect(array_keys($unit))->toBe(['unit_id', 'history_days', 'values', 'outcome_procedure_ids'])
            ->and($unit['history_days'])->toBe($snapshot->history_days)
            ->and($unit['values'])->toEqual($snapshot->feature_values)
            ->and($unit['values'][ProcedureFeatureKey::count($this->procedureA->id)])->toEqual(1.0)
            ->and($unit['values'][ProcedureFeatureKey::daysSinceLast($this->procedureA->id)])->toEqual(10.0)
            ->and($unit['outcome_procedure_ids'])->toBe([$this->procedureA->id]);
    });

    it('conta o atendimento às 23:59:59 de T como histórico, e não como retorno', function (): void {
        $client = evaluationClient($this->clinic, $this->featureDate);
        evaluationAppointment($client, $this->procedureA, $this->featureDate->setTime(23, 59, 59));
        evaluationAppointment($client, $this->procedureB, $this->featureDate->addDays(5)->setTime(10, 0));
        evaluationSnapshot($this->clinic, $client, $this->featureDate);

        evaluationUnits($this->query, $this->headers)
            ->assertOk()
            ->assertJsonCount(1, 'units')
            ->assertJsonPath('units.0.outcome_procedure_ids', [$this->procedureB->id]);
    });

    it('devolve todos os procedimentos distintos do primeiro dia de retorno, ordenados, e nenhum de dia posterior', function (): void {
        $procedureC = Procedure::factory()->create(['clinic_id' => $this->clinic->id]);
        $client = evaluationClient($this->clinic, $this->featureDate);
        $firstReturn = $this->featureDate->addDays(20);

        evaluationAppointment($client, $this->procedureA, $this->featureDate->subDays(40)->setTime(10, 0));
        evaluationAppointment($client, $this->procedureB, $firstReturn->setTime(9, 0));
        evaluationAppointment($client, $this->procedureA, $firstReturn->setTime(11, 0));
        evaluationAppointment($client, $this->procedureB, $firstReturn->setTime(15, 0));
        evaluationAppointment($client, $procedureC, $firstReturn->addDay()->setTime(10, 0));
        evaluationSnapshot($this->clinic, $client, $this->featureDate);

        $expected = collect([$this->procedureA->id, $this->procedureB->id])->sort()->values()->all();

        evaluationUnits($this->query, $this->headers)
            ->assertOk()
            ->assertJsonCount(1, 'units')
            ->assertJsonPath('units.0.outcome_procedure_ids', $expected);
    });

    it('conta o retorno até o fim do dia T+180 e ignora o que começa à meia-noite de T+181', function (int $daysAfter, string $time, int $units): void {
        $client = evaluationClient($this->clinic, $this->featureDate);
        evaluationAppointment($client, $this->procedureA, $this->featureDate->subDays(10)->setTime(10, 0));
        evaluationAppointment($client, $this->procedureB, $this->featureDate->addDays($daysAfter)->setTimeFromTimeString($time));
        evaluationSnapshot($this->clinic, $client, $this->featureDate);

        evaluationUnits($this->query, $this->headers)->assertOk()->assertJsonCount($units, 'units');
    })->with([
        'retorno em T+180 23:59:59' => [180, '23:59:59', 1],
        'retorno em T+181 00:00:00' => [181, '00:00:00', 0],
    ]);

    it('não faz unidade de quem não tem histórico concluído até T ou retorno concluído depois', function (?AppointmentStatus $history, AppointmentStatus $return): void {
        $client = evaluationClient($this->clinic, $this->featureDate);

        if ($history !== null) {
            evaluationAppointment($client, $this->procedureA, $this->featureDate->subDays(10)->setTime(10, 0), $history);
        }

        evaluationAppointment($client, $this->procedureB, $this->featureDate->addDays(10)->setTime(10, 0), $return);
        evaluationSnapshot($this->clinic, $client, $this->featureDate);

        evaluationUnits($this->query, $this->headers)
            ->assertOk()
            ->assertJsonPath('suppressed', false)
            ->assertJsonPath('units', []);
    })->with([
        'sem nada até T' => [null, AppointmentStatus::Completed],
        'histórico não concluído' => [AppointmentStatus::Cancelled, AppointmentStatus::Completed],
        'retorno não concluído' => [AppointmentStatus::Completed, AppointmentStatus::Pending],
    ]);

    it('ignora o retorno da mesma paciente registrado em outra clínica', function (): void {
        $otherClinic = Clinic::factory()->create();
        $foreignProcedure = Procedure::factory()->create(['clinic_id' => $otherClinic->id]);
        $client = evaluationClient($this->clinic, $this->featureDate);

        evaluationAppointment($client, $this->procedureA, $this->featureDate->subDays(10)->setTime(10, 0));
        evaluationAppointment($client, $foreignProcedure, $this->featureDate->addDays(5)->setTime(10, 0), clinicId: $otherClinic->id);
        evaluationSnapshot($this->clinic, $client, $this->featureDate);

        evaluationUnits($this->query, $this->headers)->assertOk()->assertJsonPath('units', []);
    });

    it('não faz unidade de quem só tem histórico concluído até T em outra clínica', function (): void {
        $otherClinic = Clinic::factory()->create();
        $foreignProcedure = Procedure::factory()->create(['clinic_id' => $otherClinic->id]);
        $client = evaluationClient($this->clinic, $this->featureDate);

        evaluationAppointment($client, $foreignProcedure, $this->featureDate->subDays(10)->setTime(10, 0), clinicId: $otherClinic->id);
        evaluationAppointment($client, $this->procedureA, $this->featureDate->addDays(5)->setTime(10, 0));
        evaluationSnapshot($this->clinic, $client, $this->featureDate);

        evaluationUnits($this->query, $this->headers)->assertOk()->assertJsonPath('units', []);
    });

    it('mede o primeiro dia de retorno de cada paciente separadamente', function (): void {
        $earlyReturn = $this->featureDate->addDays(10);
        $lateReturn = $this->featureDate->addDays(40);

        $early = evaluationClient($this->clinic, $this->featureDate);
        evaluationAppointment($early, $this->procedureA, $this->featureDate->subDays(10)->setTime(10, 0));
        evaluationAppointment($early, $this->procedureA, $earlyReturn->setTime(10, 0));
        evaluationAppointment($early, $this->procedureB, $lateReturn->setTime(10, 0));
        evaluationSnapshot($this->clinic, $early, $this->featureDate);

        $late = evaluationClient($this->clinic, $this->featureDate);
        evaluationAppointment($late, $this->procedureA, $this->featureDate->subDays(10)->setTime(10, 0));
        evaluationAppointment($late, $this->procedureB, $lateReturn->setTime(10, 0));
        evaluationSnapshot($this->clinic, $late, $this->featureDate);

        $outcomes = evaluationUnits($this->query, $this->headers)->assertOk()->json('units.*.outcome_procedure_ids');

        expect($outcomes)->toEqualCanonicalizing([[$this->procedureA->id], [$this->procedureB->id]]);
    });

    it('não deixa o histórico de uma paciente formar a unidade de outra sem histórico', function (): void {
        $withHistory = evaluationClient($this->clinic, $this->featureDate);
        evaluationAppointment($withHistory, $this->procedureA, $this->featureDate->subDays(10)->setTime(10, 0));
        evaluationAppointment($withHistory, $this->procedureA, $this->featureDate->addDays(5)->setTime(10, 0));
        evaluationSnapshot($this->clinic, $withHistory, $this->featureDate);

        $withoutHistory = evaluationClient($this->clinic, $this->featureDate);
        evaluationAppointment($withoutHistory, $this->procedureB, $this->featureDate->addDays(5)->setTime(10, 0));
        evaluationSnapshot($this->clinic, $withoutHistory, $this->featureDate);

        evaluationUnits($this->query, $this->headers)
            ->assertOk()
            ->assertJsonCount(1, 'units')
            ->assertJsonPath('units.0.outcome_procedure_ids', [$this->procedureA->id]);
    });

    it('não faz unidade de quem só tem histórico concluído até T excluído', function (): void {
        $client = evaluationClient($this->clinic, $this->featureDate);
        evaluationAppointment($client, $this->procedureA, $this->featureDate->subDays(10)->setTime(10, 0))->delete();
        evaluationAppointment($client, $this->procedureB, $this->featureDate->addDays(5)->setTime(10, 0));
        evaluationSnapshot($this->clinic, $client, $this->featureDate);

        evaluationUnits($this->query, $this->headers)->assertOk()->assertJsonPath('units', []);
    });

    it('ignora o retorno excluído ao achar o primeiro dia de retorno', function (): void {
        $client = evaluationClient($this->clinic, $this->featureDate);
        evaluationAppointment($client, $this->procedureA, $this->featureDate->subDays(10)->setTime(10, 0));
        evaluationAppointment($client, $this->procedureA, $this->featureDate->addDays(5)->setTime(10, 0))->delete();
        evaluationAppointment($client, $this->procedureB, $this->featureDate->addDays(20)->setTime(10, 0));
        evaluationSnapshot($this->clinic, $client, $this->featureDate);

        evaluationUnits($this->query, $this->headers)
            ->assertOk()
            ->assertJsonCount(1, 'units')
            ->assertJsonPath('units.0.outcome_procedure_ids', [$this->procedureB->id]);
    });

    it('troca o client_id por um unit_id aleatório a cada resposta e não expõe client_id em parte alguma', function (): void {
        $clients = collect([
            evaluationReturningClient($this->clinic, $this->procedureA, $this->featureDate),
            evaluationReturningClient($this->clinic, $this->procedureA, $this->featureDate),
        ]);

        $first = evaluationUnits($this->query, $this->headers)->assertOk();
        $second = evaluationUnits($this->query, $this->headers)->assertOk();

        $firstIds = $first->json('units.*.unit_id');
        $secondIds = $second->json('units.*.unit_id');

        expect($firstIds)->toHaveCount(2)
            ->each->toBeUuid()
            ->and(array_intersect($firstIds, $secondIds))->toBe([])
            ->and(array_intersect($firstIds, $clients->pluck('id')->all()))->toBe([]);

        foreach ($clients as $client) {
            expect($first->getContent())->not->toContain($client->id)
                ->and($second->getContent())->not->toContain($client->id);
        }
    });
});

it('suprime as unidades abaixo do piso de 10 e as devolve a partir dele', function (int $returning, int $units, bool $suppressed): void {
    $client = evaluationClient($this->clinic, $this->featureDate);
    evaluationSnapshot($this->clinic, $client, $this->featureDate);

    for ($i = 0; $i < $returning; $i++) {
        evaluationReturningClient($this->clinic, $this->procedureA, $this->featureDate);
    }

    evaluationUnits($this->query, $this->headers)
        ->assertOk()
        ->assertJsonPath('suppressed', $suppressed)
        ->assertJsonCount($units, 'units');
})->with([
    'nenhuma unidade' => [0, 0, false],
    '9 unidades' => [9, 0, true],
    '10 unidades' => [10, 10, false],
]);

it('devolve 404 quando a clínica só tem materialização em T-1', function (): void {
    config(['ml.evaluation_min_units' => 1]);
    evaluationReturningClient($this->clinic, $this->procedureA, $this->featureDate->subDay());

    evaluationUnits($this->query, $this->headers)
        ->assertNotFound()
        ->assertJson(['error' => true, 'code' => 'NOT_FOUND']);
});

it('devolve 404 sem nenhuma unidade da outra clínica para o header de uma clínica sem materialização em T', function (): void {
    config(['ml.evaluation_min_units' => 1]);
    $otherClinic = Clinic::factory()->create();
    $foreignProcedure = Procedure::factory()->create(['clinic_id' => $otherClinic->id]);
    $foreignClient = evaluationReturningClient($otherClinic, $foreignProcedure, $this->featureDate);

    $response = evaluationUnits($this->query, $this->headers)
        ->assertNotFound()
        ->assertJson(['error' => true, 'code' => 'NOT_FOUND']);

    expect($response->getContent())->not->toContain($foreignClient->id)
        ->not->toContain($foreignProcedure->id)
        ->not->toContain('units');

    evaluationUnits($this->query, ['X-Tenant-Id' => $otherClinic->id])->assertOk()->assertJsonCount(1, 'units');
});

it('recusa com 401 sem token de serviço e com token errado', function (?string $token): void {
    evaluationReturningClient($this->clinic, $this->procedureA, $this->featureDate);

    evaluationUnits($this->query, $this->headers, $token)
        ->assertUnauthorized()
        ->assertJson(['error' => true, 'code' => 'UNAUTHENTICATED']);
})->with([
    'sem token' => [null],
    'token errado' => ['outro-token'],
]);

it('devolve 422 VALIDATION_ERROR para entrada inválida', function (array $query, ?string $tenant, array $fields): void {
    $headers = $tenant === null ? [] : ['X-Tenant-Id' => $tenant === 'clinic' ? $this->clinic->id : $tenant];

    evaluationUnits($query, $headers)
        ->assertUnprocessable()
        ->assertJson(['error' => true, 'code' => 'VALIDATION_ERROR'])
        ->assertJsonStructure(['details' => $fields]);
})->with([
    'sem X-Tenant-Id' => [['feature_date' => '2026-04-01'], null, ['tenant_id']],
    'X-Tenant-Id inválido' => [['feature_date' => '2026-04-01'], 'nao-e-uuid', ['tenant_id']],
    'sem feature_date' => [[], 'clinic', ['feature_date']],
    'feature_date fora do formato' => [['feature_date' => '01/04/2026'], 'clinic', ['feature_date']],
    'janela do desfecho fecha amanhã' => [['feature_date' => '2026-05-09'], 'clinic', ['feature_date']],
]);

it('aceita a feature_date cuja janela do desfecho fecha hoje', function (): void {
    evaluationUnits(['feature_date' => '2026-05-08'], $this->headers)->assertNotFound();
});
