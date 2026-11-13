<?php

declare(strict_types=1);

use App\Enums\BillingActivity;
use App\Enums\CheckoutPurpose;
use App\Enums\ClinicAccessStatus;
use App\Enums\OperatorAlertType;
use App\Enums\PlanCode;
use App\Enums\SubscriptionSource;
use App\Exceptions\PaymentGatewayUnavailableException;
use App\Jobs\CancelUnexpectedSubscription;
use App\Jobs\RequestGatewayPlanChange;
use App\Models\Appointment;
use App\Models\BillingCheckout;
use App\Models\BillingPayment;
use App\Models\BillingPrice;
use App\Models\BillingWebhookEvent;
use App\Models\Clinic;
use App\Models\ClinicalRecord;
use App\Models\ClinicSubscription;
use App\Models\Procedure;
use App\Models\User;
use App\Notifications\SubscriptionPaymentConfirmedNotification;
use App\Services\Pdf\Contracts\PdfRendererInterface;
use App\Support\Cnpj;
use Carbon\CarbonImmutable;
use Database\Seeders\BillingPriceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\FakeAbacatePay;
use Tests\Support\FakePdfRenderer;

uses(RefreshDatabase::class);

const WEBHOOK_NOW = '2026-10-13T12:20:00Z';

const WEBHOOK_SECRET = 'segredo-do-webhook-do-teste';

const WEBHOOK_CHECKOUT = 'bill_3nd6qP0D6W1XT4S3pMWC2MeG';

const WEBHOOK_CUSTOMER = 'cust_erkEkjRmQhsrcYsnaGLAN5bT';

const WEBHOOK_PRODUCT = 'prod_4CPqxsdEZQBmEgrdasQze2EW';

const WEBHOOK_SUBSCRIPTION = 'subs_CG3AfeTHwpng5X6mGjhjRM3Q';

const WEBHOOK_SUBSCRIPTION_CREATED = '2026-10-13T12:16:07.165Z';

const WEBHOOK_CAPTURED_PAYMENT = 'card_PbQzQmHpN5Mjr6xMzFT1FwpC';

const WEBHOOK_PROFISSIONAL_MENSAL = 'luxclin-profissional-mensal-v1';

const WEBHOOK_CAPTURED_SIGNATURES = [
    '09-1-subscription.completed.json' => 'CezHCSYAqxMwwHkTB3B2kAV0aXMSgkn+Y4Mmc8EWbN0=',
    '09-2-checkout.completed.json' => 'Ys6MXGn4a+9pnznhhiCNVAzbP68tExzSaBqzYJiPYJ0=',
    '09-3-checkout.completed.json' => 'Yh9aZBm3VYDYKSfec+qmz0dqrzZwopYABEqVuuquYbA=',
];

beforeEach(function (): void {
    $this->travelTo(Carbon::parse(WEBHOOK_NOW));
    Notification::fake();
    $this->gateway = FakeAbacatePay::install();
    config([
        'services.abacatepay.webhook_secret' => WEBHOOK_SECRET,
        'billing.operator_alert_email' => 'operador@luxclin.test',
    ]);
    $this->seed(BillingPriceSeeder::class);
    BillingPrice::factory()->create(['external_id' => WEBHOOK_PROFISSIONAL_MENSAL, 'active' => false]);

    BillingPrice::query()->each(fn (BillingPrice $price) => $price->update([
        'gateway_product_id' => $price->external_id === WEBHOOK_PROFISSIONAL_MENSAL ? WEBHOOK_PRODUCT : 'prod_'.substr(md5($price->external_id), 0, 24),
    ]));

    $this->log = captureLogLines();
});

function webhookFixture(string $name): string
{
    return (string) file_get_contents(__DIR__.'/../../Support/abacatepay/'.$name);
}

function webhookSign(string $body): string
{
    return base64_encode(hash_hmac('sha256', $body, (string) config('services.abacatepay.webhook_public_key'), true));
}

function webhookEvent(string $type, string $checkoutId = WEBHOOK_CHECKOUT, ?string $subscriptionId = WEBHOOK_SUBSCRIPTION, bool $devMode = true, ?string $paymentId = null): string
{
    $event = json_decode(webhookFixture('09-1-subscription.completed.json'), true);
    $event['id'] = 'log_'.fake()->unique()->bothify('????????????????????????');
    $event['event'] = $type;
    $event['devMode'] = $devMode;
    $event['data']['checkout']['id'] = $checkoutId;

    if ($subscriptionId === null) {
        unset($event['data']['subscription']);
    } else {
        $event['data']['subscription']['id'] = $subscriptionId;
    }

    if ($paymentId !== null) {
        $event['data']['payment']['id'] = $paymentId;
    }

    return json_encode($event, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
}

function webhookPost(string $body, ?string $signature = null, ?string $secret = WEBHOOK_SECRET): TestResponse
{
    $uri = '/api/webhooks/abacatepay'.($secret === null ? '' : '?webhookSecret='.urlencode($secret));
    $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];

    if ($signature !== '') {
        $server['HTTP_X_WEBHOOK_SIGNATURE'] = $signature ?? webhookSign($body);
    }

    return test()->call('POST', $uri, [], [], [], $server, $body);
}

function webhookPendingCheckout(Clinic $clinic, string $checkoutId = WEBHOOK_CHECKOUT, array $attributes = []): BillingCheckout
{
    return BillingCheckout::factory()
        ->forPrice(BillingPrice::query()->where('external_id', WEBHOOK_PROFISSIONAL_MENSAL)->firstOrFail())
        ->create([
            'clinic_id' => $clinic->id,
            'gateway_checkout_id' => $checkoutId,
            'gateway_customer_id' => WEBHOOK_CUSTOMER,
            ...$attributes,
        ]);
}

function webhookTrialClinic(): Clinic
{
    return Clinic::factory()->trial()->create(['trial_ends_at' => now()->addDays(10)]);
}

function webhookPaidInGateway(FakeAbacatePay $gateway, string $checkoutId = WEBHOOK_CHECKOUT): void
{
    $gateway->withSubscriptionCheckout($checkoutId);
    $gateway->withSubscription($checkoutId, WEBHOOK_SUBSCRIPTION);
}

function webhookCanceledInGateway(): array
{
    return array_values(array_map(
        fn (array $call): string => $call[2]['id'],
        array_filter(FakeAbacatePay::calls(), fn (array $call): bool => $call[1] === '/subscriptions/cancel'),
    ));
}

function webhookAlerts(string $log): array
{
    preg_match_all('/"alert":"([a-z_]+)"/', $log, $matches);

    return $matches[1];
}

function webhookActivations(Clinic $clinic): int
{
    return Activity::query()
        ->where('log_name', 'billing')
        ->where('subject_id', $clinic->id)
        ->where('description', 'subscription_activated')
        ->count();
}

function webhookGatewaySubscriptionOf(Clinic $clinic): ?ClinicSubscription
{
    return ClinicSubscription::query()
        ->where('clinic_id', $clinic->id)
        ->where('source', SubscriptionSource::Gateway)
        ->where('status', 'active')
        ->first();
}

function webhookOwnerOf(Clinic $clinic): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);
    $owner = User::factory()->create(['clinic_id' => $clinic->id, 'is_active' => true]);
    $owner->assignRole('owner');

    return $owner;
}

function webhookActingAsOwnerOf(Clinic $clinic): void
{
    Passport::actingAs(webhookOwnerOf($clinic));
}

function webhookPaymentIdOf(Clinic $clinic): ?string
{
    return BillingPayment::query()->where('clinic_id', $clinic->id)->sole()->gateway_payment_id;
}

describe('origem e integridade', function (): void {
    it('recusa com 401 INVALID_SIGNATURE sem guardar o evento nem consultar o gateway', function (?string $secret, Closure $delivery): void {
        $clinic = webhookTrialClinic();
        webhookPendingCheckout($clinic);
        webhookPaidInGateway($this->gateway);
        [$body, $signature] = $delivery();

        webhookPost($body, $signature, $secret)
            ->assertUnauthorized()
            ->assertJson(['error' => true, 'code' => 'INVALID_SIGNATURE']);

        expect(BillingWebhookEvent::query()->count())->toBe(0)
            ->and(FakeAbacatePay::calls())->toBe([])
            ->and($clinic->fresh()->access_status)->toBe(ClinicAccessStatus::Trial);
    })->with([
        'segredo errado' => ['outro-segredo', fn (): array => [webhookFixture('09-1-subscription.completed.json'), WEBHOOK_CAPTURED_SIGNATURES['09-1-subscription.completed.json']]],
        'sem segredo na query' => [null, fn (): array => [webhookFixture('09-1-subscription.completed.json'), WEBHOOK_CAPTURED_SIGNATURES['09-1-subscription.completed.json']]],
        'corpo alterado com a assinatura original' => [WEBHOOK_SECRET, fn (): array => [str_replace('"paidAmount":24700', '"paidAmount":24701', webhookFixture('09-1-subscription.completed.json')), WEBHOOK_CAPTURED_SIGNATURES['09-1-subscription.completed.json']]],
        'sem cabeçalho de assinatura' => [WEBHOOK_SECRET, fn (): array => [webhookFixture('09-1-subscription.completed.json'), '']],
    ]);

    it('alerta o operador uma vez só a partir da quinta recusa por segredo ou assinatura inválidos', function (): void {
        $body = webhookFixture('09-1-subscription.completed.json');

        foreach (range(1, 4) as $_) {
            webhookPost($body, 'assinatura-forjada')->assertUnauthorized();
        }

        expect(webhookAlerts(($this->log)()))->toBe([]);

        webhookPost($body, 'assinatura-forjada')->assertUnauthorized();
        webhookPost($body, 'assinatura-forjada')->assertUnauthorized();

        expect(webhookAlerts(($this->log)()))->toBe(['payment_webhook_refused']);
    });

    it('responde 503 para o gateway reentregar e alerta o operador quando o segredo do webhook não está configurado', function (): void {
        config(['services.abacatepay.webhook_secret' => null]);

        webhookPost(webhookFixture('09-1-subscription.completed.json'), WEBHOOK_CAPTURED_SIGNATURES['09-1-subscription.completed.json'], '')
            ->assertStatus(503)
            ->assertJson(['error' => true, 'code' => 'SERVICE_UNAVAILABLE']);

        expect(webhookAlerts(($this->log)()))->toBe(['payment_webhook_not_configured'])
            ->and(BillingWebhookEvent::query()->count())->toBe(0);
    });

    it('não deixa o segredo do webhook no log, na resposta nem na query da requisição que os relatórios de erro leem', function (): void {
        $clinic = webhookTrialClinic();
        webhookPendingCheckout($clinic);
        $this->gateway->failWith(500);

        $response = webhookPost(webhookEvent('subscription.completed'))->assertStatus(503);

        expect(($this->log)())->not->toBe('')
            ->and(($this->log)())->not->toContain(WEBHOOK_SECRET)
            ->and($response->getContent())->not->toContain(WEBHOOK_SECRET)
            ->and(request()->query())->not->toHaveKey('webhookSecret')
            ->and((string) request()->server('QUERY_STRING'))->not->toContain(WEBHOOK_SECRET);
    });
});

describe('ativação pelo pagamento confirmado no gateway', function (): void {
    it('converte a clínica em teste uma vez só com a entrega real do gateway, creditando os dias restantes do teste, mesmo com checkout.completed duplicado e reentrega', function (): void {
        $clinic = webhookTrialClinic();
        $checkout = webhookPendingCheckout($clinic);
        webhookPaidInGateway($this->gateway);

        foreach (['09-1-subscription.completed.json', '09-2-checkout.completed.json', '09-3-checkout.completed.json', '09-1-subscription.completed.json'] as $delivery) {
            webhookPost(webhookFixture($delivery), WEBHOOK_CAPTURED_SIGNATURES[$delivery])
                ->assertOk()
                ->assertExactJson(['received' => true, 'status' => 'processed']);
        }

        $clinic->refresh();
        $subscription = webhookGatewaySubscriptionOf($clinic);
        $payments = BillingPayment::query()->where('clinic_id', $clinic->id)->get();

        expect($clinic->access_status)->toBe(ClinicAccessStatus::Active)
            ->and($clinic->financial_module_since)->toBeNull()
            ->and($subscription->gateway_subscription_id)->toBe(WEBHOOK_SUBSCRIPTION)
            ->and($subscription->plan)->toBe(PlanCode::Profissional)
            ->and(abs($subscription->current_period_end->diffInSeconds(CarbonImmutable::parse('2026-11-23T12:20:00Z'))))->toBeLessThanOrEqual(1)
            ->and($subscription->gateway_anchored_at->utc()->format('Y-m-d H:i:s'))->toBe('2026-10-13 12:16:07')
            ->and($payments)->toHaveCount(1)
            ->and($payments[0]->amount_cents)->toBe(24700)
            ->and($payments[0]->gateway_checkout_id)->toBe(WEBHOOK_CHECKOUT)
            ->and($payments[0]->gateway_payment_id)->toBe(WEBHOOK_CAPTURED_PAYMENT)
            ->and($checkout->fresh()->status->value)->toBe('paid')
            ->and(webhookActivations($clinic))->toBe(1)
            ->and(Activity::query()->where('log_name', 'trial')->where('subject_id', $clinic->id)->where('description', 'converted')->count())->toBe(1)
            ->and(BillingWebhookEvent::query()->pluck('status')->map->value->all())->toBe(['processed', 'processed', 'processed']);
    });

    it('manda a confirmação da assinatura uma vez a cada owner ativo, com o recibo em PDF anexo, mesmo com entregas duplicadas', function (): void {
        $pdf = new FakePdfRenderer;
        app()->instance(PdfRendererInterface::class, $pdf);
        $clinic = webhookTrialClinic();
        $owners = [webhookOwnerOf($clinic), webhookOwnerOf($clinic)];
        $inactiveOwner = tap(webhookOwnerOf($clinic))->update(['is_active' => false]);
        $admin = User::factory()->create(['clinic_id' => $clinic->id, 'is_active' => true]);
        $admin->assignRole('admin');
        $checkout = webhookPendingCheckout($clinic);
        webhookPaidInGateway($this->gateway);

        foreach (['09-1-subscription.completed.json', '09-2-checkout.completed.json', '09-3-checkout.completed.json', '09-1-subscription.completed.json'] as $delivery) {
            webhookPost(webhookFixture($delivery), WEBHOOK_CAPTURED_SIGNATURES[$delivery])->assertOk();
        }

        $payment = BillingPayment::query()->where('clinic_id', $clinic->id)->sole();

        foreach ($owners as $owner) {
            Notification::assertSentToTimes($owner, SubscriptionPaymentConfirmedNotification::class, 1);
        }

        Notification::assertNotSentTo($inactiveOwner, SubscriptionPaymentConfirmedNotification::class);
        Notification::assertNotSentTo($admin, SubscriptionPaymentConfirmedNotification::class);

        $mail = Notification::sent($owners[0], SubscriptionPaymentConfirmedNotification::class)->sole()->toMail();
        $receipt = view('pdf.subscription-receipt', $pdf->lastData())->render();

        expect($payment->billing_price_id)->toBe($checkout->billing_price_id)
            ->and($mail->subject)->toBe('Assinatura confirmada: plano Profissional mensal')
            ->and($mail->rawAttachments)->toHaveCount(1)
            ->and($mail->rawAttachments[0]['name'])->toBe('recibo-luxclin-2026-10-13.pdf')
            ->and($mail->rawAttachments[0]['options'])->toBe(['mime' => 'application/pdf'])
            ->and($mail->rawAttachments[0]['data'])->toBe(FakePdfRenderer::CONTENTS)
            ->and($receipt)->toContain(e($clinic->legal_name ?? $clinic->name))
            ->toContain(Cnpj::format($clinic->document))
            ->toContain('R$ 247,00')
            ->toContain('Profissional')
            ->toContain('Mensal')
            ->toContain('13/10/2026 a 23/11/2026')
            ->toContain('Cartão de crédito')
            ->toContain($payment->id)
            ->toContain(WEBHOOK_CAPTURED_PAYMENT)
            ->toContain('não é nota fiscal');
    });

    it('volta para ativa a clínica fora do teste, com o período a partir do pagamento e os dias pagos restantes', function (Closure $setup, string $expectedEnd, string $since, CheckoutPurpose $purpose = CheckoutPurpose::New): void {
        $clinic = $setup();
        $sinceBefore = $clinic->financial_module_since;
        webhookPendingCheckout($clinic, attributes: ['purpose' => $purpose]);
        webhookPaidInGateway($this->gateway);

        webhookPost(webhookEvent('subscription.completed'))->assertOk()->assertJson(['status' => 'processed']);

        $clinic->refresh();
        $subscription = webhookGatewaySubscriptionOf($clinic);

        expect($clinic->access_status)->toBe(ClinicAccessStatus::Active)
            ->and($clinic->trial_deletion_warned_at)->toBeNull()
            ->and($subscription->gateway_subscription_id)->toBe(WEBHOOK_SUBSCRIPTION)
            ->and(abs($subscription->current_period_end->diffInSeconds(CarbonImmutable::parse($expectedEnd))))->toBeLessThanOrEqual(1)
            ->and(ClinicSubscription::query()->where('clinic_id', $clinic->id)->where('status', 'active')->count())->toBe(1)
            ->and(BillingPayment::query()->where('clinic_id', $clinic->id)->count())->toBe(1)
            ->and(webhookActivations($clinic))->toBe(1);

        match ($since) {
            'sem marco' => expect($clinic->financial_module_since)->toBeNull(),
            'agora' => expect($clinic->financial_module_since?->toISOString())->toBe(now()->toISOString()),
            'mantido' => expect($clinic->financial_module_since?->toISOString())->toBe($sinceBefore?->toISOString()),
        };
    })->with([
        'teste vencido já avisada da eliminação' => [
            fn (): Clinic => Clinic::factory()->trialExpired()->create(['trial_ends_at' => now()->subDays(20), 'trial_deletion_warned_at' => now()->subDays(3)]),
            '2026-11-13T12:16:07Z',
            'sem marco',
        ],
        'suspensa com a cortesia vencida' => [
            function (): Clinic {
                $clinic = Clinic::factory()->create(['access_status' => ClinicAccessStatus::Suspended, 'financial_module_since' => now()->subYear()]);
                ClinicSubscription::factory()->until(now()->subDays(20))->create(['clinic_id' => $clinic->id, 'current_period_start' => now()->subMonths(3)]);

                return $clinic;
            },
            '2026-11-13T12:16:07Z',
            'mantido',
        ],
        'cancelada com o período encerrado' => [
            function (): Clinic {
                $clinic = Clinic::factory()->create(['access_status' => ClinicAccessStatus::Canceled, 'financial_module_since' => now()->subYear()]);
                ClinicSubscription::factory()->gateway()->create(['clinic_id' => $clinic->id, 'current_period_start' => now()->subMonths(2), 'current_period_end' => now()->subDays(3), 'canceled_at' => now()->subDays(40)]);

                return $clinic;
            },
            '2026-11-13T12:16:07Z',
            'mantido',
        ],
        'bloqueada' => [
            function (): Clinic {
                $clinic = Clinic::factory()->create(['access_status' => ClinicAccessStatus::Blocked, 'financial_module_since' => now()->subYear()]);
                ClinicSubscription::factory()->gateway()->create(['clinic_id' => $clinic->id, 'current_period_start' => now()->subMonths(5), 'current_period_end' => now()->subMonths(4), 'canceled_at' => now()->subMonths(4)]);

                return $clinic;
            },
            '2026-11-13T12:16:07Z',
            'mantido',
        ],
        'cancelamento agendado com 12 dias pagos restantes' => [
            function (): Clinic {
                $clinic = Clinic::factory()->create(['financial_module_since' => now()->subYear()]);
                ClinicSubscription::factory()->gateway()->create(['clinic_id' => $clinic->id, 'current_period_start' => now()->subDays(18), 'current_period_end' => now()->addDays(12), 'canceled_at' => now()->subDays(2)]);

                return $clinic;
            },
            '2026-11-25T12:20:00Z',
            'mantido',
        ],
        'cancelamento agendado do Essencial com 20 dias pagos restantes, convertidos pelo preço do Profissional' => [
            function (): Clinic {
                $clinic = Clinic::factory()->create(['financial_module_since' => now()->subYear()]);
                $essencial = BillingPrice::query()->where('external_id', 'luxclin-essencial-mensal-v2')->firstOrFail();
                ClinicSubscription::factory()->gateway()->create([
                    'clinic_id' => $clinic->id,
                    'plan' => PlanCode::Essencial,
                    'billing_price_id' => $essencial->id,
                    'amount_cents' => $essencial->amount_cents,
                    'current_period_start' => now()->subDays(10),
                    'current_period_end' => now()->addDays(20),
                    'canceled_at' => now()->subDays(2),
                ]);

                return $clinic;
            },
            '2026-11-27T20:43:17Z',
            'agora',
            CheckoutPurpose::Reactivation,
        ],
        'Essencial sem o financeiro passando para o Profissional' => [
            function (): Clinic {
                $clinic = Clinic::factory()->subscribed(PlanCode::Essencial)->create(['financial_module_since' => now()->subYear()]);

                return $clinic;
            },
            '2026-11-13T12:16:07Z',
            'agora',
        ],
    ]);

    it('devolve a escrita na hora à clínica regularizada sem perder cadastro, atendimento, prontuário, configuração nem a matriz de permissões', function (ClinicAccessStatus $stored, int $daysSincePeriodEnd, string $denial): void {
        $clinic = Clinic::factory()->create([
            'access_status' => $stored,
            'timezone' => 'America/Manaus',
            'opening_time' => '07:30',
            'closing_time' => '19:45',
            'uses_commission' => true,
            'notify_appointment_reminder' => false,
            'notify_schedule_review' => false,
        ]);
        ClinicSubscription::factory()->until(now()->subDays($daysSincePeriodEnd))->create(['clinic_id' => $clinic->id, 'current_period_start' => now()->subDays($daysSincePeriodEnd + 30)]);
        $owner = webhookOwnerOf($clinic);
        $professional = User::factory()->create(['clinic_id' => $clinic->id]);
        $professional->assignRole('professional');
        $client = User::factory()->create(['clinic_id' => $clinic->id]);
        $client->assignRole('client');
        $appointment = Appointment::factory()->create(['clinic_id' => $clinic->id, 'client_id' => $client->id, 'professional_id' => $professional->id, 'procedure_id' => Procedure::factory()->create(['clinic_id' => $clinic->id])->id]);
        ClinicalRecord::factory()->finalized()->create(['clinic_id' => $clinic->id, 'appointment_id' => $appointment->id, 'client_id' => $client->id, 'professional_id' => $professional->id]);
        $receptionist = Role::query()->where(['clinic_id' => $clinic->id, 'name' => 'receptionist'])->sole();
        $receptionist->givePermissionTo('financial.view-reports');
        $receptionist->revokePermissionTo('patients.edit');
        $before = webhookClinicFootprint($clinic);
        Passport::actingAs($owner);

        $this->postJson('/api/v1/rooms', ['name' => 'Sala Nova', 'capacity' => 2])->assertForbidden()->assertJsonPath('code', $denial);

        webhookPendingCheckout($clinic);
        webhookPaidInGateway($this->gateway);
        webhookPost(webhookEvent('subscription.completed'))->assertOk()->assertJson(['status' => 'processed']);

        $this->postJson('/api/v1/rooms', ['name' => 'Sala Nova', 'capacity' => 2])->assertCreated();

        expect(webhookClinicFootprint($clinic))->toBe($before);
    })->with([
        'suspensa' => [ClinicAccessStatus::Suspended, 20, 'SUBSCRIPTION_INACTIVE'],
        'bloqueada' => [ClinicAccessStatus::Blocked, 120, 'CLINIC_ACCESS_BLOCKED'],
    ]);
});

function webhookClinicFootprint(Clinic $clinic): array
{
    return [
        'configuracao' => Clinic::query()->findOrFail($clinic->id)->only(['name', 'timezone', 'opening_time', 'closing_time', 'uses_commission', 'notify_appointment_reminder', 'notify_appointment_confirmation', 'notify_schedule_review', 'onboarding_completed_at']),
        'usuarios' => User::query()->where('clinic_id', $clinic->id)->orderBy('id')->pluck('id')->all(),
        'atendimentos' => DB::table('appointments')->where('clinic_id', $clinic->id)->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all(),
        'prontuarios' => DB::table('clinical_records')->where('clinic_id', $clinic->id)->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all(),
        'matriz' => DB::table('role_has_permissions')
            ->join('roles', 'roles.id', '=', 'role_has_permissions.role_id')
            ->join('permissions', 'permissions.id', '=', 'role_has_permissions.permission_id')
            ->where('roles.clinic_id', $clinic->id)
            ->orderBy('roles.name')->orderBy('permissions.name')
            ->get(['roles.name as role', 'permissions.name as permission'])
            ->map(fn (object $row): string => $row->role.':'.$row->permission)
            ->all(),
    ];
}

describe('id do pagamento no gateway', function (): void {
    it('preenche o id do pagamento quando quem ativou foi o checkout.completed e não o troca pelo de um evento posterior', function (): void {
        $clinic = webhookTrialClinic();
        webhookPendingCheckout($clinic);
        webhookPaidInGateway($this->gateway);

        webhookPost(webhookEvent('checkout.completed', subscriptionId: null))->assertOk()->assertJson(['status' => 'processed']);

        expect(webhookPaymentIdOf($clinic))->toBeNull();

        webhookPost(webhookEvent('subscription.completed', paymentId: 'card_primeiroPagamentoDoEvento0'))->assertOk();
        webhookPost(webhookEvent('subscription.completed', paymentId: 'card_outroPagamentoQualquer0000'))->assertOk();

        expect(webhookPaymentIdOf($clinic))->toBe('card_primeiroPagamentoDoEvento0');
    });
});

describe('pagamento que o gateway ainda não confirma', function (): void {
    it('responde 503 sem ativar nada, reporta só o que não é a espera da confirmação, e ativa quando o gateway reentrega o mesmo evento depois de confirmar', function (Closure $notYet, bool $reported): void {
        Exceptions::fake();
        $clinic = webhookTrialClinic();
        webhookPendingCheckout($clinic);
        $notYet($this->gateway);
        $event = webhookEvent('subscription.completed');

        webhookPost($event)->assertStatus(503)->assertJson(['code' => 'SERVICE_UNAVAILABLE']);

        expect($clinic->fresh()->access_status)->toBe(ClinicAccessStatus::Trial)
            ->and(BillingPayment::query()->count())->toBe(0);

        $reported
            ? Exceptions::assertReported(PaymentGatewayUnavailableException::class)
            : Exceptions::assertNotReported(PaymentGatewayUnavailableException::class);

        $this->gateway->recover();
        webhookPaidInGateway($this->gateway);

        webhookPost($event)->assertOk()->assertJson(['status' => 'processed']);

        expect($clinic->fresh()->access_status)->toBe(ClinicAccessStatus::Active)
            ->and(BillingPayment::query()->where('clinic_id', $clinic->id)->count())->toBe(1);
    })->with([
        'checkout ainda pendente' => [fn (FakeAbacatePay $gateway) => $gateway->withSubscriptionCheckout(WEBHOOK_CHECKOUT, ['status' => 'PENDING', 'paidAmount' => null]), false],
        'pago sem assinatura na lista' => [fn (FakeAbacatePay $gateway) => $gateway->withSubscriptionCheckout(WEBHOOK_CHECKOUT), true],
        'lista de assinaturas com mais de uma página' => [function (FakeAbacatePay $gateway): void {
            webhookPaidInGateway($gateway);
            $gateway->listSubscriptionsWithMorePages();
        }, true],
        'gateway fora do ar' => [fn (FakeAbacatePay $gateway) => $gateway->failWith(500), true],
    ]);
});

it('recusa com 200 rejected o pago que contradiz o checkout, sem ativar nem cancelar nada, e alerta o operador com o que ainda cobra no gateway', function (array $checkout, array $subscription, string $instruction, ?string $charging): void {
    $clinic = webhookTrialClinic();
    $pending = webhookPendingCheckout($clinic);
    $this->gateway->withSubscriptionCheckout(WEBHOOK_CHECKOUT, $checkout);
    $this->gateway->withSubscription(WEBHOOK_CHECKOUT, WEBHOOK_SUBSCRIPTION, $subscription);

    webhookPost(webhookEvent('subscription.completed'))
        ->assertOk()
        ->assertExactJson(['received' => true, 'status' => 'rejected']);

    expect($clinic->fresh()->access_status)->toBe(ClinicAccessStatus::Trial)
        ->and(BillingPayment::query()->count())->toBe(0)
        ->and(webhookGatewaySubscriptionOf($clinic))->toBeNull()
        ->and($pending->fresh()->status->value)->toBe('rejected')
        ->and(webhookCanceledInGateway())->toBe([])
        ->and(webhookAlerts(($this->log)()))->toBe(['payment_rejected'])
        ->and(($this->log)())->toContain($instruction)
        ->and(($this->log)())->toContain('"gateway_subscription_ids":'.json_encode($charging));
})->with([
    'valor pago menor que o do checkout' => [['paidAmount' => 12350], ['amount' => 12350], 'A assinatura continua ativa e cobrando no gateway: cancelar e reembolsar à mão.', WEBHOOK_SUBSCRIPTION],
    'pago por outro cliente' => [['customerId' => 'cust_outroClienteQualquer000'], ['customerId' => 'cust_outroClienteQualquer000'], 'A assinatura continua ativa e cobrando no gateway: cancelar e reembolsar à mão.', WEBHOOK_SUBSCRIPTION],
    'outro produto' => [['items' => [['id' => 'prod_outroProdutoQualquer000', 'quantity' => 1]]], [], 'A assinatura continua ativa e cobrando no gateway: cancelar e reembolsar à mão.', WEBHOOK_SUBSCRIPTION],
    'assinatura gerada já cancelada no gateway' => [[], ['status' => 'CANCELLED'], 'O checkout foi pago: conferir e reembolsar à mão.', null],
]);

it('recusa com 200 rejected, sem consultar a lista de assinaturas, o checkout que o gateway dá como não pago', function (string $status): void {
    $clinic = webhookTrialClinic();
    $pending = webhookPendingCheckout($clinic);
    $this->gateway->withSubscriptionCheckout(WEBHOOK_CHECKOUT, ['status' => $status]);

    webhookPost(webhookEvent('subscription.completed'))
        ->assertOk()
        ->assertExactJson(['received' => true, 'status' => 'rejected']);

    expect(FakeAbacatePay::callPaths())->toBe(['GET /subscriptions/checkouts/get'])
        ->and($pending->fresh()->status->value)->toBe('rejected')
        ->and($clinic->fresh()->access_status)->toBe(ClinicAccessStatus::Trial);
})->with(['EXPIRED', 'REFUNDED']);

it('tira o checkout recusado do pendente do owner e responde rejected ao checkout.completed repetido sem consultar o gateway', function (): void {
    $clinic = webhookTrialClinic();
    webhookPendingCheckout($clinic);
    $this->gateway->withSubscriptionCheckout(WEBHOOK_CHECKOUT, ['paidAmount' => 12350]);
    $this->gateway->withSubscription(WEBHOOK_CHECKOUT, WEBHOOK_SUBSCRIPTION, ['amount' => 12350]);

    webhookPost(webhookEvent('subscription.completed'))->assertOk()->assertJson(['status' => 'rejected']);
    $gatewayCalls = count(FakeAbacatePay::calls());

    webhookPost(webhookEvent('checkout.completed', subscriptionId: null))
        ->assertOk()
        ->assertExactJson(['received' => true, 'status' => 'rejected']);

    expect(FakeAbacatePay::calls())->toHaveCount($gatewayCalls);

    webhookActingAsOwnerOf($clinic);

    $this->getJson('/api/v1/billing/subscription')->assertOk()->assertJsonPath('data.pending_checkout', null);
});

it('ignora com 200 sem consultar o gateway o evento de outro ambiente e os tipos de assinatura sem efeito no Luxclin', function (Closure $body): void {
    $raw = $body();
    $checkoutId = json_decode($raw, true)['data']['checkout']['id'];
    $clinic = webhookTrialClinic();
    $pending = webhookPendingCheckout($clinic, $checkoutId);
    webhookPaidInGateway($this->gateway, $checkoutId);

    webhookPost($raw)
        ->assertOk()
        ->assertExactJson(['received' => true, 'status' => 'ignored']);

    expect(FakeAbacatePay::calls())->toBe([])
        ->and($pending->fresh()->status->value)->toBe('pending')
        ->and($clinic->fresh()->access_status)->toBe(ClinicAccessStatus::Trial)
        ->and(BillingWebhookEvent::query()->sole()->status->value)->toBe('ignored');
})->with([
    'Dev Mode diferente do ambiente' => [fn (): string => webhookEvent('subscription.completed', devMode: false)],
    'subscription.trial_started' => [fn (): string => webhookFixture('11-11-subscription.trial_started.json')],
    'subscription.plan_changed de outro ambiente' => [fn (): string => str_replace('"devMode":true', '"devMode":false', webhookFixture('14-1-subscription.plan_changed.json'))],
]);

describe('assinatura inesperada', function (): void {
    it('cancela no gateway a assinatura que ninguém esperava e alerta o operador para o reembolso', function (Closure $setup, string $status, array $canceled, bool $alerted, int $payments): void {
        $setup($this->gateway);

        webhookPost(webhookEvent('subscription.completed'))
            ->assertOk()
            ->assertExactJson(['received' => true, 'status' => $status]);

        expect(webhookCanceledInGateway())->toBe($canceled)
            ->and(webhookAlerts(($this->log)()) !== [])->toBe($alerted)
            ->and(BillingPayment::query()->count())->toBe($payments);
    })->with([
        'segunda assinatura gerada pelo mesmo checkout' => [
            function (FakeAbacatePay $gateway): void {
                webhookPendingCheckout(webhookTrialClinic());
                webhookPaidInGateway($gateway);
                $gateway->withSubscription(WEBHOOK_CHECKOUT, 'subs_segundaDoMesmoCheckout00', ['createdAt' => '2026-10-13T12:17:30.000Z']);
            },
            'processed', ['subs_segundaDoMesmoCheckout00'], true, 1,
        ],
        'checkout desconhecido com assinatura ativa' => [
            fn (FakeAbacatePay $gateway) => webhookPaidInGateway($gateway),
            'unmatched', [WEBHOOK_SUBSCRIPTION], true, 0,
        ],
        'checkout desconhecido sem assinatura ativa' => [
            fn (FakeAbacatePay $gateway) => null,
            'unmatched', [], false, 0,
        ],
        'clínica removida' => [
            function (FakeAbacatePay $gateway): void {
                $clinic = webhookTrialClinic();
                webhookPendingCheckout($clinic);
                $clinic->delete();
                webhookPaidInGateway($gateway);
            },
            'unmatched', [WEBHOOK_SUBSCRIPTION], true, 0,
        ],
        'checkout descartado e pago depois' => [
            function (FakeAbacatePay $gateway): void {
                webhookPendingCheckout(webhookTrialClinic(), attributes: ['status' => 'discarded', 'discarded_at' => now()->subDay()]);
                webhookPaidInGateway($gateway);
            },
            'unmatched', [WEBHOOK_SUBSCRIPTION], true, 0,
        ],
        'clínica que já tem assinatura viva no gateway' => [
            function (FakeAbacatePay $gateway): void {
                $clinic = Clinic::factory()->create();
                ClinicSubscription::factory()->gateway()->create(['clinic_id' => $clinic->id, 'gateway_subscription_id' => 'subs_vivaDaClinica0000000000']);
                webhookPendingCheckout($clinic);
                webhookPaidInGateway($gateway);
            },
            'unmatched', [WEBHOOK_SUBSCRIPTION], true, 0,
        ],
    ]);

    it('mantém a assinatura que a ativação gravou e pede o cancelamento da mais antiga que a lista atrasada escondia, sem segundo pagamento', function (): void {
        $clinic = webhookTrialClinic();
        webhookOwnerOf($clinic);
        webhookPendingCheckout($clinic);
        $this->gateway->withSubscriptionCheckout(WEBHOOK_CHECKOUT);
        $this->gateway->withSubscription(WEBHOOK_CHECKOUT, 'subs_maisNovaVistaNaAtivacao00', ['createdAt' => '2026-10-13T12:17:30.000Z']);

        webhookPost(webhookEvent('subscription.completed', subscriptionId: 'subs_maisNovaVistaNaAtivacao00'))->assertOk()->assertJson(['status' => 'processed']);

        $this->gateway->withSubscription(WEBHOOK_CHECKOUT, WEBHOOK_SUBSCRIPTION);

        webhookPost(webhookEvent('subscription.completed'))->assertOk()->assertJson(['status' => 'processed']);

        expect(webhookGatewaySubscriptionOf($clinic)->gateway_subscription_id)->toBe('subs_maisNovaVistaNaAtivacao00')
            ->and(BillingPayment::query()->where('clinic_id', $clinic->id)->count())->toBe(1)
            ->and(webhookCanceledInGateway())->toBe([WEBHOOK_SUBSCRIPTION])
            ->and($this->gateway->subscriptionStatus('subs_maisNovaVistaNaAtivacao00'))->toBe('ACTIVE')
            ->and(webhookAlerts(($this->log)()))->toBe(['unexpected_subscription']);
    });

    it('descarta o checkout pago da clínica que já tem assinatura viva no gateway e mantém a assinatura dela', function (): void {
        $clinic = Clinic::factory()->create();
        $current = ClinicSubscription::factory()->gateway()->create(['clinic_id' => $clinic->id, 'gateway_subscription_id' => 'subs_vivaDaClinica0000000000']);
        $checkout = webhookPendingCheckout($clinic);
        webhookPaidInGateway($this->gateway);

        webhookPost(webhookEvent('subscription.completed'))->assertOk()->assertJson(['status' => 'unmatched']);

        expect($checkout->fresh()->status->value)->toBe('discarded')
            ->and(webhookGatewaySubscriptionOf($clinic)->id)->toBe($current->id);
    });

    it('não cancela no gateway a assinatura que é a assinatura em uso de uma clínica', function (): void {
        $clinic = Clinic::factory()->create();
        ClinicSubscription::factory()->gateway()->create(['clinic_id' => $clinic->id, 'gateway_subscription_id' => WEBHOOK_SUBSCRIPTION]);
        webhookPaidInGateway($this->gateway);

        CancelUnexpectedSubscription::dispatchSync(WEBHOOK_SUBSCRIPTION, WEBHOOK_CHECKOUT);

        expect($this->gateway->subscriptionStatus(WEBHOOK_SUBSCRIPTION))->toBe('ACTIVE')
            ->and(webhookCanceledInGateway())->toBe([]);
    });
});

it('apaga o corpo dos eventos do webhook recebidos há mais de 90 dias e mantém os mais novos', function (): void {
    $old = BillingWebhookEvent::factory()->create(['created_at' => now()->subDays(91)]);
    $recent = BillingWebhookEvent::factory()->create(['created_at' => now()->subDays(89)]);

    $this->artisan('billing:process')->assertSuccessful();

    expect($old->fresh()->payload)->toBeNull()
        ->and($old->fresh()->status->value)->toBe('processed')
        ->and($recent->fresh()->payload)->not->toBeNull();
});

const WEBHOOK_PLAN_CHANGE_TARGET = 'luxclin-profissional-mensal-v2';

function webhookPriceProduct(string $externalId): string
{
    return (string) BillingPrice::query()->where('external_id', $externalId)->sole()->gateway_product_id;
}

function webhookPlanChangeRequested(Clinic $clinic, string $gatewaySubscriptionId): string
{
    $essencial = BillingPrice::query()->where('external_id', 'luxclin-essencial-mensal-v2')->sole();
    $subscription = ClinicSubscription::factory()->gateway()->create([
        'clinic_id' => $clinic->id,
        'plan' => PlanCode::Essencial,
        'billing_price_id' => $essencial->id,
        'amount_cents' => $essencial->amount_cents,
        'gateway_subscription_id' => $gatewaySubscriptionId,
        'gateway_plan_change_price_id' => BillingPrice::query()->where('external_id', WEBHOOK_PLAN_CHANGE_TARGET)->sole()->id,
    ]);

    app()->call([new RequestGatewayPlanChange($subscription->id), 'handle']);

    return (string) $subscription->fresh()->gateway_plan_change_id;
}

function webhookPlanChanged(string $subscriptionId, string $pendingUpdateId, string $productId, array $data = []): string
{
    $event = json_decode(webhookFixture('14-1-subscription.plan_changed.json'), true);
    $event['id'] = 'log_'.fake()->unique()->bothify('????????????????????????');
    $event['data']['subscription']['id'] = $subscriptionId;
    $event['data']['pendingUpdateId'] = $pendingUpdateId;
    $event['data']['productId'] = $productId;
    $event['data']['items'][0]['productId'] = $productId;

    foreach ($data as $key => $value) {
        if ($value === null) {
            unset($event['data'][$key]);
        } else {
            $event['data'][$key] = $value;
        }
    }

    return json_encode($event, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
}

function webhookPlanChangeConfirmations(?Clinic $clinic = null): Collection
{
    return Activity::query()
        ->where('log_name', 'billing')
        ->where('description', BillingActivity::GatewayPlanChangeConfirmed->value)
        ->when($clinic !== null, fn ($query) => $query->where('subject_id', $clinic->id))
        ->get();
}

function webhookPlanChangeFootprint(Clinic $clinic): array
{
    return [
        'clinica' => Clinic::query()->findOrFail($clinic->id)->getAttributes(),
        'assinaturas' => ClinicSubscription::query()->where('clinic_id', $clinic->id)->orderBy('id')->get()->map->getAttributes()->all(),
    ];
}

describe('troca de plano registrada no gateway', function (): void {
    it('registra na trilha da clínica a troca que o Luxclin pediu, com o status recebido, sem consultar o gateway nem mudar a assinatura, uma vez só mesmo com a reentrega', function (Closure $meanwhile, string $status): void {
        $clinic = Clinic::factory()->create();
        $pendingUpdateId = webhookPlanChangeRequested($clinic, WEBHOOK_SUBSCRIPTION);
        $meanwhile($clinic);
        $before = webhookPlanChangeFootprint($clinic);
        $gatewayCalls = count(FakeAbacatePay::calls());
        $body = webhookPlanChanged(WEBHOOK_SUBSCRIPTION, $pendingUpdateId, webhookPriceProduct(WEBHOOK_PLAN_CHANGE_TARGET), ['status' => $status]);

        webhookPost($body)->assertOk()->assertExactJson(['received' => true, 'status' => 'processed']);
        webhookPost($body)->assertOk()->assertExactJson(['received' => true, 'status' => 'processed']);

        $confirmations = webhookPlanChangeConfirmations();

        expect($confirmations)->toHaveCount(1)
            ->and($confirmations[0]->subject_id)->toBe($clinic->id)
            ->and($confirmations[0]->properties->all())->toMatchArray([
                'pending_update_id' => $pendingUpdateId,
                'change_source' => 'API_CHANGE_PLAN',
                'status' => $status,
                'product_id' => webhookPriceProduct(WEBHOOK_PLAN_CHANGE_TARGET),
            ])
            ->and(webhookPlanChangeFootprint($clinic))->toBe($before)
            ->and(FakeAbacatePay::calls())->toHaveCount($gatewayCalls)
            ->and(webhookAlerts(($this->log)()))->toBe([]);
    })->with([
        'troca ainda pendente na assinatura' => [fn (Clinic $clinic) => null, 'PENDING'],
        'depois de a renovação aplicar a troca e limpar o pedido da assinatura' => [function (Clinic $clinic): void {
            $target = BillingPrice::query()->where('external_id', WEBHOOK_PLAN_CHANGE_TARGET)->sole();

            ClinicSubscription::query()->where('clinic_id', $clinic->id)->update([
                'plan' => $target->plan,
                'interval' => $target->interval,
                'billing_price_id' => $target->id,
                'amount_cents' => $target->amount_cents,
                'gateway_plan_change_id' => null,
                'gateway_plan_change_price_id' => null,
            ]);
        }, 'PENDING'],
        'status que o Luxclin ainda não conhece' => [fn (Clinic $clinic) => null, 'APPLIED'],
    ]);

    it('recusa com 200 rejected e alerta o operador a troca que não confere com a pedida, sem mudar a assinatura nem registrar a troca', function (Closure $mutate): void {
        $clinic = Clinic::factory()->create();
        $pendingUpdateId = webhookPlanChangeRequested($clinic, WEBHOOK_SUBSCRIPTION);
        $before = webhookPlanChangeFootprint($clinic);

        webhookPost(webhookPlanChanged(WEBHOOK_SUBSCRIPTION, ...$mutate($pendingUpdateId)))
            ->assertOk()
            ->assertExactJson(['received' => true, 'status' => 'rejected']);

        expect(webhookAlerts(($this->log)()))->toBe([OperatorAlertType::GatewayPlanChangeDiverged->value])
            ->and(webhookPlanChangeConfirmations())->toHaveCount(0)
            ->and(webhookPlanChangeFootprint($clinic))->toBe($before);
    })->with([
        'troca feita por fora da API' => [fn (string $pendingUpdateId): array => [$pendingUpdateId, webhookPriceProduct(WEBHOOK_PLAN_CHANGE_TARGET), ['changeSource' => 'DASHBOARD_CHANGE_PLAN']]],
        'pedido de troca que o Luxclin não fez' => [fn (string $pendingUpdateId): array => ['subu_nuncaPedidoPeloLuxclin00', webhookPriceProduct(WEBHOOK_PLAN_CHANGE_TARGET)]],
        'produto de outro plano' => [fn (string $pendingUpdateId): array => [$pendingUpdateId, webhookPriceProduct('luxclin-premium-mensal-v1')]],
        'produto de outro ciclo' => [fn (string $pendingUpdateId): array => [$pendingUpdateId, webhookPriceProduct('luxclin-profissional-anual-v2')]],
        'produto fora do catálogo' => [fn (string $pendingUpdateId): array => [$pendingUpdateId, 'prod_foraDoCatalogoDoLuxclin0']],
    ]);

    it('recusa e alerta a troca que outra clínica pediu chegando na assinatura desta, sem registrar em nenhuma das duas', function (): void {
        $requester = Clinic::factory()->create();
        $other = Clinic::factory()->create();
        $foreignUpdateId = webhookPlanChangeRequested($requester, WEBHOOK_SUBSCRIPTION);
        webhookPlanChangeRequested($other, 'subs_daOutraClinicaDoWebhook00');
        $before = webhookPlanChangeFootprint($other);

        webhookPost(webhookPlanChanged('subs_daOutraClinicaDoWebhook00', $foreignUpdateId, webhookPriceProduct(WEBHOOK_PLAN_CHANGE_TARGET)))
            ->assertOk()
            ->assertExactJson(['received' => true, 'status' => 'rejected']);

        expect(webhookAlerts(($this->log)()))->toBe([OperatorAlertType::GatewayPlanChangeDiverged->value])
            ->and(webhookPlanChangeConfirmations())->toHaveCount(0)
            ->and(webhookPlanChangeFootprint($other))->toBe($before);
    });

    it('responde 200 unmatched e alerta o operador a troca de uma assinatura que nenhuma clínica tem, sem pedir cancelamento nem consultar o gateway', function (): void {
        $pendingUpdateId = webhookPlanChangeRequested(Clinic::factory()->create(), WEBHOOK_SUBSCRIPTION);
        $gatewayCalls = count(FakeAbacatePay::calls());

        webhookPost(webhookPlanChanged('subs_queNenhumaClinicaTem0000', $pendingUpdateId, webhookPriceProduct(WEBHOOK_PLAN_CHANGE_TARGET)))
            ->assertOk()
            ->assertExactJson(['received' => true, 'status' => 'unmatched']);

        expect(webhookAlerts(($this->log)()))->toBe([OperatorAlertType::UnmatchedPayment->value])
            ->and(FakeAbacatePay::calls())->toHaveCount($gatewayCalls)
            ->and(webhookCanceledInGateway())->toBe([])
            ->and(webhookPlanChangeConfirmations())->toHaveCount(0);
    });

    it('recusa com 200 rejected a troca sem o id da assinatura ou sem o id do pedido, sem registrar nada', function (array $missing): void {
        $clinic = Clinic::factory()->create();
        $pendingUpdateId = webhookPlanChangeRequested($clinic, WEBHOOK_SUBSCRIPTION);
        $before = webhookPlanChangeFootprint($clinic);

        webhookPost(webhookPlanChanged(WEBHOOK_SUBSCRIPTION, $pendingUpdateId, webhookPriceProduct(WEBHOOK_PLAN_CHANGE_TARGET), $missing))
            ->assertOk()
            ->assertExactJson(['received' => true, 'status' => 'rejected']);

        expect(webhookPlanChangeConfirmations())->toHaveCount(0)
            ->and(webhookPlanChangeFootprint($clinic))->toBe($before)
            ->and(BillingWebhookEvent::query()->sole()->status->value)->toBe('rejected');
    })->with([
        'sem a assinatura' => [['subscription' => null]],
        'sem o pedido de troca' => [['pendingUpdateId' => null]],
    ]);
});
