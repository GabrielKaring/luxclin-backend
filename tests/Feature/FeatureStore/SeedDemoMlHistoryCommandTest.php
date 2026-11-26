<?php

declare(strict_types=1);

use App\Enums\AgeBand;
use App\Enums\AppointmentStatus;
use App\Enums\PlanCode;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\ClinicSubscription;
use App\Models\FeatureSnapshot;
use App\Models\Procedure;
use App\Models\ProfessionalProfile;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Console\OutputStyle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Question\Question;
use Tests\Support\PassportProxyClient;

uses(RefreshDatabase::class);

const DEMO_ML_TOKEN = 'internal-feature-store-secret-token';

const DEMO_ML_NOW = '2026-11-26 15:00:00';

const DEMO_ML_FEATURE_DATE = '2026-11-25';

const DEMO_ML_DOMAIN = '@demo.ml-sintetico.test';

const DEMO_ML_PATIENTS = 600;

const DEMO_ML_PROFESSIONALS = 3;

const DEMO_ML_PROCEDURES = 8;

const DEMO_ML_ML_MIN_BAND_PATIENTS = 30;

const DEMO_ML_ML_MIN_HISTORY_DAYS = 90;

const DEMO_ML_ML_MIN_SEQUENCE_SUPPORT = 20;

const DEMO_ML_UNKNOWN_CNPJ = '11222333000181';

function demoMlClinic(PlanCode $plan = PlanCode::Premium, array $attributes = []): Clinic
{
    return Clinic::factory()->subscribed($plan)->create($attributes);
}

function demoMlMasked(string $document): string
{
    return vsprintf('%s.%s.%s/%s-%s', [
        substr($document, 0, 2),
        substr($document, 2, 3),
        substr($document, 5, 3),
        substr($document, 8, 4),
        substr($document, 12, 2),
    ]);
}

function demoMlRowCounts(): array
{
    $tables = [
        'clinics',
        'users',
        'appointments',
        'procedures',
        'professional_profiles',
        'clinic_subscriptions',
        'commissions',
        config('permission.table_names.model_has_roles'),
    ];

    return collect($tables)->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->count()])->all();
}

function demoMlRowsOutside(string $clinicId): array
{
    $tables = [
        'users' => 'clinic_id',
        'appointments' => 'clinic_id',
        'procedures' => 'clinic_id',
        'professional_profiles' => 'clinic_id',
        'clinic_subscriptions' => 'clinic_id',
        config('permission.table_names.model_has_roles') => config('permission.column_names.team_foreign_key'),
    ];

    return collect($tables)->mapWithKeys(fn (string $column, string $table): array => [
        $table => DB::table($table)
            ->where(fn ($query) => $query->whereNull($column)->orWhere($column, '!=', $clinicId))
            ->count(),
    ])->all();
}

function demoMlUsersOf(string $clinicId)
{
    return DB::table('users')->where('clinic_id', $clinicId)->orderBy('email')->get(['id', 'name', 'email', 'password']);
}

function demoMlSeed(Clinic $clinic): void
{
    test()->artisan('demo:seed-ml-history', ['document' => $clinic->document, '--force' => true])->assertSuccessful();
}

function demoMlInternal(string $path, string $clinicId, array $query)
{
    return test()->getJson(
        "/api/internal/feature-store/{$path}?".http_build_query($query),
        ['Authorization' => 'Bearer '.DEMO_ML_TOKEN, 'X-Tenant-Id' => $clinicId],
    );
}

/**
 * Responde a toda pergunta do comando com a mesma resposta e guarda o texto de cada uma.
 * Não reproduz o terminal: não distingue o default da pergunta nem o modo não interativo.
 */
function demoMlAnsweringQuestions(bool $answer): ArrayObject
{
    $asked = new ArrayObject;

    app()->bind(OutputStyle::class, function ($app, array $arguments) use ($answer, $asked): OutputStyle {
        $style = Mockery::mock(OutputStyle::class.'[askQuestion]', [$arguments['input'], $arguments['output']]);
        $style->shouldReceive('askQuestion')->andReturnUsing(function (Question $question) use ($answer, $asked): bool {
            $asked[] = $question->getQuestion();

            return $answer;
        });

        return $style;
    });

    return $asked;
}

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse(DEMO_ML_NOW));
    config([
        'billing.enforce_modules' => true,
        'ml.internal_token' => DEMO_ML_TOKEN,
    ]);
});

it('cria 3 profissionais, 8 procedimentos e 600 pacientes sintéticas com e-mail .test e nome marcado, e imprime o próximo passo com o clinic_id', function (): void {
    $clinic = demoMlClinic();

    $this->artisan('demo:seed-ml-history', ['document' => $clinic->document, '--force' => true])
        ->expectsOutputToContain("ml:build-features --clinic={$clinic->id}")
        ->assertSuccessful();

    $users = demoMlUsersOf($clinic->id);
    $professionalEmails = array_map(fn (int $n): string => "profissional-{$n}".DEMO_ML_DOMAIN, range(1, DEMO_ML_PROFESSIONALS));
    $patientEmails = array_map(fn (int $n): string => sprintf('paciente-%04d', $n).DEMO_ML_DOMAIN, range(1, DEMO_ML_PATIENTS));
    $professionals = $users->whereIn('email', $professionalEmails);

    expect($users->pluck('email')->sort()->values()->all())->toBe(collect([...$professionalEmails, ...$patientEmails])->sort()->values()->all())
        ->and($users->whereIn('email', $patientEmails)->pluck('name')->sort()->values()->all())
        ->toBe(array_map(fn (int $n): string => sprintf('Paciente sintética Demo %04d', $n), range(1, DEMO_ML_PATIENTS)))
        ->and($professionals->every(fn (object $user): bool => str_contains($user->name, '(sintética)')))->toBeTrue()
        ->and(ProfessionalProfile::query()->where('clinic_id', $clinic->id)->pluck('user_id')->sort()->values()->all())
        ->toBe($professionals->pluck('id')->sort()->values()->all())
        ->and(Procedure::query()->where('clinic_id', $clinic->id)->count())->toBe(DEMO_ML_PROCEDURES);
});

it('grava só atendimentos passados e nenhum pendente, sem comissão e sem mexer na clínica nem na assinatura dela', function (): void {
    $clinic = demoMlClinic(attributes: ['uses_commission' => true]);
    $clinicBefore = DB::table('clinics')->where('id', $clinic->id)->first();
    $subscriptionsBefore = DB::table('clinic_subscriptions')->where('clinic_id', $clinic->id)->get();

    demoMlSeed($clinic);

    $appointments = Appointment::query()->where('clinic_id', $clinic->id);

    expect((clone $appointments)->count())->toBeGreaterThan(DEMO_ML_PATIENTS)
        ->and((clone $appointments)->where('starts_at', '>=', CarbonImmutable::today())->count())->toBe(0)
        ->and((clone $appointments)->where('status', AppointmentStatus::Pending->value)->count())->toBe(0)
        ->and(DB::table('commissions')->count())->toBe(0)
        ->and(DB::table('clinics')->where('id', $clinic->id)->first())->toEqual($clinicBefore)
        ->and(DB::table('clinic_subscriptions')->where('clinic_id', $clinic->id)->get())->toEqual($subscriptionsBefore);
});

it('entrega, depois do ml:build-features de ontem, histórico de 90 dias, as faixas 25-34 e 35-44 com amostra mínima e sequências com suporte mínimo', function (): void {
    $clinic = demoMlClinic();
    demoMlSeed($clinic);

    $this->artisan('ml:build-features', ['--clinic' => $clinic->id])->assertSuccessful();

    $snapshots = FeatureSnapshot::query()
        ->where('clinic_id', $clinic->id)
        ->whereDate('feature_date', DEMO_ML_FEATURE_DATE)
        ->pluck('history_days');

    expect($snapshots)->toHaveCount(DEMO_ML_PATIENTS)
        ->and($snapshots->every(fn (int $days): bool => $days >= DEMO_ML_ML_MIN_HISTORY_DAYS))->toBeTrue();

    $procedureIds = Procedure::query()->where('clinic_id', $clinic->id)->pluck('id');

    foreach ([AgeBand::From25To34, AgeBand::From35To44] as $band) {
        $propensity = demoMlInternal('procedure-propensity', $clinic->id, [
            'age_band' => $band->label(),
            'feature_date' => DEMO_ML_FEATURE_DATE,
        ])->assertOk();

        $bestSupport = $procedureIds->map(function (string $procedureId) use ($clinic, $band): int {
            $response = demoMlInternal('procedure-sequences', $clinic->id, [
                'procedure_id' => $procedureId,
                'age_band' => $band->label(),
                'feature_date' => DEMO_ML_FEATURE_DATE,
            ]);

            return $response->isOk() ? (int) collect($response->json('next_procedures'))->max('patients_count') : 0;
        })->max();

        expect($propensity->json('sample_size'))->toBeGreaterThanOrEqual(DEMO_ML_ML_MIN_BAND_PATIENTS)
            ->and($bestSupport)->toBeGreaterThanOrEqual(DEMO_ML_ML_MIN_SEQUENCE_SUPPORT);
    }
});

it('grava só na clínica do CNPJ informado e deixa intacta outra clínica com dados próprios', function (): void {
    $other = demoMlClinic();
    $otherProcedure = Procedure::factory()->create(['clinic_id' => $other->id]);
    $otherProfessional = User::factory()->create(['clinic_id' => $other->id]);
    ProfessionalProfile::factory()->create(['clinic_id' => $other->id, 'user_id' => $otherProfessional->id]);
    Appointment::factory()->create([
        'clinic_id' => $other->id,
        'client_id' => User::factory()->create(['clinic_id' => $other->id])->id,
        'professional_id' => $otherProfessional->id,
        'procedure_id' => $otherProcedure->id,
    ]);
    $target = demoMlClinic();
    $outsideBefore = demoMlRowsOutside($target->id);

    $this->artisan('demo:seed-ml-history', ['document' => demoMlMasked($target->document), '--force' => true])->assertSuccessful();

    expect(demoMlRowsOutside($target->id))->toBe($outsideBefore)
        ->and(demoMlUsersOf($target->id))->toHaveCount(DEMO_ML_PROFESSIONALS + DEMO_ML_PATIENTS);
});

it('cria as profissionais sintéticas sem senha, e nenhuma delas autentica', function (): void {
    PassportProxyClient::configure();
    $clinic = demoMlClinic();
    demoMlSeed($clinic);

    $professionals = demoMlUsersOf($clinic->id)->filter(fn (object $user): bool => str_starts_with($user->email, 'profissional-'));

    expect($professionals)->toHaveCount(DEMO_ML_PROFESSIONALS)
        ->and($professionals->pluck('password')->unique()->all())->toBe([null]);

    $this->postJson('/api/v1/auth/login', ['email' => 'profissional-1'.DEMO_ML_DOMAIN, 'password' => 'password'])
        ->assertUnauthorized()
        ->assertJsonPath('code', 'INVALID_CREDENTIALS');
});

it('recusa sem gravar nada', function (Closure $document): void {
    $target = $document();
    $before = demoMlRowCounts();

    $this->artisan('demo:seed-ml-history', ['document' => $target, '--force' => true])->assertFailed();

    expect(demoMlRowCounts())->toBe($before);
})->with([
    'CNPJ que não é de clínica nenhuma' => [function (): string {
        demoMlClinic();

        return DEMO_ML_UNKNOWN_CNPJ;
    }],
    'clínica sem a análise preditiva no plano' => [fn (): string => demoMlClinic(PlanCode::Profissional)->document],
    'clínica Premium com a leitura bloqueada' => [function (): string {
        $clinic = Clinic::factory()->create();
        ClinicSubscription::factory()->plan(PlanCode::Premium)->until(now()->subYear())->create(['clinic_id' => $clinic->id]);

        return $clinic->document;
    }],
    'clínica que já recebeu o histórico sintético' => [function (): string {
        $clinic = demoMlClinic();
        demoMlSeed($clinic);

        return $clinic->document;
    }],
]);

it('não grava nada quando a confirmação é negada', function (): void {
    $clinic = demoMlClinic();
    $asked = demoMlAnsweringQuestions(false);
    $before = demoMlRowCounts();

    Artisan::call('demo:seed-ml-history', ['document' => $clinic->document]);

    expect($asked)->toHaveCount(1)
        ->and(demoMlRowCounts())->toBe($before);
});

it('em produção pede confirmação sem --force e grava sem perguntar com --force', function (array $options, int $questions): void {
    app()->detectEnvironment(fn (): string => 'production');
    $clinic = demoMlClinic();
    $asked = demoMlAnsweringQuestions(true);

    $exitCode = Artisan::call('demo:seed-ml-history', ['document' => $clinic->document, ...$options]);

    expect($exitCode)->toBe(0)
        ->and($asked)->toHaveCount($questions)
        ->and(demoMlUsersOf($clinic->id))->toHaveCount(DEMO_ML_PROFESSIONALS + DEMO_ML_PATIENTS);
})->with([
    'sem --force, aceita a confirmação' => [[], 1],
    'com --force' => [['--force' => true], 0],
]);
