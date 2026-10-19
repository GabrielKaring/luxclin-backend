<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Enums\FeatureName;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\DataSubjectRequest;
use App\Models\FeatureSnapshot;
use App\Models\Procedure;
use App\Models\User;
use App\Services\Ml\FeatureMaterializationService;
use App\Support\ProcedureFeatureKey;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

function featureStoreClient(string $clinicId, array $attributes = []): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinicId);

    $client = User::factory()->create(array_merge(['clinic_id' => $clinicId], $attributes));
    $client->assignRole('client');

    return $client;
}

/**
 * @return list<array{client_id: string, feature_version: string, history_days: int, feature_values: array<string, float|null>}>
 */
function featureStoreRows(string $clinicId, CarbonImmutable $featureDate): array
{
    return FeatureSnapshot::query()
        ->where('clinic_id', $clinicId)
        ->where('feature_date', $featureDate->toDateString())
        ->get()
        ->map(fn (FeatureSnapshot $snapshot): array => [
            'client_id' => $snapshot->client_id,
            'feature_version' => $snapshot->feature_version,
            'history_days' => $snapshot->history_days,
            'feature_values' => array_map(
                fn (float|int|null $value): ?float => $value === null ? null : (float) $value,
                $snapshot->feature_values,
            ),
        ])
        ->all();
}

function featureStoreRowFor(string $clinicId, CarbonImmutable $featureDate, string $clientId): ?array
{
    return collect(featureStoreRows($clinicId, $featureDate))->firstWhere('client_id', $clientId);
}

beforeEach(function (): void {
    $this->featureDate = CarbonImmutable::parse('2026-06-15');

    $this->travelTo($this->featureDate);

    $this->service = app(FeatureMaterializationService::class);
    $this->clinic = Clinic::factory()->create();
    $this->professional = User::factory()->create(['clinic_id' => $this->clinic->id]);
    $this->procedure = Procedure::factory()->create(['clinic_id' => $this->clinic->id]);
});

afterEach(function (): void {
    app(PermissionRegistrar::class)->setPermissionsTeamId(null);
});

function featureStoreAppointment(
    string $clinicId,
    string $clientId,
    string $professionalId,
    string $procedureId,
    CarbonImmutable $startsAt,
    AppointmentStatus $status,
    float $price,
): Appointment {
    return Appointment::factory()->create([
        'clinic_id' => $clinicId,
        'client_id' => $clientId,
        'professional_id' => $professionalId,
        'procedure_id' => $procedureId,
        'starts_at' => $startsAt,
        'ends_at' => $startsAt->addHour(),
        'status' => $status,
        'price' => $price,
    ]);
}

it('materializa clientes elegíveis mesmo sem team id de permissão ativo, excluindo anonimizados, pedidos de exclusão em qualquer status, outra clínica e outro papel', function (): void {
    $otherClinic = Clinic::factory()->create();

    $eligible = featureStoreClient($this->clinic->id);
    featureStoreClient($this->clinic->id, ['anonymized_at' => now()]);

    $deletionPending = featureStoreClient($this->clinic->id);
    DataSubjectRequest::factory()->deletion()->create([
        'clinic_id' => $this->clinic->id,
        'client_id' => $deletionPending->id,
    ]);

    $deletionCompleted = featureStoreClient($this->clinic->id);
    DataSubjectRequest::factory()->deletion()->completed()->create([
        'clinic_id' => $this->clinic->id,
        'client_id' => $deletionCompleted->id,
    ]);

    featureStoreClient($otherClinic->id);

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
    $professionalUser = User::factory()->create(['clinic_id' => $this->clinic->id]);
    $professionalUser->assignRole('professional');

    app(PermissionRegistrar::class)->setPermissionsTeamId(null);

    $this->service->materializeForClinic($this->clinic->id, $this->featureDate, minHistoryDays: 0);

    expect(collect(featureStoreRows($this->clinic->id, $this->featureDate))->pluck('client_id')->all())
        ->toBe([$eligible->id]);
});

it('conta agendamento a 364 dias dentro da janela anual, exclui o de 365 dias e ignora o posterior à feature_date', function (): void {
    $client = featureStoreClient($this->clinic->id);

    featureStoreAppointment(
        $this->clinic->id,
        $client->id,
        $this->professional->id,
        $this->procedure->id,
        $this->featureDate->subDays(364),
        AppointmentStatus::Completed,
        100.0,
    );

    featureStoreAppointment(
        $this->clinic->id,
        $client->id,
        $this->professional->id,
        $this->procedure->id,
        $this->featureDate->subDays(365),
        AppointmentStatus::Completed,
        50.0,
    );

    featureStoreAppointment(
        $this->clinic->id,
        $client->id,
        $this->professional->id,
        $this->procedure->id,
        $this->featureDate->addDay(),
        AppointmentStatus::Completed,
        999.0,
    );

    app(PermissionRegistrar::class)->setPermissionsTeamId(null);

    $this->service->materializeForClinic($this->clinic->id, $this->featureDate, minHistoryDays: 0);

    $row = featureStoreRowFor($this->clinic->id, $this->featureDate, $client->id);

    expect($row['feature_values'][FeatureName::AppointmentsCountLifetime->value])->toBe(2.0)
        ->and($row['feature_values'][FeatureName::AppointmentsCount365d->value])->toBe(1.0)
        ->and($row['feature_values'][FeatureName::Revenue365d->value])->toBe(100.0);
});

it('devolve revenue_365d como 0.0 mas avg_ticket_365d como null quando não há atendimento concluído na janela', function (): void {
    $client = featureStoreClient($this->clinic->id);

    featureStoreAppointment(
        $this->clinic->id,
        $client->id,
        $this->professional->id,
        $this->procedure->id,
        $this->featureDate->subDays(10),
        AppointmentStatus::Pending,
        200.0,
    );

    app(PermissionRegistrar::class)->setPermissionsTeamId(null);

    $this->service->materializeForClinic($this->clinic->id, $this->featureDate, minHistoryDays: 0);

    $row = featureStoreRowFor($this->clinic->id, $this->featureDate, $client->id);

    expect($row['feature_values'][FeatureName::AvgTicket365d->value])->toBeNull()
        ->and($row['feature_values'][FeatureName::Revenue365d->value])->toBe(0.0);
});

it('avg_days_between_appointments_365d fica null com um único agendamento e numérico com dois ou mais', function (): void {
    $single = featureStoreClient($this->clinic->id);
    featureStoreAppointment(
        $this->clinic->id,
        $single->id,
        $this->professional->id,
        $this->procedure->id,
        $this->featureDate->subDays(10),
        AppointmentStatus::Completed,
        100.0,
    );

    $repeated = featureStoreClient($this->clinic->id);
    featureStoreAppointment(
        $this->clinic->id,
        $repeated->id,
        $this->professional->id,
        $this->procedure->id,
        $this->featureDate->subDays(60),
        AppointmentStatus::Completed,
        100.0,
    );
    featureStoreAppointment(
        $this->clinic->id,
        $repeated->id,
        $this->professional->id,
        $this->procedure->id,
        $this->featureDate->subDays(30),
        AppointmentStatus::Completed,
        100.0,
    );

    app(PermissionRegistrar::class)->setPermissionsTeamId(null);

    $this->service->materializeForClinic($this->clinic->id, $this->featureDate, minHistoryDays: 0);

    expect(featureStoreRowFor($this->clinic->id, $this->featureDate, $single->id)['feature_values'][FeatureName::AvgDaysBetweenAppointments365d->value])
        ->toBeNull()
        ->and(featureStoreRowFor($this->clinic->id, $this->featureDate, $repeated->id)['feature_values'][FeatureName::AvgDaysBetweenAppointments365d->value])
        ->toBe(30.0);
});

it('calcula age_band_years pelo limite inferior da faixa etária, com null sem data de nascimento e com nascimento futuro', function (): void {
    $withAge = featureStoreClient($this->clinic->id, [
        'birth_date' => $this->featureDate->subYears(34)->toDateString(),
    ]);
    $noBirthDate = featureStoreClient($this->clinic->id, ['birth_date' => null]);
    $futureBirth = featureStoreClient($this->clinic->id, [
        'birth_date' => $this->featureDate->addYear()->toDateString(),
    ]);

    app(PermissionRegistrar::class)->setPermissionsTeamId(null);

    $this->service->materializeForClinic($this->clinic->id, $this->featureDate, minHistoryDays: 0);

    expect(featureStoreRowFor($this->clinic->id, $this->featureDate, $withAge->id)['feature_values'][FeatureName::AgeBandYears->value])->toBe(25.0)
        ->and(featureStoreRowFor($this->clinic->id, $this->featureDate, $noBirthDate->id)['feature_values'][FeatureName::AgeBandYears->value])->toBeNull()
        ->and(featureStoreRowFor($this->clinic->id, $this->featureDate, $futureBirth->id)['feature_values'][FeatureName::AgeBandYears->value])->toBeNull();
});

it('distinct_procedures_lifetime conta só concluídos e bate com a quantidade de chaves procedure_*_count_lifetime', function (): void {
    $client = featureStoreClient($this->clinic->id);
    $procedureA = Procedure::factory()->create(['clinic_id' => $this->clinic->id]);
    $procedureB = Procedure::factory()->create(['clinic_id' => $this->clinic->id]);
    $procedureC = Procedure::factory()->create(['clinic_id' => $this->clinic->id]);

    featureStoreAppointment(
        $this->clinic->id,
        $client->id,
        $this->professional->id,
        $procedureA->id,
        $this->featureDate->subDays(5),
        AppointmentStatus::Completed,
        100.0,
    );
    featureStoreAppointment(
        $this->clinic->id,
        $client->id,
        $this->professional->id,
        $procedureB->id,
        $this->featureDate->subDays(3),
        AppointmentStatus::Completed,
        100.0,
    );
    featureStoreAppointment(
        $this->clinic->id,
        $client->id,
        $this->professional->id,
        $procedureC->id,
        $this->featureDate->subDays(1),
        AppointmentStatus::Pending,
        100.0,
    );

    app(PermissionRegistrar::class)->setPermissionsTeamId(null);

    $this->service->materializeForClinic($this->clinic->id, $this->featureDate, minHistoryDays: 0);

    $row = featureStoreRowFor($this->clinic->id, $this->featureDate, $client->id);

    $procedureCountKeys = collect($row['feature_values'])
        ->keys()
        ->filter(fn (string $key): bool => str_starts_with($key, 'procedure_') && str_ends_with($key, '_count_lifetime'));

    expect($row['feature_values'][FeatureName::DistinctProceduresLifetime->value])->toBe(2.0)
        ->and($procedureCountKeys->count())->toBe(2)
        ->and($row['feature_values'])->toHaveKey(ProcedureFeatureKey::count($procedureA->id))
        ->and($row['feature_values'])->toHaveKey(ProcedureFeatureKey::count($procedureB->id))
        ->and($row['feature_values'])->not->toHaveKey(ProcedureFeatureKey::count($procedureC->id));
});

it('calcula history_days a partir do agendamento mais antigo quando ele é anterior ao cadastro', function (): void {
    $client = featureStoreClient($this->clinic->id, [
        'created_at' => $this->featureDate->subDays(10),
    ]);

    featureStoreAppointment(
        $this->clinic->id,
        $client->id,
        $this->professional->id,
        $this->procedure->id,
        $this->featureDate->subDays(50),
        AppointmentStatus::Completed,
        100.0,
    );

    app(PermissionRegistrar::class)->setPermissionsTeamId(null);

    $this->service->materializeForClinic($this->clinic->id, $this->featureDate, minHistoryDays: 0);

    $row = featureStoreRowFor($this->clinic->id, $this->featureDate, $client->id);

    expect($row['history_days'])->toBe(50);
});

it('grava todas as chaves de FeatureName::values() para cliente sem nenhum histórico', function (): void {
    $client = featureStoreClient($this->clinic->id);

    app(PermissionRegistrar::class)->setPermissionsTeamId(null);

    $this->service->materializeForClinic($this->clinic->id, $this->featureDate, minHistoryDays: 0);

    $row = featureStoreRowFor($this->clinic->id, $this->featureDate, $client->id);

    expect(array_keys($row['feature_values']))->toEqualCanonicalizing(FeatureName::values())
        ->and($row['feature_values'][FeatureName::AppointmentsCountLifetime->value])->toBe(0.0)
        ->and($row['feature_values'][FeatureName::Revenue365d->value])->toBe(0.0)
        ->and($row['feature_values'][FeatureName::DaysSinceLastAppointment->value])->toBeNull()
        ->and($row['feature_values'][FeatureName::AvgTicket365d->value])->toBeNull();
});

it('reprocessar a mesma feature_date produz exatamente o mesmo vetor gravado, mesmo dias depois, no relógio real', function (): void {
    $richClient = featureStoreClient($this->clinic->id);
    $emptyClient = featureStoreClient($this->clinic->id);
    $procedureB = Procedure::factory()->create(['clinic_id' => $this->clinic->id]);

    featureStoreAppointment(
        $this->clinic->id,
        $richClient->id,
        $this->professional->id,
        $this->procedure->id,
        $this->featureDate->subDays(340),
        AppointmentStatus::Completed,
        150.5,
    );
    featureStoreAppointment(
        $this->clinic->id,
        $richClient->id,
        $this->professional->id,
        $procedureB->id,
        $this->featureDate->subDays(10),
        AppointmentStatus::Completed,
        300.0,
    );
    featureStoreAppointment(
        $this->clinic->id,
        $richClient->id,
        $this->professional->id,
        $this->procedure->id,
        $this->featureDate->subDays(5),
        AppointmentStatus::Pending,
        999.0,
    );
    featureStoreAppointment(
        $this->clinic->id,
        $richClient->id,
        $this->professional->id,
        $procedureB->id,
        $this->featureDate->subDays(400),
        AppointmentStatus::Cancelled,
        80.0,
    );
    featureStoreAppointment(
        $this->clinic->id,
        $richClient->id,
        $this->professional->id,
        $this->procedure->id,
        $this->featureDate->subDays(3),
        AppointmentStatus::NoShow,
        60.0,
    );

    app(PermissionRegistrar::class)->setPermissionsTeamId(null);

    $this->service->materializeForClinic($this->clinic->id, $this->featureDate, minHistoryDays: 0);

    $firstRun = collect(featureStoreRows($this->clinic->id, $this->featureDate))
        ->keyBy('client_id')
        ->sortKeys()
        ->all();

    $this->travel(3)->days();

    $this->service->materializeForClinic($this->clinic->id, $this->featureDate, minHistoryDays: 0);

    $secondRun = collect(featureStoreRows($this->clinic->id, $this->featureDate))
        ->keyBy('client_id')
        ->sortKeys()
        ->all();

    expect($secondRun)->toBe($firstRun)
        ->and(array_keys($firstRun))->toEqualCanonicalizing([$richClient->id, $emptyClient->id]);

    $snapshots = FeatureSnapshot::query()
        ->where('clinic_id', $this->clinic->id)
        ->where('feature_date', $this->featureDate->toDateString())
        ->get()
        ->keyBy('client_id');

    expect($snapshots)->toHaveCount(2)
        ->and($snapshots->get($richClient->id)->feature_values)->toEqual($firstRun[$richClient->id]['feature_values'])
        ->and($snapshots->get($richClient->id)->history_days)->toBe($firstRun[$richClient->id]['history_days'])
        ->and($snapshots->get($richClient->id)->feature_version)->toBe($firstRun[$richClient->id]['feature_version'])
        ->and($snapshots->get($emptyClient->id)->feature_values)->toEqual($firstRun[$emptyClient->id]['feature_values']);
});

it('ignora agendamento com soft delete no agregado', function (): void {
    $client = featureStoreClient($this->clinic->id);

    $appointment = featureStoreAppointment(
        $this->clinic->id,
        $client->id,
        $this->professional->id,
        $this->procedure->id,
        $this->featureDate->subDays(5),
        AppointmentStatus::Completed,
        300.0,
    );
    $appointment->delete();

    app(PermissionRegistrar::class)->setPermissionsTeamId(null);

    $this->service->materializeForClinic($this->clinic->id, $this->featureDate, minHistoryDays: 0);

    $row = featureStoreRowFor($this->clinic->id, $this->featureDate, $client->id);

    expect($row['feature_values'][FeatureName::AppointmentsCountLifetime->value])->toBe(0.0)
        ->and($row['feature_values'][FeatureName::Revenue365d->value])->toBe(0.0);
});
