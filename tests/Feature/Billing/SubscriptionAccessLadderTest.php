<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Enums\ClinicAccessStatus;
use App\Enums\CommissionType;
use App\Enums\PlanCode;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\ClinicSubscription;
use App\Models\Commission;
use App\Models\DataSubjectRequest;
use App\Models\Procedure;
use App\Models\User;
use App\Repositories\Contracts\BillingAuditRepositoryInterface;
use App\Repositories\Eloquent\BillingAuditRepository;
use App\Services\Pdf\Contracts\PdfRendererInterface;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\FakePdfRenderer;

uses(RefreshDatabase::class);

const LADDER_NOW = '2026-03-10 12:00:00';
const LADDER_CANCELED_AT = '2026-03-05 09:00:00';
const LADDER_PERIOD_END = '2026-03-31 12:00:00';
const LADDER_GRACE_ENDS_AT = '2026-04-07 12:00:00';
const LADDER_BLOCKED_AT = '2026-05-07 12:00:00';
const LADDER_CANCELED_BLOCKED_AT = '2026-04-30 12:00:00';
const LADDER_DOCUMENT = '11222333000181';

beforeEach(function (): void {
    $this->travelTo(Carbon::parse(LADDER_NOW, 'UTC'));
});

function ladderClinic(array $attributes = [], array $subscription = []): Clinic
{
    $clinic = Clinic::factory()->create($attributes);

    ClinicSubscription::factory()
        ->until(Carbon::parse(LADDER_PERIOD_END, 'UTC'))
        ->create(['clinic_id' => $clinic->id, ...$subscription]);

    return $clinic;
}

function ladderCanceledClinic(array $attributes = []): Clinic
{
    return ladderClinic($attributes, ['canceled_at' => Carbon::parse(LADDER_CANCELED_AT, 'UTC')]);
}

function ladderMember(Clinic $clinic, string $role): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $user = User::factory()->create(['clinic_id' => $clinic->id, 'is_active' => true]);
    $user->assignRole($role);

    return $user;
}

function ladderTravel(string $instant): void
{
    test()->travelTo(Carbon::parse($instant, 'UTC'));
}

function ladderRoutineAt(string $instant): void
{
    ladderTravel($instant);

    test()->artisan('billing:process')->assertSuccessful();
}

function ladderExpected(string $status, ?string $periodEnd = null, ?string $graceEndsAt = null, ?string $blockedAt = null): array
{
    return Arr::sortRecursive([
        'status' => $status,
        'trial_ends_at' => null,
        'deletion_at' => null,
        'current_period_end' => $periodEnd,
        'grace_ends_at' => $graceEndsAt,
        'blocked_at' => $blockedAt,
    ]);
}

function ladderInstant(?string $iso): ?string
{
    if ($iso === null) {
        return null;
    }

    expect($iso)->toEndWith('Z');

    return Carbon::parse($iso)->utc()->format('Y-m-d H:i:s');
}

function ladderMeAccess(): array
{
    $access = test()->getJson('/api/v1/me')->assertOk()->json('data.clinic.access');

    return Arr::sortRecursive([
        'status' => $access['status'],
        ...array_map(ladderInstant(...), Arr::except($access, 'status')),
    ]);
}

function ladderCommissionedSale(Clinic $clinic, User $patient, User $professional): void
{
    $startsAt = Carbon::parse('2026-03-05 15:00:00', 'UTC');
    $procedure = Procedure::factory()->create(['clinic_id' => $clinic->id]);

    $appointment = Appointment::factory()->create([
        'clinic_id' => $clinic->id,
        'client_id' => $patient->id,
        'professional_id' => $professional->id,
        'procedure_id' => $procedure->id,
        'starts_at' => $startsAt,
        'ends_at' => $startsAt->copy()->addHour(),
        'status' => AppointmentStatus::Completed,
        'price' => 150,
    ]);

    Commission::factory()->create([
        'clinic_id' => $clinic->id,
        'appointment_id' => $appointment->id,
        'professional_id' => $professional->id,
        'procedure_id' => $procedure->id,
        'commission_type' => CommissionType::Percentage,
        'commission_value' => 10,
        'price' => 150,
        'amount' => 15,
        'period' => '2026-03',
    ]);
}

function ladderCreateRoom(): TestResponse
{
    return test()->postJson('/api/v1/rooms', ['name' => 'Sala Nova', 'capacity' => 2]);
}

function ladderStatusChanges(Clinic $clinic): array
{
    return Activity::query()
        ->where('log_name', 'billing')
        ->where('subject_id', $clinic->id)
        ->where('description', 'access_changed')
        ->orderBy('id')
        ->get()
        ->map(fn (Activity $entry): array => [$entry->properties['old'], $entry->properties['new']])
        ->all();
}

function ladderFounderRemovals(Clinic $clinic): int
{
    return Activity::query()
        ->where('log_name', 'billing')
        ->where('subject_id', $clinic->id)
        ->where('description', 'founder_pricing_removed')
        ->count();
}

describe('escada pelas datas', function (): void {
    it('mostra no /me o acesso calculado pelas datas da assinatura, sem a rotina gravar estado nenhum', function (Closure $makeClinic, string $at, array $expected): void {
        $clinic = $makeClinic();
        Passport::actingAs(ladderMember($clinic, 'owner'));

        ladderTravel($at);

        expect(ladderMeAccess())->toBe($expected)
            ->and($clinic->fresh()->access_status)->toBe(ClinicAccessStatus::Active);
    })->with([
        'em dia, um segundo antes do fim do período' => [
            fn () => ladderClinic(), '2026-03-31 11:59:59',
            ladderExpected('active', LADDER_PERIOD_END, LADDER_GRACE_ENDS_AT, LADDER_BLOCKED_AT),
        ],
        'no instante do fim do período' => [
            fn () => ladderClinic(), LADDER_PERIOD_END,
            ladderExpected('past_due', LADDER_PERIOD_END, LADDER_GRACE_ENDS_AT, LADDER_BLOCKED_AT),
        ],
        'um segundo antes do fim da tolerância' => [
            fn () => ladderClinic(), '2026-04-07 11:59:59',
            ladderExpected('past_due', LADDER_PERIOD_END, LADDER_GRACE_ENDS_AT, LADDER_BLOCKED_AT),
        ],
        'no fim da tolerância' => [
            fn () => ladderClinic(), LADDER_GRACE_ENDS_AT,
            ladderExpected('suspended', LADDER_PERIOD_END, LADDER_GRACE_ENDS_AT, LADDER_BLOCKED_AT),
        ],
        'um segundo antes do bloqueio' => [
            fn () => ladderClinic(), '2026-05-07 11:59:59',
            ladderExpected('suspended', LADDER_PERIOD_END, LADDER_GRACE_ENDS_AT, LADDER_BLOCKED_AT),
        ],
        'no bloqueio' => [
            fn () => ladderClinic(), LADDER_BLOCKED_AT,
            ladderExpected('blocked', LADDER_PERIOD_END, LADDER_GRACE_ENDS_AT, LADDER_BLOCKED_AT),
        ],
        'cancelada, um segundo antes do fim do período' => [
            fn () => ladderCanceledClinic(), '2026-03-31 11:59:59',
            ladderExpected('active', LADDER_PERIOD_END, null, LADDER_CANCELED_BLOCKED_AT),
        ],
        'cancelada, no instante do fim do período' => [
            fn () => ladderCanceledClinic(), LADDER_PERIOD_END,
            ladderExpected('canceled', LADDER_PERIOD_END, null, LADDER_CANCELED_BLOCKED_AT),
        ],
        'cancelada, um segundo antes do bloqueio' => [
            fn () => ladderCanceledClinic(), '2026-04-30 11:59:59',
            ladderExpected('canceled', LADDER_PERIOD_END, null, LADDER_CANCELED_BLOCKED_AT),
        ],
        'cancelada, no bloqueio' => [
            fn () => ladderCanceledClinic(), LADDER_CANCELED_BLOCKED_AT,
            ladderExpected('blocked', LADDER_PERIOD_END, null, LADDER_CANCELED_BLOCKED_AT),
        ],
        'concessão manual sem data de fim, dez anos depois' => [
            fn () => ladderClinic(subscription: ['current_period_end' => null]), '2036-03-10 12:00:00',
            ladderExpected('active'),
        ],
        'legado sem data de fim, dez anos depois' => [
            fn () => tap(Clinic::factory()->create(), fn (Clinic $clinic) => ClinicSubscription::factory()->legacy()->create(['clinic_id' => $clinic->id])),
            '2036-03-10 12:00:00',
            ladderExpected('active'),
        ],
    ]);
});

describe('portões de escrita e de leitura', function (): void {
    it('recusa a escrita da clínica suspensa ou cancelada com SUBSCRIPTION_INACTIVE e a data do bloqueio, e segue deixando consultar', function (Closure $makeClinic, string $at, string $status, string $blockedAt): void {
        Passport::actingAs(ladderMember($makeClinic(), 'owner'));
        ladderTravel($at);

        $body = ladderCreateRoom()->assertForbidden()->json();

        expect(array_keys($body))->toEqualCanonicalizing(['error', 'code', 'message', 'status', 'blocked_at'])
            ->and($body['error'])->toBeTrue()
            ->and($body['code'])->toBe('SUBSCRIPTION_INACTIVE')
            ->and($body['message'])->toBeString()->not->toBeEmpty()
            ->and($body['status'])->toBe($status)
            ->and(ladderInstant($body['blocked_at']))->toBe($blockedAt);
        $this->assertDatabaseMissing('rooms', ['name' => 'Sala Nova']);
        $this->getJson('/api/v1/rooms')->assertOk();
    })->with([
        'suspensa' => [fn () => ladderClinic(), LADDER_GRACE_ENDS_AT, 'suspended', LADDER_BLOCKED_AT],
        'cancelada' => [fn () => ladderCanceledClinic(), LADDER_PERIOD_END, 'canceled', LADDER_CANCELED_BLOCKED_AT],
    ]);

    it('deixa escrever até o último segundo da tolerância depois do fim do período', function (): void {
        Passport::actingAs(ladderMember(ladderClinic(), 'owner'));
        ladderTravel('2026-04-07 11:59:59');

        ladderCreateRoom()->assertCreated();
    });

    it('recusa a leitura da clínica bloqueada com CLINIC_ACCESS_BLOCKED nas rotas internas e no portal do cliente', function (string $role, string $uri): void {
        Passport::actingAs(ladderMember(ladderClinic(), $role));
        ladderTravel(LADDER_BLOCKED_AT);

        $body = $this->getJson($uri)->assertForbidden()->json();

        expect(array_keys($body))->toEqualCanonicalizing(['error', 'code', 'message', 'status'])
            ->and($body['error'])->toBeTrue()
            ->and($body['code'])->toBe('CLINIC_ACCESS_BLOCKED')
            ->and($body['message'])->toBeString()->not->toBeEmpty()
            ->and($body['status'])->toBe('blocked');
    })->with([
        'rotas internas' => ['owner', '/api/v1/rooms'],
        'portal do cliente' => ['client', '/api/v1/portal/profile'],
    ]);

    it('responde ao paciente do portal com texto neutro e só o status, sem as datas da régua, com o acesso da clínica decidido antes do plano', function (Closure $makeClinic, string $at, string $method, array $expected): void {
        config(['billing.enforce_modules' => true]);
        Passport::actingAs(ladderMember($makeClinic(), 'client'));
        ladderTravel($at);

        $body = $this->json($method, '/api/v1/portal/profile', [])->assertForbidden()->json();

        expect(Arr::except($body, 'message'))->toEqual(['error' => true, ...$expected])
            ->and($body['message'])->toBe('Portal indisponível no momento. Fale com a clínica.');
    })->with([
        'suspensa no Essencial' => [
            fn () => ladderClinic(subscription: ['plan' => PlanCode::Essencial]),
            LADDER_GRACE_ENDS_AT, 'PATCH', ['code' => 'SUBSCRIPTION_INACTIVE', 'status' => 'suspended'],
        ],
        'bloqueada no Essencial' => [
            fn () => ladderClinic(subscription: ['plan' => PlanCode::Essencial]),
            LADDER_BLOCKED_AT, 'GET', ['code' => 'CLINIC_ACCESS_BLOCKED', 'status' => 'blocked'],
        ],
        'com o teste vencido' => [
            fn () => Clinic::factory()->trialExpired()->create(),
            LADDER_NOW, 'PATCH', ['code' => 'TRIAL_EXPIRED'],
        ],
    ]);

    it('deixa a clínica bloqueada levar os dados e manter os direitos do titular', function (string $role, string $method, string $uri, array $payload, int $status): void {
        $this->app->instance(PdfRendererInterface::class, new FakePdfRenderer);
        $clinic = ladderClinic();
        $patient = ladderMember($clinic, 'client');
        $otherPatient = ladderMember($clinic, 'client');
        $professional = ladderMember($clinic, 'professional');
        ladderCommissionedSale($clinic, $patient, $professional);
        $placeholders = [
            '{client}' => $patient->id,
            '{professional}' => $professional->id,
            '{export}' => DataSubjectRequest::factory()->create(['clinic_id' => $clinic->id, 'client_id' => $otherPatient->id])->id,
            '{deletion}' => DataSubjectRequest::factory()->deletion()->create(['clinic_id' => $clinic->id, 'client_id' => $otherPatient->id])->id,
        ];
        Passport::actingAs($role === 'client' ? $patient : ladderMember($clinic, $role));
        ladderTravel(LADDER_BLOCKED_AT);

        $this->json($method, strtr($uri, $placeholders), $payload)->assertStatus($status);
    })->with([
        'lista de clientes' => ['owner', 'GET', '/api/v1/clients', [], 200],
        'prontuário em PDF' => ['owner', 'GET', '/api/v1/clients/{client}/medical-record.pdf', [], 200],
        'extrato de comissões' => ['owner', 'GET', '/api/v1/commissions/export?period=2026-03&professional_id={professional}', [], 200],
        'exportação financeira' => ['owner', 'GET', '/api/v1/financial/export?period=2026-03', [], 200],
        'solicitações do próprio titular' => ['client', 'GET', '/api/v1/privacy/requests', [], 200],
        'nova solicitação do titular' => ['client', 'POST', '/api/v1/privacy/requests', ['type' => 'export'], 201],
        'solicitações de um titular vistas pela clínica' => ['owner', 'GET', '/api/v1/privacy/requests/clients/{client}', [], 200],
        'execução da exportação do titular' => ['owner', 'POST', '/api/v1/privacy/requests/{export}/export', [], 200],
        'execução da anonimização do titular' => ['owner', 'POST', '/api/v1/privacy/requests/{deletion}/anonymize', [], 200],
    ]);
});

describe('rotina diária', function (): void {
    it('grava cada degrau uma vez, registra a mudança na trilha billing e tira o preço de fundadora só ao fim da tolerância, sem tocar na clínica sem assinatura nem na em teste', function (): void {
        $overdue = ladderClinic(['founder_pricing' => true]);
        $canceled = ladderCanceledClinic(['founder_pricing' => true]);
        $withoutSubscription = Clinic::factory()->founder()->create();
        $trial = Clinic::factory()->create([
            'access_status' => ClinicAccessStatus::Trial,
            'trial_ends_at' => Carbon::parse('2026-03-20 12:00:00', 'UTC'),
        ]);

        ladderRoutineAt(LADDER_PERIOD_END);
        expect($overdue->fresh()->access_status)->toBe(ClinicAccessStatus::PastDue)
            ->and($overdue->fresh()->founder_pricing)->toBeTrue()
            ->and($canceled->fresh()->access_status)->toBe(ClinicAccessStatus::Canceled)
            ->and($canceled->fresh()->founder_pricing)->toBeFalse();

        ladderRoutineAt(LADDER_GRACE_ENDS_AT);
        expect($overdue->fresh()->access_status)->toBe(ClinicAccessStatus::Suspended)
            ->and($overdue->fresh()->founder_pricing)->toBeFalse();

        ladderRoutineAt(LADDER_CANCELED_BLOCKED_AT);
        expect($canceled->fresh()->access_status)->toBe(ClinicAccessStatus::Blocked);

        ladderRoutineAt(LADDER_BLOCKED_AT);
        ladderRoutineAt(LADDER_BLOCKED_AT);

        expect($overdue->fresh()->access_status)->toBe(ClinicAccessStatus::Blocked)
            ->and(ladderStatusChanges($overdue))->toBe([['active', 'past_due'], ['past_due', 'suspended'], ['suspended', 'blocked']])
            ->and(ladderFounderRemovals($overdue))->toBe(1)
            ->and(ladderStatusChanges($canceled))->toBe([['active', 'canceled'], ['canceled', 'blocked']])
            ->and(ladderFounderRemovals($canceled))->toBe(1)
            ->and($withoutSubscription->fresh()->access_status)->toBe(ClinicAccessStatus::Active)
            ->and($withoutSubscription->fresh()->founder_pricing)->toBeTrue()
            ->and($trial->fresh()->access_status)->toBe(ClinicAccessStatus::Trial)
            ->and(Activity::query()->where('log_name', 'billing')->whereIn('subject_id', [$withoutSubscription->id, $trial->id])->exists())->toBeFalse();
    });

    it('segue gravando as outras clínicas quando uma falha, desfaz a que falhou e termina com falha registrada no log', function (): void {
        [$before, $failing, $after] = collect([ladderClinic(), ladderClinic(), ladderClinic()])->sortBy('id')->values()->all();
        app()->bind(BillingAuditRepositoryInterface::class, fn () => new class($failing->id) extends BillingAuditRepository
        {
            // Falha depois de a clínica ter o novo status gravado, como um erro no meio da transação; não reproduz queda de conexão.
            public function __construct(private readonly string $failingClinicId) {}

            public function recordAccessChange(Clinic $clinic, ClinicAccessStatus $from, ?ClinicSubscription $subscription): void
            {
                if ($clinic->id === $this->failingClinicId) {
                    throw new RuntimeException('falha ao registrar');
                }

                parent::recordAccessChange($clinic, $from, $subscription);
            }
        });
        Log::spy();
        ladderTravel(LADDER_PERIOD_END);

        $this->artisan('billing:process')->assertFailed();

        expect($before->fresh()->access_status)->toBe(ClinicAccessStatus::PastDue)
            ->and($after->fresh()->access_status)->toBe(ClinicAccessStatus::PastDue)
            ->and($failing->fresh()->access_status)->toBe(ClinicAccessStatus::Active);
        Log::shouldHaveReceived('error')
            ->withArgs(fn (string $message, array $context = []): bool => ($context['clinic_id'] ?? null) === $failing->id)
            ->once();
    });

    it('agenda a rotina da régua de acesso para todo dia às 4h15', function (): void {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn (Event $event): bool => str_contains((string) $event->command, 'billing:process'));

        expect($events)->toHaveCount(1)
            ->and($events->first()->expression)->toBe('15 4 * * *');
    });

    it('libera na hora a clínica bloqueada que recebe concessão manual, e a rotina seguinte grava a volta para active', function (): void {
        $clinic = ladderClinic(['document' => LADDER_DOCUMENT, 'access_status' => ClinicAccessStatus::Blocked]);
        Passport::actingAs(ladderMember($clinic, 'owner'));
        ladderTravel(LADDER_BLOCKED_AT);
        $this->getJson('/api/v1/rooms')->assertForbidden();

        $this->artisan('billing:grant', ['document' => LADDER_DOCUMENT, '--plan' => 'profissional', '--until' => '2026-12-31'])
            ->assertSuccessful();

        ladderCreateRoom()->assertCreated();
        expect($clinic->fresh()->access_status)->toBe(ClinicAccessStatus::Blocked);

        $this->artisan('billing:process')->assertSuccessful();

        expect($clinic->fresh()->access_status)->toBe(ClinicAccessStatus::Active)
            ->and(ladderStatusChanges($clinic))->toBe([['blocked', 'active']]);
    });
});

it('recusa o cadastro pelo portal na clínica suspensa e aceita durante a tolerância', function (string $at, int $status, bool $accepted): void {
    $clinic = ladderClinic();
    ladderTravel($at);

    $this->postJson('/api/v1/portal/register', [
        'name' => 'Joana Paciente',
        'email' => 'joana@email.com',
        'cpf' => '987.654.321-00',
        'phone' => '(48) 99999-0009',
        'clinic_id' => $clinic->id,
    ])->assertStatus($status);

    expect(DB::table('portal_registration_intents')->where('clinic_id', $clinic->id)->exists())->toBe($accepted);
})->with([
    'suspensa' => [LADDER_GRACE_ENDS_AT, 422, false],
    'na tolerância' => ['2026-04-07 11:59:59', 202, true],
]);
