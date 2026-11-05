<?php

declare(strict_types=1);

use App\DTOs\Ml\FeatureCompletenessData;
use App\Enums\AgeBand;
use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\DataSubjectRequest;
use App\Models\FeatureSnapshot;
use App\Models\Procedure;
use App\Models\ProcedureSequence;
use App\Models\User;
use App\Repositories\Contracts\ProcedureSequenceRepositoryInterface;
use App\Services\Ml\FeatureMaterializationService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

const SEQUENCE_BIRTH_25_TO_34 = '1995-01-01';
const SEQUENCE_BIRTH_35_TO_44 = '1985-01-01';
const SEQUENCE_BIRTH_TURNS_25_AFTER_FEATURE_DATE = '2001-06-16';
const SEQUENCE_CLIENT_SINCE = '2024-01-01';

beforeEach(function (): void {
    $this->featureDate = CarbonImmutable::parse('2026-06-15');
    $this->anchor = $this->featureDate->subDays(300)->setTime(10, 0);

    $this->travelTo($this->featureDate->addDays(5));

    $this->service = app(FeatureMaterializationService::class);
    $this->clinic = Clinic::factory()->create();

    $this->procedureX = Procedure::factory()->create(['clinic_id' => $this->clinic->id]);
    $this->procedureY = Procedure::factory()->create(['clinic_id' => $this->clinic->id]);
    $this->procedureZ = Procedure::factory()->create(['clinic_id' => $this->clinic->id]);
});

afterEach(function (): void {
    app(PermissionRegistrar::class)->setPermissionsTeamId(null);
});

function sequenceUser(string $clinicId, ?string $birthDate, string $role = 'client', array $attributes = []): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinicId);

    $user = User::factory()->create(array_merge([
        'clinic_id' => $clinicId,
        'birth_date' => $birthDate,
        'created_at' => CarbonImmutable::parse(SEQUENCE_CLIENT_SINCE),
    ], $attributes));
    $user->assignRole($role);

    app(PermissionRegistrar::class)->setPermissionsTeamId(null);

    return $user;
}

function sequenceVisit(object $test, User $client, Procedure $procedure, CarbonImmutable $startsAt): Appointment
{
    return Appointment::factory()->create([
        'clinic_id' => $test->clinic->id,
        'client_id' => $client->id,
        'professional_id' => User::factory()->create(['clinic_id' => $test->clinic->id])->id,
        'procedure_id' => $procedure->id,
        'starts_at' => $startsAt,
        'ends_at' => $startsAt->addMinutes(30),
        'status' => AppointmentStatus::Completed,
    ]);
}

/**
 * @return array<string, User>
 */
function sequenceScenario(object $test): array
{
    $t0 = $test->anchor;

    $xThreeTimesWithReturns = sequenceUser($test->clinic->id, SEQUENCE_BIRTH_25_TO_34);
    sequenceVisit($test, $xThreeTimesWithReturns, $test->procedureX, $t0);
    sequenceVisit($test, $xThreeTimesWithReturns, $test->procedureY, $t0->addDays(10));
    sequenceVisit($test, $xThreeTimesWithReturns, $test->procedureX, $t0->addDays(20));
    sequenceVisit($test, $xThreeTimesWithReturns, $test->procedureY, $t0->addDays(50));
    sequenceVisit($test, $xThreeTimesWithReturns, $test->procedureX, $t0->addDays(60));
    sequenceVisit($test, $xThreeTimesWithReturns, $test->procedureZ, $t0->addDays(70));

    $ySameDayAsX = sequenceUser($test->clinic->id, SEQUENCE_BIRTH_25_TO_34);
    sequenceVisit($test, $ySameDayAsX, $test->procedureX, $t0->setTime(11, 0));
    sequenceVisit($test, $ySameDayAsX, $test->procedureY, $t0->setTime(15, 0));
    sequenceVisit($test, $ySameDayAsX, $test->procedureZ, $t0->addDays(20));

    $returnBeyondHorizon = sequenceUser($test->clinic->id, SEQUENCE_BIRTH_25_TO_34);
    sequenceVisit($test, $returnBeyondHorizon, $test->procedureX, $t0->setTime(12, 0));
    sequenceVisit($test, $returnBeyondHorizon, $test->procedureY, $t0->addDays(181));

    $xThenX = sequenceUser($test->clinic->id, SEQUENCE_BIRTH_35_TO_44);
    sequenceVisit($test, $xThenX, $test->procedureX, $t0->setTime(13, 0));
    sequenceVisit($test, $xThenX, $test->procedureX, $t0->addDays(40));

    $withoutReturn = sequenceUser($test->clinic->id, SEQUENCE_BIRTH_35_TO_44);
    sequenceVisit($test, $withoutReturn, $test->procedureX, $t0->setTime(14, 0));

    $withoutX = sequenceUser($test->clinic->id, SEQUENCE_BIRTH_35_TO_44);
    sequenceVisit($test, $withoutX, $test->procedureZ, $t0->setTime(16, 0));
    sequenceVisit($test, $withoutX, $test->procedureY, $t0->addDays(5));

    $withoutBirthDate = sequenceUser($test->clinic->id, null);
    sequenceVisit($test, $withoutBirthDate, $test->procedureX, $t0->setTime(17, 0));
    sequenceVisit($test, $withoutBirthDate, $test->procedureZ, $t0->addDays(40));

    $turnsBandAfterFeatureDate = sequenceUser($test->clinic->id, SEQUENCE_BIRTH_TURNS_25_AFTER_FEATURE_DATE);
    sequenceVisit($test, $turnsBandAfterFeatureDate, $test->procedureX, $t0->setTime(18, 0));
    sequenceVisit($test, $turnsBandAfterFeatureDate, $test->procedureX, $t0->addDays(20)->setTime(18, 0));

    return compact('xThreeTimesWithReturns', 'ySameDayAsX', 'returnBeyondHorizon', 'xThenX', 'withoutReturn', 'withoutX', 'withoutBirthDate', 'turnsBandAfterFeatureDate');
}

function sequenceRow(string $clinicId, CarbonImmutable $featureDate, ?AgeBand $band, string $procedureId): ?ProcedureSequence
{
    return ProcedureSequence::query()
        ->where('clinic_id', $clinicId)
        ->whereDate('feature_date', $featureDate->toDateString())
        ->where('procedure_id', $procedureId)
        ->when(
            $band === null,
            fn ($query) => $query->whereNull('age_band'),
            fn ($query) => $query->where('age_band', $band?->value),
        )
        ->first();
}

it('grava a linha geral de X com a coorte em pacientes distintas com transição a partir de X, a base em quem tem qualquer transição, uma contagem por paciente em cada próximo e os dias da transição mais recente', function (): void {
    sequenceScenario($this);

    $this->service->materializeForClinic($this->clinic->id, $this->featureDate, minHistoryDays: 0);

    $row = sequenceRow($this->clinic->id, $this->featureDate, null, $this->procedureX->id);

    expect($row)->not->toBeNull()
        ->and($row->feature_version)->toBe((string) config('ml.feature_version'))
        ->and($row->horizon_days)->toBe(180)
        ->and($row->cohort_size)->toBe(5)
        ->and($row->band_size)->toBe(6)
        ->and($row->next_procedures)->toEqual([
            ['procedure_id' => $this->procedureZ->id, 'patients_count' => 3, 'band_count' => 3, 'days_p25' => 15.0, 'days_median' => 20.0, 'days_p75' => 30.0],
            ['procedure_id' => $this->procedureX->id, 'patients_count' => 2, 'band_count' => 3, 'days_p25' => 25.0, 'days_median' => 30.0, 'days_p75' => 35.0],
            ['procedure_id' => $this->procedureY->id, 'patients_count' => 1, 'band_count' => 2, 'days_p25' => 30.0, 'days_median' => 30.0, 'days_p75' => 30.0],
        ]);
});

it('grava linha de faixa só para as faixas com transição a partir de X, pela idade na feature_date, deixando quem não tem nascimento apenas no geral', function (): void {
    sequenceScenario($this);

    $this->service->materializeForClinic($this->clinic->id, $this->featureDate, minHistoryDays: 0);

    $bandsOfX = ProcedureSequence::query()
        ->where('procedure_id', $this->procedureX->id)
        ->get()
        ->map(fn (ProcedureSequence $row): ?int => $row->age_band?->value)
        ->sort()
        ->values()
        ->all();

    $band25 = sequenceRow($this->clinic->id, $this->featureDate, AgeBand::From25To34, $this->procedureX->id);
    $band35 = sequenceRow($this->clinic->id, $this->featureDate, AgeBand::From35To44, $this->procedureX->id);
    $band18 = sequenceRow($this->clinic->id, $this->featureDate, AgeBand::From18To24, $this->procedureX->id);

    expect($bandsOfX)->toBe([null, AgeBand::From18To24->value, AgeBand::From25To34->value, AgeBand::From35To44->value])
        ->and([$band25->cohort_size, $band25->band_size])->toBe([2, 2])
        ->and(collect($band25->next_procedures)->pluck('patients_count', 'procedure_id')->all())
        ->toEqual([$this->procedureZ->id => 2, $this->procedureY->id => 1])
        ->and([$band35->cohort_size, $band35->band_size])->toBe([1, 2])
        ->and(collect($band35->next_procedures)->map(fn (array $next): array => [$next['procedure_id'], $next['patients_count'], $next['band_count']])->all())
        ->toBe([[$this->procedureX->id, 1, 1]])
        ->and([$band18->cohort_size, $band18->band_size, $band18->next_procedures[0]['days_median']])->toEqual([1, 1, 20]);
});

it('mantém band_size maior ou igual a cohort_size e band_count maior ou igual a patients_count em todas as linhas', function (): void {
    sequenceScenario($this);

    $this->service->materializeForClinic($this->clinic->id, $this->featureDate, minHistoryDays: 0);

    $rows = ProcedureSequence::query()->where('clinic_id', $this->clinic->id)->get();

    expect($rows->count())->toBeGreaterThan(4);

    foreach ($rows as $row) {
        expect($row->band_size)->toBeGreaterThanOrEqual($row->cohort_size);

        foreach ($row->next_procedures as $next) {
            expect($next['band_count'])->toBeGreaterThanOrEqual($next['patients_count']);
        }
    }
});

it('deixa fora de todas as contagens cliente anonimizada, com pedido de exclusão ou sem papel de cliente', function (): void {
    $eligible = sequenceUser($this->clinic->id, SEQUENCE_BIRTH_25_TO_34);
    $anonymized = sequenceUser($this->clinic->id, SEQUENCE_BIRTH_35_TO_44, attributes: ['anonymized_at' => now()]);
    $deletionRequested = sequenceUser($this->clinic->id, SEQUENCE_BIRTH_35_TO_44);
    DataSubjectRequest::factory()->deletion()->create([
        'clinic_id' => $this->clinic->id,
        'client_id' => $deletionRequested->id,
    ]);
    $professional = sequenceUser($this->clinic->id, SEQUENCE_BIRTH_35_TO_44, 'professional');

    foreach ([$eligible, $anonymized, $deletionRequested, $professional] as $user) {
        sequenceVisit($this, $user, $this->procedureX, $this->anchor);
        sequenceVisit($this, $user, $this->procedureY, $this->anchor->addDays(10));
    }

    $this->service->materializeForClinic($this->clinic->id, $this->featureDate, minHistoryDays: 0);

    $general = sequenceRow($this->clinic->id, $this->featureDate, null, $this->procedureX->id);

    expect([$general->cohort_size, $general->band_size])->toBe([1, 1])
        ->and($general->next_procedures[0]['patients_count'])->toBe(1)
        ->and($general->next_procedures[0]['band_count'])->toBe(1)
        ->and(ProcedureSequence::query()->where('age_band', AgeBand::From35To44->value)->exists())->toBeFalse();
});

it('conta a transição de X feito perto da feature_date com retorno até o fim dela, e não a de retorno no dia seguinte, na coorte e na base', function (): void {
    $returnedOnFeatureDate = sequenceUser($this->clinic->id, SEQUENCE_BIRTH_25_TO_34);
    sequenceVisit($this, $returnedOnFeatureDate, $this->procedureX, $this->featureDate->subDays(10)->setTime(10, 0));
    sequenceVisit($this, $returnedOnFeatureDate, $this->procedureY, $this->featureDate->setTime(23, 30));

    $returnedAfterFeatureDate = sequenceUser($this->clinic->id, SEQUENCE_BIRTH_25_TO_34);
    sequenceVisit($this, $returnedAfterFeatureDate, $this->procedureX, $this->featureDate->subDays(3)->setTime(10, 0));
    sequenceVisit($this, $returnedAfterFeatureDate, $this->procedureY, $this->featureDate->addDay()->setTime(0, 30));

    $this->service->materializeForClinic($this->clinic->id, $this->featureDate, minHistoryDays: 0);

    $general = sequenceRow($this->clinic->id, $this->featureDate, null, $this->procedureX->id);

    expect([$general->cohort_size, $general->band_size])->toBe([1, 1])
        ->and($general->next_procedures)->toEqual([
            ['procedure_id' => $this->procedureY->id, 'patients_count' => 1, 'band_count' => 1, 'days_p25' => 10.0, 'days_median' => 10.0, 'days_p75' => 10.0],
        ]);
});

it('substitui as linhas da mesma clínica e data ao materializar de novo, sem duplicar nem tocar outra data ou outra clínica', function (): void {
    $stays = sequenceUser($this->clinic->id, null);
    sequenceVisit($this, $stays, $this->procedureX, $this->anchor);
    sequenceVisit($this, $stays, $this->procedureY, $this->anchor->addDays(10));

    $leaves = sequenceUser($this->clinic->id, null);
    $leavingVisit = sequenceVisit($this, $leaves, $this->procedureZ, $this->anchor->setTime(11, 0));
    sequenceVisit($this, $leaves, $this->procedureY, $this->anchor->addDays(20));

    $otherDate = ProcedureSequence::factory()->on($this->featureDate->subDay())->create([
        'clinic_id' => $this->clinic->id,
        'procedure_id' => $this->procedureZ->id,
    ]);
    $otherClinic = ProcedureSequence::factory()->on($this->featureDate)->create();

    $this->service->materializeForClinic($this->clinic->id, $this->featureDate, minHistoryDays: 0);

    $leavingVisit->update(['status' => AppointmentStatus::Cancelled]);

    $this->service->materializeForClinic($this->clinic->id, $this->featureDate, minHistoryDays: 0);

    $sameDate = ProcedureSequence::query()
        ->where('clinic_id', $this->clinic->id)
        ->whereDate('feature_date', $this->featureDate->toDateString())
        ->get();

    expect($sameDate->pluck('procedure_id')->all())->toBe([$this->procedureX->id])
        ->and(ProcedureSequence::query()->whereKey($otherDate->id)->exists())->toBeTrue()
        ->and(ProcedureSequence::query()->whereKey($otherClinic->id)->exists())->toBeTrue();
});

it('apaga as sequências da clínica e data ao materializar de novo quando nenhuma cliente segue elegível, sem tocar outra data ou outra clínica', function (): void {
    $only = sequenceUser($this->clinic->id, SEQUENCE_BIRTH_25_TO_34);
    sequenceVisit($this, $only, $this->procedureX, $this->anchor);
    sequenceVisit($this, $only, $this->procedureY, $this->anchor->addDays(10));

    $otherDate = ProcedureSequence::factory()->on($this->featureDate->subDay())->create([
        'clinic_id' => $this->clinic->id,
        'procedure_id' => $this->procedureZ->id,
    ]);
    $otherClinic = ProcedureSequence::factory()->on($this->featureDate)->create();

    $this->service->materializeForClinic($this->clinic->id, $this->featureDate, minHistoryDays: 0);

    $only->update(['anonymized_at' => now()]);

    $measure = $this->service->materializeForClinic($this->clinic->id, $this->featureDate, minHistoryDays: 0);

    expect(ProcedureSequence::query()->where('clinic_id', $this->clinic->id)->pluck('id')->all())->toBe([$otherDate->id])
        ->and(ProcedureSequence::query()->whereKey($otherClinic->id)->exists())->toBeTrue()
        ->and($measure)->toEqual(FeatureCompletenessData::empty());
});

it('não deixa o snapshot da clínica e data gravado quando a gravação das sequências falha', function (): void {
    $client = sequenceUser($this->clinic->id, SEQUENCE_BIRTH_25_TO_34);
    sequenceVisit($this, $client, $this->procedureX, $this->anchor);

    $this->app->bind(ProcedureSequenceRepositoryInterface::class, fn (): ProcedureSequenceRepositoryInterface => new class implements ProcedureSequenceRepositoryInterface
    {
        public function findFor(string $clinicId, CarbonImmutable $featureDate, ?AgeBand $band, string $procedureId): ?ProcedureSequence
        {
            return null;
        }

        public function replaceForDate(string $clinicId, CarbonImmutable $featureDate, array $rows): void
        {
            throw new RuntimeException('falha ao gravar sequências');
        }
    });

    expect(fn () => app(FeatureMaterializationService::class)->materializeForClinic($this->clinic->id, $this->featureDate, minHistoryDays: 0))
        ->toThrow(RuntimeException::class, 'falha ao gravar sequências')
        ->and(FeatureSnapshot::query()->where('clinic_id', $this->clinic->id)->count())->toBe(0);
});

it('não grava nenhum client_id no conteúdo das sequências', function (): void {
    $clients = sequenceScenario($this);

    $this->service->materializeForClinic($this->clinic->id, $this->featureDate, minHistoryDays: 0);

    $stored = json_encode(DB::table('ml_procedure_sequences')->get()->all(), JSON_THROW_ON_ERROR);

    expect(DB::table('ml_procedure_sequences')->count())->toBeGreaterThan(0);

    foreach ($clients as $client) {
        expect($stored)->not->toContain($client->id);
    }
});
