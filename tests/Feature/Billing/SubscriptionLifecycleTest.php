<?php

declare(strict_types=1);

use App\Enums\CheckoutPurpose;
use App\Enums\CheckoutStatus;
use App\Enums\ClinicAccessStatus;
use App\Enums\PaymentReversal;
use App\Enums\SubscriptionStatus;
use App\Jobs\CancelReplacedSubscription;
use App\Models\BillingCheckout;
use App\Models\BillingPayment;
use App\Models\BillingPrice;
use App\Models\BillingWebhookEvent;
use App\Models\Clinic;
use App\Models\ClinicSubscription;
use App\Models\User;
use App\Services\Clinic\ClinicAccessService;
use Database\Seeders\BillingPriceSeeder;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\FakeAbacatePay;

uses(RefreshDatabase::class);

const LIFECYCLE_NOW = '2026-11-13 12:20:00';

const LIFECYCLE_SECRET = 'segredo-do-webhook-do-ciclo';

const LIFECYCLE_SUBSCRIPTION = 'subs_CG3AfeTHwpng5X6mGjhjRM3Q';

const LIFECYCLE_ACTIVATION_CHECKOUT = 'bill_3nd6qP0D6W1XT4S3pMWC2MeG';

const LIFECYCLE_RENEWAL_CHECKOUT = 'bill_RENOVACAOprovisoria00001';

const LIFECYCLE_RENEWAL_PAYMENT = 'card_PROVISORIOrenovacao0001';

const LIFECYCLE_CUSTOMER = 'cust_erkEkjRmQhsrcYsnaGLAN5bT';

const LIFECYCLE_PRODUCT = 'prod_4CPqxsdEZQBmEgrdasQze2EW';

const LIFECYCLE_PROFISSIONAL_MENSAL = 'luxclin-profissional-mensal-v1';

const LIFECYCLE_REGULARIZATION_CHECKOUT = 'bill_REGULARIZACAO000000000001';

const LIFECYCLE_REGULARIZATION_SUBSCRIPTION = 'subs_REGULARIZACAO00000000001';

beforeEach(function (): void {
    $this->travelTo(Carbon::parse(LIFECYCLE_NOW, 'UTC'));
    Notification::fake();
    $this->gateway = FakeAbacatePay::install();
    config([
        'services.abacatepay.webhook_secret' => LIFECYCLE_SECRET,
        'billing.operator_alert_email' => 'operador@luxclin.test',
    ]);
    $this->seed(BillingPriceSeeder::class);

    BillingPrice::query()->each(fn (BillingPrice $price) => $price->update([
        'gateway_product_id' => $price->external_id === LIFECYCLE_PROFISSIONAL_MENSAL ? LIFECYCLE_PRODUCT : 'prod_'.substr(md5($price->external_id), 0, 24),
    ]));

    $this->log = captureLogLines();
});

function lifecycleEvent(string $fixture, ?Closure $change = null): string
{
    $event = json_decode((string) file_get_contents(__DIR__.'/../../Support/abacatepay/'.$fixture), true, flags: JSON_THROW_ON_ERROR);
    $event['id'] = 'log_'.fake()->unique()->bothify('????????????????????????');

    if ($change !== null) {
        $event = $change($event);
    }

    return json_encode($event, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
}

function lifecyclePost(string $body): TestResponse
{
    $signature = base64_encode(hash_hmac('sha256', $body, (string) config('services.abacatepay.webhook_public_key'), true));

    return test()->call('POST', '/api/webhooks/abacatepay?webhookSecret='.urlencode(LIFECYCLE_SECRET), [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_WEBHOOK_SIGNATURE' => $signature,
    ], $body);
}

function lifecycleProfissionalMensal(): BillingPrice
{
    return BillingPrice::query()->where('external_id', LIFECYCLE_PROFISSIONAL_MENSAL)->firstOrFail();
}

function lifecycleSubscribedClinic(string $periodEnd, ClinicAccessStatus $stored = ClinicAccessStatus::Active, array $subscription = [], array $clinic = []): Clinic
{
    $created = Clinic::factory()->create(['access_status' => $stored, ...$clinic]);

    ClinicSubscription::factory()->gateway()->create([
        'clinic_id' => $created->id,
        'billing_price_id' => lifecycleProfissionalMensal()->id,
        'gateway_subscription_id' => LIFECYCLE_SUBSCRIPTION,
        'gateway_customer_id' => LIFECYCLE_CUSTOMER,
        'current_period_end' => Carbon::parse($periodEnd, 'UTC'),
        ...$subscription,
    ]);

    return $created;
}

function lifecycleSubscription(string $gatewayId = LIFECYCLE_SUBSCRIPTION): ClinicSubscription
{
    return ClinicSubscription::query()->withoutGlobalScopes()->where('gateway_subscription_id', $gatewayId)->sole();
}

function lifecycleRenewalCheckout(array $overrides = []): array
{
    return [
        ...json_decode((string) file_get_contents(__DIR__.'/../../Support/abacatepay/provisorias/provisoria-renewal-checkout-get.json'), true)['data'],
        ...$overrides,
    ];
}

function lifecycleRenewalInGateway(FakeAbacatePay $gateway, array $checkout = [], array $subscription = []): void
{
    $gateway->withSubscription(LIFECYCLE_ACTIVATION_CHECKOUT, LIFECYCLE_SUBSCRIPTION, $subscription);
    $gateway->withSubscriptionCheckout(LIFECYCLE_RENEWAL_CHECKOUT, lifecycleRenewalCheckout($checkout));
}

function lifecycleExpiredLocally(string $periodStart, string $periodEnd): Clinic
{
    return lifecycleSubscribedClinic($periodEnd, ClinicAccessStatus::PastDue, ['current_period_start' => Carbon::parse($periodStart, 'UTC')]);
}

function lifecyclePeriodEnd(): string
{
    return lifecycleSubscription()->current_period_end->utc()->format('Y-m-d H:i:s');
}

function lifecycleRenewed(): string
{
    return lifecycleEvent('provisorias/provisoria-subscription.renewed.json');
}

function lifecycleAlerts(string $log): array
{
    preg_match_all('/"alert":"([a-z_]+)"/', $log, $matches);

    return $matches[1];
}

function lifecycleActivities(Clinic $clinic, string $description): int
{
    return Activity::query()
        ->where('log_name', 'billing')
        ->where('subject_id', $clinic->id)
        ->where('description', $description)
        ->count();
}

function lifecycleCanceledInGateway(): array
{
    return array_values(array_map(
        fn (array $call): string => $call[2]['id'],
        array_filter(FakeAbacatePay::calls(), fn (array $call): bool => $call[1] === '/subscriptions/cancel'),
    ));
}

function lifecycleAccessAt(Clinic $clinic, string $instant): array
{
    test()->travelTo(Carbon::parse($instant, 'UTC'));
    $access = app(ClinicAccessService::class)->accessOf($clinic->fresh());

    return [$access->status, $access->blockedAt?->utc()->format('Y-m-d H:i:s')];
}

function lifecycleRegularizingClinic(FakeAbacatePay $gateway): Clinic
{
    $clinic = lifecycleSubscribedClinic('2026-11-09 12:00:00', ClinicAccessStatus::PastDue);
    $gateway->withSubscription(LIFECYCLE_ACTIVATION_CHECKOUT, LIFECYCLE_SUBSCRIPTION);

    BillingCheckout::factory()->forPrice(lifecycleProfissionalMensal())->create([
        'clinic_id' => $clinic->id,
        'purpose' => CheckoutPurpose::Regularization,
        'gateway_checkout_id' => LIFECYCLE_REGULARIZATION_CHECKOUT,
        'gateway_customer_id' => LIFECYCLE_CUSTOMER,
    ]);
    $gateway->withSubscriptionCheckout(LIFECYCLE_REGULARIZATION_CHECKOUT);
    $gateway->withSubscription(LIFECYCLE_REGULARIZATION_CHECKOUT, LIFECYCLE_REGULARIZATION_SUBSCRIPTION, ['createdAt' => '2026-11-13T12:18:00.000Z']);

    return $clinic;
}

function lifecycleRegularizationPaid(): string
{
    return lifecycleEvent('09-1-subscription.completed.json', function (array $event): array {
        $event['data']['checkout']['id'] = LIFECYCLE_REGULARIZATION_CHECKOUT;
        $event['data']['subscription']['id'] = LIFECYCLE_REGULARIZATION_SUBSCRIPTION;
        unset($event['data']['payment']);

        return $event;
    });
}

describe('renovação', function (): void {
    it('estende o período uma vez só a partir do fim anterior, com pagamento e trilha, mesmo com o evento duplicado com id novo', function (string $now, string $periodEnd, ClinicAccessStatus $stored, array $subscription, string $expectedEnd, array $alerts): void {
        $this->travelTo(Carbon::parse($now, 'UTC'));
        $clinic = lifecycleSubscribedClinic($periodEnd, $stored, $subscription);
        lifecycleRenewalInGateway($this->gateway);

        lifecyclePost(lifecycleRenewed())->assertOk()->assertExactJson(['received' => true, 'status' => 'processed']);
        lifecyclePost(lifecycleRenewed())->assertOk()->assertExactJson(['received' => true, 'status' => 'processed']);

        $payment = BillingPayment::query()->where('clinic_id', $clinic->id)->sole();

        expect(lifecycleSubscription()->current_period_end->utc()->format('Y-m-d H:i:s'))->toBe($expectedEnd)
            ->and($payment->only(['gateway_checkout_id', 'gateway_payment_id', 'amount_cents']))->toBe([
                'gateway_checkout_id' => LIFECYCLE_RENEWAL_CHECKOUT,
                'gateway_payment_id' => LIFECYCLE_RENEWAL_PAYMENT,
                'amount_cents' => 24700,
            ])
            ->and($clinic->fresh()->access_status)->toBe(ClinicAccessStatus::Active)
            ->and(lifecycleActivities($clinic, 'subscription_renewed'))->toBe(1)
            ->and(lifecycleAlerts(($this->log)()))->toBe($alerts);
    })->with([
        'em dia, na véspera do fim' => [LIFECYCLE_NOW, '2026-11-14 12:00:00', ClinicAccessStatus::Active, [], '2026-12-14 12:00:00', []],
        'paga na retentativa, em atraso' => [LIFECYCLE_NOW, '2026-11-09 12:00:00', ClinicAccessStatus::PastDue, [], '2026-12-09 12:00:00', []],
        'suspensa' => [LIFECYCLE_NOW, '2026-11-01 12:00:00', ClinicAccessStatus::Suspended, [], '2026-12-01 12:00:00', []],
        'fim em 31 de janeiro' => ['2027-01-31 15:30:00', '2027-01-31 15:00:00', ClinicAccessStatus::PastDue, [], '2027-02-28 15:00:00', []],
        'cobrada depois do cancelamento local' => [LIFECYCLE_NOW, '2026-11-10 12:00:00', ClinicAccessStatus::Canceled, ['canceled_at' => '2026-11-05 12:00:00'], '2026-12-10 12:00:00', ['unexpected_renewal']],
    ]);

    it('não estende nada sem a renovação confirmada no gateway', function (Closure $gateway, int $status, array $alerts): void {
        $clinic = lifecycleSubscribedClinic('2026-11-09 12:00:00', ClinicAccessStatus::PastDue);
        $gateway($this->gateway);

        $renewed = lifecycleRenewed();
        lifecyclePost($renewed)->assertStatus($status);
        lifecyclePost($renewed)->assertStatus($status);

        expect(lifecycleSubscription()->current_period_end->utc()->format('Y-m-d H:i:s'))->toBe('2026-11-09 12:00:00')
            ->and(BillingPayment::query()->count())->toBe(0)
            ->and($clinic->fresh()->access_status)->toBe(ClinicAccessStatus::PastDue)
            ->and(lifecycleAlerts(($this->log)()))->toBe($alerts);
    })->with([
        'checkout da renovação ainda pendente' => [fn (FakeAbacatePay $gateway) => lifecycleRenewalInGateway($gateway, ['status' => 'PENDING', 'paidAmount' => null]), 503, []],
        'gateway fora do ar' => [function (FakeAbacatePay $gateway): void {
            lifecycleRenewalInGateway($gateway);
            $gateway->failWith(500);
        }, 503, []],
        'gateway recusa o checkout da renovação' => [function (FakeAbacatePay $gateway): void {
            lifecycleRenewalInGateway($gateway);
            $gateway->refuseSubscriptionCheckout(LIFECYCLE_RENEWAL_CHECKOUT);
        }, 503, ['subscription_diverged']],
        'checkout da renovação de outro cliente' => [fn (FakeAbacatePay $gateway) => lifecycleRenewalInGateway($gateway, ['customerId' => 'cust_outroCliente00000000000']), 200, ['payment_rejected']],
        'assinatura de outro cliente no gateway' => [fn (FakeAbacatePay $gateway) => lifecycleRenewalInGateway($gateway, subscription: ['customerId' => 'cust_outroCliente00000000000']), 200, ['payment_rejected']],
        'valor diferente do plano' => [fn (FakeAbacatePay $gateway) => lifecycleRenewalInGateway($gateway, ['amount' => 14700, 'paidAmount' => 14700]), 200, ['payment_rejected']],
        'produto diferente do plano' => [fn (FakeAbacatePay $gateway) => lifecycleRenewalInGateway($gateway, ['items' => [['id' => 'prod_outroProduto0000000000', 'quantity' => 1]]]), 200, ['payment_rejected']],
    ]);

    it('não estende de novo pela renovação que repete o pagamento com outro checkout', function (): void {
        lifecycleSubscribedClinic('2026-11-09 12:00:00', ClinicAccessStatus::PastDue);
        lifecycleRenewalInGateway($this->gateway);
        $this->gateway->withSubscriptionCheckout('bill_RENOVACAOoutroCheckout01', lifecycleRenewalCheckout(['id' => 'bill_RENOVACAOoutroCheckout01']));

        lifecyclePost(lifecycleRenewed())->assertOk()->assertJson(['status' => 'processed']);
        lifecyclePost(lifecycleEvent('provisorias/provisoria-subscription.renewed.json', function (array $event): array {
            $event['data']['checkout']['id'] = 'bill_RENOVACAOoutroCheckout01';

            return $event;
        }))->assertOk()->assertJson(['status' => 'processed']);

        expect(lifecyclePeriodEnd())->toBe('2026-12-09 12:00:00')
            ->and(BillingPayment::query()->count())->toBe(1);
    });
});

it('só registra a falha de cobrança na trilha, uma vez por tentativa, sem mexer no período nem no acesso', function (string $fixture): void {
    $clinic = lifecycleSubscribedClinic('2026-11-14 12:00:00');

    lifecyclePost(lifecycleEvent($fixture))->assertOk()->assertExactJson(['received' => true, 'status' => 'processed']);
    lifecyclePost(lifecycleEvent($fixture))->assertOk()->assertExactJson(['received' => true, 'status' => 'processed']);

    expect(lifecycleActivities($clinic, 'payment_failed'))->toBe(1)
        ->and(lifecycleSubscription()->current_period_end->utc()->format('Y-m-d H:i:s'))->toBe('2026-11-14 12:00:00')
        ->and($clinic->fresh()->access_status)->toBe(ClinicAccessStatus::Active)
        ->and(BillingPayment::query()->count())->toBe(0);
})->with([
    'com o objeto payment' => ['provisorias/provisoria-subscription.payment_failed-com-payment.json'],
    'sem o objeto payment' => ['provisorias/provisoria-subscription.payment_failed-sem-payment.json'],
]);

it('conta pelo id do evento a falha de cobrança que não identifica a tentativa', function (Closure $withoutAttempt): void {
    $clinic = lifecycleSubscribedClinic('2026-11-14 12:00:00');

    lifecyclePost(lifecycleEvent('provisorias/provisoria-subscription.payment_failed-sem-payment.json', $withoutAttempt))->assertOk();
    lifecyclePost(lifecycleEvent('provisorias/provisoria-subscription.payment_failed-sem-payment.json', $withoutAttempt))->assertOk();

    expect(lifecycleActivities($clinic, 'payment_failed'))->toBe(2);
})->with([
    'sem número da tentativa nem parcela' => [function (array $event): array {
        unset($event['data']['retryNumber'], $event['data']['installmentId']);

        return $event;
    }],
    'número da tentativa em texto, sem parcela' => [function (array $event): array {
        $event['data']['retryNumber'] = '1';
        unset($event['data']['installmentId']);

        return $event;
    }],
]);

describe('cancelamento no gateway', function (): void {
    it('grava o cancelamento confirmado no gateway e segue a régua certa', function (string $fixture, string $periodEnd, ClinicAccessStatus $stored, ClinicAccessStatus $now, string $later, array $expectedLater): void {
        $clinic = lifecycleSubscribedClinic($periodEnd, $stored);
        $this->gateway->withSubscription(LIFECYCLE_ACTIVATION_CHECKOUT, LIFECYCLE_SUBSCRIPTION, ['status' => 'CANCELLED']);

        lifecyclePost(lifecycleEvent($fixture))->assertOk()->assertExactJson(['received' => true, 'status' => 'processed']);

        expect(lifecycleSubscription()->canceled_at?->utc()->format('Y-m-d H:i:s'))->toBe(LIFECYCLE_NOW)
            ->and($clinic->fresh()->access_status)->toBe($now)
            ->and(lifecycleActivities($clinic, 'subscription_canceled'))->toBe(1)
            ->and(lifecycleAccessAt($clinic, $later))->toBe($expectedLater);
    })->with([
        'pelo painel, com período pago restante' => [
            'provisorias/provisoria-subscription.cancelled-manual.json', '2026-11-20 12:00:00', ClinicAccessStatus::Active,
            ClinicAccessStatus::Active, '2026-11-20 12:00:00', [ClinicAccessStatus::Canceled, '2026-12-20 12:00:00'],
        ],
        'tentativas esgotadas antes do fim local, com dias creditados' => [
            'provisorias/provisoria-subscription.cancelled-tentativas.json', '2026-11-20 12:00:00', ClinicAccessStatus::Active,
            ClinicAccessStatus::Active, '2026-11-21 12:00:00', [ClinicAccessStatus::PastDue, '2026-12-27 12:00:00'],
        ],
        'tentativas esgotadas, já em atraso' => [
            'provisorias/provisoria-subscription.cancelled-tentativas.json', '2026-11-10 12:00:00', ClinicAccessStatus::PastDue,
            ClinicAccessStatus::PastDue, '2026-11-17 12:00:00', [ClinicAccessStatus::Suspended, '2026-12-17 12:00:00'],
        ],
    ]);

    it('completa com o motivo do evento o cancelamento que a reconciliação descobriu antes, uma vez só, e não toca no cancelado pelo owner', function (Closure $canceledFirst, ?string $storedReason, int $canceledTrails, array $expectedLater): void {
        $clinic = lifecycleSubscribedClinic('2026-11-20 12:00:00');
        $this->gateway->withSubscription(LIFECYCLE_ACTIVATION_CHECKOUT, LIFECYCLE_SUBSCRIPTION, ['status' => 'CANCELLED']);
        $canceledFirst($clinic);
        $canceledAt = lifecycleSubscription()->canceled_at?->toISOString();

        $this->travelTo(Carbon::parse('2026-11-14 12:00:00', 'UTC'));
        lifecyclePost(lifecycleEvent('provisorias/provisoria-subscription.cancelled-tentativas.json'))->assertOk();
        lifecyclePost(lifecycleEvent('provisorias/provisoria-subscription.cancelled-tentativas.json'))->assertOk();

        expect(lifecycleSubscription()->gateway_cancel_reason)->toBe($storedReason)
            ->and(lifecycleSubscription()->canceled_at?->toISOString())->toBe($canceledAt)
            ->and(lifecycleActivities($clinic, 'subscription_canceled'))->toBe($canceledTrails)
            ->and(lifecycleAccessAt($clinic, '2026-11-21 12:00:00'))->toBe($expectedLater);
    })->with([
        'descoberto antes pela reconciliação, sem motivo' => [
            fn () => test()->artisan('billing:reconcile')->assertSuccessful(),
            'max_payment_retries_exceeded', 2, [ClinicAccessStatus::PastDue, '2026-12-27 12:00:00'],
        ],
        'cancelado antes pelo owner' => [
            fn (Clinic $clinic) => lifecycleSubscription()->update([
                'canceled_at' => now(),
                'canceled_by_user_id' => User::factory()->create(['clinic_id' => $clinic->id])->id,
                'cancellation_reason' => 'too_expensive',
            ]),
            null, 0, [ClinicAccessStatus::Canceled, '2026-12-20 12:00:00'],
        ],
    ]);

    it('não grava o cancelamento que o gateway não confirma nem o de assinatura que nenhuma clínica tem', function (string $gatewayStatus, string $localId, int $status, array $calls): void {
        $clinic = lifecycleSubscribedClinic('2026-11-20 12:00:00', subscription: ['gateway_subscription_id' => $localId]);
        $this->gateway->withSubscription(LIFECYCLE_ACTIVATION_CHECKOUT, LIFECYCLE_SUBSCRIPTION, ['status' => $gatewayStatus]);

        lifecyclePost(lifecycleEvent('provisorias/provisoria-subscription.cancelled-manual.json'))->assertStatus($status);

        expect(lifecycleSubscription($localId)->canceled_at)->toBeNull()
            ->and($clinic->fresh()->access_status)->toBe(ClinicAccessStatus::Active)
            ->and(FakeAbacatePay::callPaths())->toBe($calls)
            ->and(lifecycleAlerts(($this->log)()))->toBe([]);
    })->with([
        'assinatura ainda ativa no gateway' => ['ACTIVE', LIFECYCLE_SUBSCRIPTION, 503, ['GET /subscriptions/get']],
        'assinatura que nenhuma clínica tem' => ['CANCELLED', 'subs_outraDaClinica000000000', 200, []],
    ]);
});

it('ignora reembolso e contestação sem consultar o gateway e alerta o operador uma vez, salvo o já registrado pelo comando', function (string $type, ?PaymentReversal $registered, array $alerts): void {
    lifecycleSubscribedClinic('2026-12-13 12:00:00');
    $payment = BillingPayment::factory()->create([
        'clinic_subscription_id' => lifecycleSubscription()->id,
        'gateway_checkout_id' => LIFECYCLE_ACTIVATION_CHECKOUT,
        'reversal' => $registered,
        'reversed_at' => $registered === null ? null : now(),
    ]);

    lifecyclePost(lifecycleEvent('18c-checkout.refunded.json', function (array $event) use ($type): array {
        $event['event'] = $type;
        $event['data']['checkout']['id'] = LIFECYCLE_ACTIVATION_CHECKOUT;

        return $event;
    }))->assertOk()->assertExactJson(['received' => true, 'status' => 'ignored']);

    expect(FakeAbacatePay::calls())->toBe([])
        ->and(lifecycleAlerts(($this->log)()))->toBe($alerts)
        ->and(BillingWebhookEvent::query()->sole()->status->value)->toBe('ignored');

    if ($alerts !== []) {
        expect(($this->log)())->toContain($payment->clinic_id);
    }
})->with([
    'reembolso' => ['checkout.refunded', null, ['payment_reversed']],
    'contestação' => ['checkout.disputed', null, ['payment_reversed']],
    'reembolso já registrado pelo comando' => ['checkout.refunded', PaymentReversal::Refund, []],
]);

describe('estorno pelo operador', function (): void {
    it('registra o estorno, encerra o acesso pago e cancela a assinatura no gateway', function (string $command, string $reversal, bool $founder, ClinicAccessStatus $expected, string $blockedAt): void {
        $clinic = lifecycleSubscribedClinic('2026-12-13 12:00:00', clinic: ['founder_pricing' => $founder]);
        $payment = BillingPayment::factory()->create(['clinic_subscription_id' => lifecycleSubscription()->id, 'gateway_checkout_id' => LIFECYCLE_ACTIVATION_CHECKOUT]);
        $this->gateway->withSubscription(LIFECYCLE_ACTIVATION_CHECKOUT, LIFECYCLE_SUBSCRIPTION);

        $this->artisan($command, ['document' => $clinic->document])->assertSuccessful();

        expect($payment->fresh()->reversal?->value)->toBe($reversal)
            ->and($clinic->fresh()->access_status)->toBe($expected)
            ->and($clinic->fresh()->founder_pricing)->toBeFalse()
            ->and(app(ClinicAccessService::class)->accessOf($clinic->fresh())->blockedAt?->utc()->format('Y-m-d H:i:s'))->toBe($blockedAt)
            ->and($this->gateway->subscriptionStatus(LIFECYCLE_SUBSCRIPTION))->toBe('CANCELLED');
    })->with([
        'reembolso' => ['billing:refund', 'refund', false, ClinicAccessStatus::Canceled, '2026-12-13 12:20:00'],
        'contestação de fundadora' => ['billing:chargeback', 'chargeback', true, ClinicAccessStatus::Suspended, '2026-12-13 12:20:00'],
    ]);

    it('só marca o estorno do pagamento de uma assinatura já substituída, sem tocar na vigente, no acesso nem no gateway', function (string $command, string $reversal, string $trail, Closure $current): void {
        $clinic = Clinic::factory()->founder()->create();
        $replaced = ClinicSubscription::factory()->gateway()->ended()->create([
            'clinic_id' => $clinic->id,
            'gateway_subscription_id' => LIFECYCLE_SUBSCRIPTION,
            'gateway_customer_id' => LIFECYCLE_CUSTOMER,
        ]);
        $vigente = $current($clinic);
        $payment = BillingPayment::factory()->create(['clinic_subscription_id' => $replaced->id, 'gateway_checkout_id' => LIFECYCLE_ACTIVATION_CHECKOUT]);
        $untouched = fn (): array => [
            $vigente->fresh()->current_period_end?->toISOString(),
            $vigente->fresh()->canceled_at,
            $vigente->fresh()->status,
            $clinic->fresh()->access_status,
            $clinic->fresh()->founder_pricing,
        ];
        $before = $untouched();

        $this->artisan($command, ['document' => $clinic->document, '--checkout' => LIFECYCLE_ACTIVATION_CHECKOUT])->assertSuccessful();
        $this->artisan($command, ['document' => $clinic->document, '--checkout' => LIFECYCLE_ACTIVATION_CHECKOUT])->assertFailed();

        $recorded = Activity::query()->where('log_name', 'billing')->where('subject_id', $clinic->id)->where('description', $trail)->sole();

        expect($payment->fresh()->reversal?->value)->toBe($reversal)
            ->and($recorded->getExtraProperty('gateway_subscription_id'))->toBe(LIFECYCLE_SUBSCRIPTION)
            ->and(lifecycleAlerts(($this->log)()))->toBe(['payment_reversed'])
            ->and(FakeAbacatePay::calls())->toBe([])
            ->and($untouched())->toBe($before);
    })->with([
        'reembolso, vigente paga pelo gateway' => ['billing:refund', 'refund', 'payment_refunded', fn (Clinic $clinic) => ClinicSubscription::factory()->gateway()->create(['clinic_id' => $clinic->id, 'gateway_customer_id' => LIFECYCLE_CUSTOMER])],
        'contestação de fundadora, vigente paga pelo gateway' => ['billing:chargeback', 'chargeback', 'payment_charged_back', fn (Clinic $clinic) => ClinicSubscription::factory()->gateway()->create(['clinic_id' => $clinic->id, 'gateway_customer_id' => LIFECYCLE_CUSTOMER])],
        'contestação de fundadora, vigente manual' => ['billing:chargeback', 'chargeback', 'payment_charged_back', fn (Clinic $clinic) => ClinicSubscription::factory()->create(['clinic_id' => $clinic->id])],
    ]);

    it('não registra nada do reembolso quando o gateway está fora', function (): void {
        $clinic = lifecycleSubscribedClinic('2026-12-13 12:00:00');
        $payment = BillingPayment::factory()->create(['clinic_subscription_id' => lifecycleSubscription()->id, 'gateway_checkout_id' => LIFECYCLE_ACTIVATION_CHECKOUT]);
        $this->gateway->failWith(500);

        $this->artisan('billing:refund', ['document' => $clinic->document])->assertFailed();

        expect($payment->fresh()->reversal)->toBeNull()
            ->and(lifecycleSubscription()->canceled_at)->toBeNull()
            ->and(lifecycleSubscription()->current_period_end->utc()->format('Y-m-d H:i:s'))->toBe('2026-12-13 12:00:00')
            ->and($clinic->fresh()->access_status)->toBe(ClinicAccessStatus::Active);
    });
});

describe('reconciliação diária', function (): void {
    it('ativa o pendente pago sem webhook, grava o cancelamento feito no gateway e alerta a divergência de valor', function (): void {
        $paidWithoutWebhook = Clinic::factory()->trial()->create(['trial_ends_at' => now()->addDays(3)]);
        BillingCheckout::factory()->forPrice(lifecycleProfissionalMensal())->create([
            'clinic_id' => $paidWithoutWebhook->id,
            'gateway_checkout_id' => LIFECYCLE_ACTIVATION_CHECKOUT,
            'gateway_customer_id' => LIFECYCLE_CUSTOMER,
        ]);
        $this->gateway->withSubscriptionCheckout(LIFECYCLE_ACTIVATION_CHECKOUT);
        $this->gateway->withSubscription(LIFECYCLE_ACTIVATION_CHECKOUT, 'subs_pagaSemWebhook000000000');

        $canceledThere = lifecycleSubscribedClinic('2026-11-20 12:00:00', subscription: ['gateway_subscription_id' => 'subs_canceladaLa0000000000000']);
        $this->gateway->withSubscription('bill_daCanceladaLa0000000000000', 'subs_canceladaLa0000000000000', ['status' => 'CANCELLED']);

        $diverged = lifecycleSubscribedClinic('2026-11-20 12:00:00', subscription: ['gateway_subscription_id' => 'subs_valorDivergente000000000']);
        $this->gateway->withSubscription('bill_doValorDivergente0000000', 'subs_valorDivergente000000000', ['amount' => 14700]);

        $this->artisan('billing:reconcile')->assertSuccessful();

        expect($paidWithoutWebhook->fresh()->access_status)->toBe(ClinicAccessStatus::Active)
            ->and(lifecycleSubscription('subs_pagaSemWebhook000000000')->clinic_id)->toBe($paidWithoutWebhook->id)
            ->and(lifecycleSubscription('subs_canceladaLa0000000000000')->canceled_at)->not->toBeNull()
            ->and($canceledThere->fresh()->access_status)->toBe(ClinicAccessStatus::Active)
            ->and(lifecycleSubscription('subs_valorDivergente000000000')->canceled_at)->toBeNull()
            ->and(lifecycleAlerts(($this->log)()))->toBe(['subscription_diverged'])
            ->and(($this->log)())->toContain($diverged->id);
    });

    it('aplica a única renovação paga que ficou sem webhook e o evento atrasado não estende de novo', function (): void {
        $clinic = lifecycleExpiredLocally('2026-10-09 12:00:00', '2026-11-09 12:00:00');
        lifecycleRenewalInGateway($this->gateway);

        $this->artisan('billing:reconcile')->assertSuccessful();
        lifecyclePost(lifecycleRenewed())->assertOk()->assertExactJson(['received' => true, 'status' => 'processed']);

        expect(lifecyclePeriodEnd())->toBe('2026-12-09 12:00:00')
            ->and(BillingPayment::query()->where('clinic_id', $clinic->id)->sole()->gateway_checkout_id)->toBe(LIFECYCLE_RENEWAL_CHECKOUT)
            ->and($clinic->fresh()->access_status)->toBe(ClinicAccessStatus::Active)
            ->and(lifecycleActivities($clinic, 'subscription_renewed'))->toBe(1)
            ->and(lifecycleAlerts(($this->log)()))->toBe([]);
    });

    it('não estende a assinatura vencida sem uma única renovação paga que o Luxclin não conheça', function (string $periodStart, string $periodEnd, array $charges, array $alerts, array $listedCreatedAt = [], array $known = [], array $cited = []): void {
        $clinic = lifecycleExpiredLocally($periodStart, $periodEnd);
        $this->gateway->withSubscription(LIFECYCLE_ACTIVATION_CHECKOUT, LIFECYCLE_SUBSCRIPTION);

        foreach ($charges as $id => $charge) {
            $this->gateway->withSubscriptionCheckout($id, lifecycleRenewalCheckout(['id' => $id, ...$charge]));
        }

        foreach ($listedCreatedAt as $id => $createdAt) {
            $this->gateway->listCreatedAtAs($id, $createdAt);
        }

        foreach ($known as $id) {
            BillingCheckout::factory()->forPrice(lifecycleProfissionalMensal())->create([
                'clinic_id' => $clinic->id,
                'status' => CheckoutStatus::Paid,
                'gateway_checkout_id' => $id,
                'gateway_customer_id' => LIFECYCLE_CUSTOMER,
            ]);
        }

        $this->artisan('billing:reconcile')->assertSuccessful();

        expect(lifecyclePeriodEnd())->toBe($periodEnd)
            ->and(BillingPayment::query()->count())->toBe(0)
            ->and(lifecycleAlerts(($this->log)()))->toBe($alerts);

        foreach ($cited as $id) {
            expect(($this->log)())->toContain($id);
        }
    })->with([
        'duas cobranças pagas desconhecidas' => ['2026-10-09 12:00:00', '2026-11-09 12:00:00', [LIFECYCLE_RENEWAL_CHECKOUT => [], 'bill_RENOVACAOsegunda0000001' => []], ['subscription_diverged']],
        'nenhuma cobrança depois das retentativas' => ['2026-10-01 12:00:00', '2026-11-01 12:00:00', [], ['subscription_diverged']],
        'nenhuma cobrança ainda dentro das retentativas' => ['2026-10-09 12:00:00', '2026-11-09 12:00:00', [], []],
        'cobrança do mesmo dia, antes do início do período' => ['2026-10-09 12:00:00', '2026-11-09 12:00:00', [LIFECYCLE_RENEWAL_CHECKOUT => ['createdAt' => '2026-10-09T11:00:00.000Z']], []],
        'única cobrança desconhecida listada sem data' => ['2026-10-09 12:00:00', '2026-11-09 12:00:00', [LIFECYCLE_RENEWAL_CHECKOUT => []], ['subscription_diverged'], [LIFECYCLE_RENEWAL_CHECKOUT => null], [], [LIFECYCLE_RENEWAL_CHECKOUT]],
        'única cobrança desconhecida listada com data ilegível' => ['2026-10-09 12:00:00', '2026-11-09 12:00:00', [LIFECYCLE_RENEWAL_CHECKOUT => []], ['subscription_diverged'], [LIFECYCLE_RENEWAL_CHECKOUT => 'ontem'], [], [LIFECYCLE_RENEWAL_CHECKOUT]],
        'uma cobrança datada no período e outra sem data' => ['2026-10-09 12:00:00', '2026-11-09 12:00:00', [LIFECYCLE_RENEWAL_CHECKOUT => [], 'bill_SEMDATAsegunda0000000001' => []], ['subscription_diverged'], ['bill_SEMDATAsegunda0000000001' => null], [], ['bill_SEMDATAsegunda0000000001']],
        'cobrança já conhecida listada sem data' => ['2026-10-09 12:00:00', '2026-11-09 12:00:00', [LIFECYCLE_ACTIVATION_CHECKOUT => ['createdAt' => '2026-10-13T12:11:00.406Z']], [], [LIFECYCLE_ACTIVATION_CHECKOUT => null], [LIFECYCLE_ACTIVATION_CHECKOUT]],
    ]);

    it('termina com falha e alerta quando o gateway recusa o checkout da renovação que ele listou', function (): void {
        lifecycleExpiredLocally('2026-10-09 12:00:00', '2026-11-09 12:00:00');
        lifecycleRenewalInGateway($this->gateway);
        $this->gateway->refuseSubscriptionCheckout(LIFECYCLE_RENEWAL_CHECKOUT);

        $this->artisan('billing:reconcile')->assertFailed();

        expect(lifecyclePeriodEnd())->toBe('2026-11-09 12:00:00')
            ->and(BillingPayment::query()->count())->toBe(0)
            ->and(lifecycleAlerts(($this->log)()))->toBe(['subscription_diverged']);
    });

    it('agenda a reconciliação todo dia às 04:05, antes da rotina das assinaturas', function (): void {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn (Event $event): bool => str_contains((string) $event->command, 'billing:reconcile'));

        expect($events)->toHaveCount(1)
            ->and($events->first()->expression)->toBe('5 4 * * *');
    });

    it('termina com falha quando o gateway não responde', function (): void {
        lifecycleSubscribedClinic('2026-11-20 12:00:00');
        $this->gateway->failWith(500);

        $this->artisan('billing:reconcile')->assertFailed();

        expect(lifecycleSubscription()->canceled_at)->toBeNull();
    });
});

describe('regularização do atraso por checkout novo', function (): void {
    it('ativa a assinatura nova e só cancela a antiga no gateway depois, fora da ativação', function (): void {
        Queue::fake();
        $clinic = lifecycleRegularizingClinic($this->gateway);

        lifecyclePost(lifecycleRegularizationPaid())->assertOk()->assertJson(['status' => 'processed']);

        expect(lifecycleSubscription(LIFECYCLE_REGULARIZATION_SUBSCRIPTION)->status)->toBe(SubscriptionStatus::Active)
            ->and(lifecycleSubscription()->status)->toBe(SubscriptionStatus::Ended)
            ->and($clinic->fresh()->access_status)->toBe(ClinicAccessStatus::Active)
            ->and($this->gateway->subscriptionStatus(LIFECYCLE_SUBSCRIPTION))->toBe('ACTIVE');

        Queue::assertPushed(CancelReplacedSubscription::class, fn (CancelReplacedSubscription $job): bool => $job->gatewaySubscriptionId === LIFECYCLE_SUBSCRIPTION);
        Queue::pushed(CancelReplacedSubscription::class)->each(fn (CancelReplacedSubscription $job) => app()->call([$job, 'handle']));

        expect($this->gateway->subscriptionStatus(LIFECYCLE_SUBSCRIPTION))->toBe('CANCELLED')
            ->and($this->gateway->subscriptionStatus(LIFECYCLE_REGULARIZATION_SUBSCRIPTION))->toBe('ACTIVE');
    });

    it('trata a assinatura nova como inesperada quando a antiga renovou antes de ela ser paga', function (): void {
        $clinic = lifecycleRegularizingClinic($this->gateway);
        lifecycleRenewalInGateway($this->gateway);

        lifecyclePost(lifecycleRenewed())->assertOk()->assertJson(['status' => 'processed']);
        lifecyclePost(lifecycleRegularizationPaid())->assertOk()->assertJson(['status' => 'unmatched']);

        expect(lifecycleSubscription()->status)->toBe(SubscriptionStatus::Active)
            ->and(lifecycleSubscription()->current_period_end->utc()->format('Y-m-d H:i:s'))->toBe('2026-12-09 12:00:00')
            ->and(ClinicSubscription::query()->withoutGlobalScopes()->where('gateway_subscription_id', LIFECYCLE_REGULARIZATION_SUBSCRIPTION)->exists())->toBeFalse()
            ->and(lifecycleCanceledInGateway())->toBe([LIFECYCLE_REGULARIZATION_SUBSCRIPTION])
            ->and($clinic->fresh()->access_status)->toBe(ClinicAccessStatus::Active)
            ->and(lifecycleAlerts(($this->log)()))->toBe(['unexpected_subscription']);
    });

    it('não estende a assinatura já substituída que renova depois e alerta o reembolso', function (): void {
        lifecycleRegularizingClinic($this->gateway);
        lifecyclePost(lifecycleRegularizationPaid())->assertOk()->assertJson(['status' => 'processed']);
        lifecycleRenewalInGateway($this->gateway);

        lifecyclePost(lifecycleRenewed())->assertOk()->assertJson(['status' => 'unmatched']);

        expect(lifecycleSubscription()->current_period_end->utc()->format('Y-m-d H:i:s'))->toBe('2026-11-09 12:00:00')
            ->and(BillingPayment::query()->where('gateway_checkout_id', LIFECYCLE_RENEWAL_CHECKOUT)->exists())->toBeFalse()
            ->and(lifecycleAlerts(($this->log)()))->toBe(['unexpected_renewal']);
    });
});
