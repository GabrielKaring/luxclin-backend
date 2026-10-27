<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Enums\BillingInterval;
use App\Enums\CheckoutPurpose;
use App\Enums\CheckoutStatus;
use App\Enums\ClinicAccessStatus;
use App\Enums\PlanCode;
use App\Enums\PlanModule;
use App\Enums\SubscriptionStatus;
use App\Jobs\CancelReplacedSubscription;
use App\Jobs\RequestGatewayPlanChange;
use App\Models\Appointment;
use App\Models\BillingCheckout;
use App\Models\BillingPayment;
use App\Models\BillingPrice;
use App\Models\BillingRefusedRenewal;
use App\Models\Clinic;
use App\Models\ClinicalRecord;
use App\Models\ClinicSubscription;
use App\Models\Commission;
use App\Models\Procedure;
use App\Models\User;
use App\Notifications\SubscriptionDowngradedNotification;
use App\Notifications\SubscriptionPaymentConfirmedNotification;
use App\Services\Billing\EntitlementService;
use App\Services\Billing\ScheduledPlanChangeService;
use Database\Seeders\BillingPriceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\FakeAbacatePay;

uses(RefreshDatabase::class);

const PLAN_CHANGE_NOW = '2026-11-13 12:00:00';

const PLAN_CHANGE_SECRET = 'segredo-do-webhook-da-troca';

const PLAN_CHANGE_SUBSCRIPTION = 'subs_CG3AfeTHwpng5X6mGjhjRM3Q';

const PLAN_CHANGE_ACTIVATION_CHECKOUT = 'bill_3nd6qP0D6W1XT4S3pMWC2MeG';

const PLAN_CHANGE_RENEWAL_CHECKOUT = 'bill_RENOVACAOprovisoria00001';

const PLAN_CHANGE_CUSTOMER = 'cust_erkEkjRmQhsrcYsnaGLAN5bT';

const PLAN_CHANGE_ANNUAL_SUBSCRIPTION = 'subs_ANUALdaTrocaDeCiclo00001';

const PLAN_CHANGE_ANCHOR = '2026-11-13 13:00:00';

beforeEach(function (): void {
    $this->travelTo(Carbon::parse(PLAN_CHANGE_NOW, 'UTC'));
    Notification::fake();
    $this->gateway = FakeAbacatePay::install();
    config([
        'services.abacatepay.webhook_secret' => PLAN_CHANGE_SECRET,
        'billing.operator_alert_email' => 'operador@luxclin.test',
    ]);
    $this->seed(BillingPriceSeeder::class);

    BillingPrice::query()->each(fn (BillingPrice $price) => $price->update([
        'gateway_product_id' => $this->gateway->withProduct(
            $price->external_id,
            $price->amount_cents,
            $price->interval === BillingInterval::Monthly ? 'MONTHLY' : 'ANNUALLY',
        ),
    ]));

    $this->log = captureLogLines();
});

function planChangePrice(PlanCode $plan, BillingInterval $interval, bool $founder = false): BillingPrice
{
    return BillingPrice::query()->where(['plan' => $plan, 'interval' => $interval, 'founder' => $founder])->sole();
}

function planChangeClinic(array $subscription = [], bool $founder = false, PlanCode $plan = PlanCode::Essencial, BillingInterval $interval = BillingInterval::Monthly): Clinic
{
    $clinic = Clinic::factory()->create(['founder_pricing' => $founder, 'financial_module_since' => null]);
    $price = planChangePrice($plan, $interval, $founder);

    ClinicSubscription::factory()->gateway($interval)->create([
        'clinic_id' => $clinic->id,
        'plan' => $plan,
        'billing_price_id' => $price->id,
        'amount_cents' => $price->amount_cents,
        'gateway_subscription_id' => PLAN_CHANGE_SUBSCRIPTION,
        'gateway_customer_id' => PLAN_CHANGE_CUSTOMER,
        'current_period_start' => Carbon::parse('2026-11-01 12:00:00', 'UTC'),
        'current_period_end' => Carbon::parse('2026-12-01 12:00:00', 'UTC'),
        ...$subscription,
    ]);

    return $clinic;
}

function planChangeOwnerOf(Clinic $clinic): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $owner = User::factory()->create(['clinic_id' => $clinic->id, 'is_active' => true]);
    $owner->assignRole('owner');
    Passport::actingAs($owner);

    return $owner;
}

function planChangeRequest(string $plan, string $interval): TestResponse
{
    return test()->postJson('/api/v1/billing/subscription/change', ['plan' => $plan, 'interval' => $interval]);
}

function planChangeSubscription(string $gatewayId = PLAN_CHANGE_SUBSCRIPTION): ClinicSubscription
{
    return ClinicSubscription::query()->withoutGlobalScopes()->where('gateway_subscription_id', $gatewayId)->sole();
}

function planChangePendingCharge(): BillingCheckout
{
    return BillingCheckout::query()->withoutGlobalScopes()
        ->where('purpose', CheckoutPurpose::UpgradeCharge)
        ->where('status', CheckoutStatus::Pending)
        ->sole();
}

function planChangeWebhook(string $fixture, Closure $change): TestResponse
{
    $event = json_decode((string) file_get_contents(__DIR__.'/../../Support/abacatepay/'.$fixture), true, flags: JSON_THROW_ON_ERROR);
    $event['id'] = 'log_'.fake()->unique()->bothify('????????????????????????');
    $body = json_encode($change($event), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $signature = base64_encode(hash_hmac('sha256', $body, (string) config('services.abacatepay.webhook_public_key'), true));

    return test()->call('POST', '/api/webhooks/abacatepay?webhookSecret='.urlencode(PLAN_CHANGE_SECRET), [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_WEBHOOK_SIGNATURE' => $signature,
    ], $body);
}

function planChangeChargeCompleted(string $gatewayCheckoutId): TestResponse
{
    return planChangeWebhook('11-8-checkout.completed-avulso.json', function (array $event) use ($gatewayCheckoutId): array {
        $event['data']['checkout']['id'] = $gatewayCheckoutId;

        return $event;
    });
}

function planChangeAlerts(string $log): array
{
    preg_match_all('/"alert":"([a-z_]+)"/', $log, $matches);

    return $matches[1];
}

function planChangeRequests(): array
{
    return array_values(array_map(
        fn (array $call): array => $call[2],
        array_filter(FakeAbacatePay::calls(), fn (array $call): bool => $call[1] === '/subscriptions/change-plan'),
    ));
}

function planChangeUpgradePaid(FakeAbacatePay $gateway): BillingCheckout
{
    planChangeRequest('profissional', 'monthly')->assertCreated();
    $charge = planChangePendingCharge();
    $gateway->payOneTimeCheckout($charge->gateway_checkout_id);
    planChangeChargeCompleted($charge->gateway_checkout_id);

    return $charge;
}

function planChangeRenewalInGateway(FakeAbacatePay $gateway, BillingPrice $chargedAt, string $checkoutId = PLAN_CHANGE_RENEWAL_CHECKOUT): void
{
    $gateway->withSubscription(PLAN_CHANGE_ACTIVATION_CHECKOUT, PLAN_CHANGE_SUBSCRIPTION, ['amount' => $chargedAt->amount_cents]);
    $gateway->withSubscriptionCheckout($checkoutId, [
        ...json_decode((string) file_get_contents(__DIR__.'/../../Support/abacatepay/provisorias/provisoria-renewal-checkout-get.json'), true)['data'],
        'id' => $checkoutId,
        'amount' => $chargedAt->amount_cents,
        'paidAmount' => $chargedAt->amount_cents,
        'items' => [['id' => $chargedAt->gateway_product_id, 'quantity' => 1]],
    ]);
}

function planChangeRenewed(FakeAbacatePay $gateway, BillingPrice $chargedAt, string $checkoutId): TestResponse
{
    planChangeRenewalInGateway($gateway, $chargedAt, $checkoutId);

    return planChangeWebhook('provisorias/provisoria-subscription.renewed.json', function (array $event) use ($checkoutId): array {
        $event['data']['checkout']['id'] = $checkoutId;
        $event['data']['payment']['id'] = 'card_'.substr($checkoutId, 5);

        return $event;
    });
}

function planChangePostponements(): Collection
{
    return Activity::query()->where('log_name', 'billing')->where('description', 'scheduled_plan_change_postponed')->orderBy('id')->get();
}

function planChangeRenewalChargedAs(FakeAbacatePay $gateway, array $checkout): TestResponse
{
    $essencial = planChangePrice(PlanCode::Essencial, BillingInterval::Monthly);
    $gateway->withSubscription(PLAN_CHANGE_ACTIVATION_CHECKOUT, PLAN_CHANGE_SUBSCRIPTION, ['amount' => $essencial->amount_cents]);
    $gateway->withSubscriptionCheckout(PLAN_CHANGE_RENEWAL_CHECKOUT, [
        'amount' => $essencial->amount_cents,
        'paidAmount' => $essencial->amount_cents,
        'customerId' => PLAN_CHANGE_CUSTOMER,
        'items' => [['id' => $essencial->gateway_product_id, 'quantity' => 1]],
        ...$checkout,
    ]);

    return planChangeWebhook('provisorias/provisoria-subscription.renewed.json', fn (array $event): array => $event);
}

function planChangeCreditedClinic(): Clinic
{
    return planChangeClinic([
        'current_period_start' => Carbon::parse(PLAN_CHANGE_ANCHOR, 'UTC'),
        'current_period_end' => Carbon::parse('2026-12-27 13:00:00', 'UTC'),
        'gateway_anchored_at' => Carbon::parse(PLAN_CHANGE_ANCHOR, 'UTC'),
    ]);
}

function planChangeChargedDowngrade(string $changeAt): Clinic
{
    $essencial = planChangePrice(PlanCode::Essencial, BillingInterval::Monthly);

    return planChangeClinic([
        'billing_price_id' => $essencial->id,
        'amount_cents' => $essencial->amount_cents,
        'current_period_start' => Carbon::parse($changeAt, 'UTC'),
        'current_period_end' => Carbon::parse($changeAt, 'UTC')->addMonthNoOverflow(),
        'gateway_anchored_at' => Carbon::parse(PLAN_CHANGE_ANCHOR, 'UTC'),
        'scheduled_plan' => PlanCode::Essencial,
        'scheduled_interval' => BillingInterval::Monthly,
        'scheduled_change_at' => Carbon::parse($changeAt, 'UTC'),
        'gateway_plan_change_price_id' => null,
        'gateway_plan_change_id' => null,
    ], plan: PlanCode::Profissional);
}

describe('upgrade com cobrança da diferença', function (): void {
    it('abre a cobrança avulsa da diferença proporcional aos dias restantes, sem liberar o plano, e reaproveita a mesma no pedido repetido', function (string $now, bool $founder, int $expected): void {
        $this->travelTo(Carbon::parse($now, 'UTC'));
        $clinic = planChangeClinic(founder: $founder);
        planChangeOwnerOf($clinic);

        $response = planChangeRequest('profissional', 'monthly')->assertCreated();

        $calls = count(Http::recorded());
        $products = array_values(array_filter(FakeAbacatePay::calls(), fn (array $call): bool => $call[1] === '/products/create'));
        $charges = array_values(array_filter(FakeAbacatePay::calls(), fn (array $call): bool => $call[1] === '/checkouts/create'));

        expect($response->json('data.amount_cents'))->toBe($expected)
            ->and($response->json('data.checkout_url'))->toStartWith('https://app.abacatepay.com/pay/')
            ->and($products)->toHaveCount(1)
            ->and($products[0][2])->toMatchArray(['price' => $expected])->not->toHaveKey('cycle')
            ->and($charges)->toHaveCount(1)
            ->and($charges[0][2]['customerId'])->toBe(PLAN_CHANGE_CUSTOMER)
            ->and(planChangeSubscription()->only(['plan', 'amount_cents']))->toBe(['plan' => PlanCode::Essencial, 'amount_cents' => $founder ? 6350 : 12700])
            ->and($clinic->fresh()->financial_module_since)->toBeNull();

        planChangeRequest('profissional', 'monthly')->assertCreated()->assertExactJson($response->json());

        expect(Http::recorded())->toHaveCount($calls);
    })->with([
        '18 de 30 dias' => [PLAN_CHANGE_NOW, false, 3000],
        'fundadora, 18 de 30 dias' => [PLAN_CHANGE_NOW, true, 1500],
        '17 de 30 dias, fração arredondada para cima' => ['2026-11-14 12:00:00', false, 2834],
    ]);

    it('cobra do profissional que sobe para o premium a diferença proporcional aos dias restantes, com a fundadora pagando o premium cheio', function (bool $founder, int $expected): void {
        planChangeOwnerOf(planChangeClinic(founder: $founder, plan: PlanCode::Profissional));

        planChangeRequest('premium', 'monthly')->assertCreated()->assertJsonPath('data.amount_cents', $expected);

        expect(planChangePendingCharge()->plan)->toBe(PlanCode::Premium)
            ->and(planChangeSubscription()->plan)->toBe(PlanCode::Profissional);
    })->with([
        'preço regular, 18 de 30 dias' => [false, 19200],
        'fundadora, 18 de 30 dias' => [true, 24510],
    ]);

    it('aplica o upgrade pago uma vez só, na hora, e pede a troca ao gateway uma vez com o subu guardado', function (Closure $confirm): void {
        $clinic = planChangeClinic();
        $owner = planChangeOwnerOf($clinic);
        $this->gateway->withSubscription(PLAN_CHANGE_ACTIVATION_CHECKOUT, PLAN_CHANGE_SUBSCRIPTION, ['amount' => 12700]);
        planChangeRequest('profissional', 'monthly')->assertCreated();
        $charge = planChangePendingCharge();
        $this->gateway->payOneTimeCheckout($charge->gateway_checkout_id);

        $confirm($charge->gateway_checkout_id);
        $confirm($charge->gateway_checkout_id);

        $subscription = planChangeSubscription();
        $profissional = planChangePrice(PlanCode::Profissional, BillingInterval::Monthly);

        expect($subscription->only(['plan', 'billing_price_id', 'amount_cents']))->toBe([
            'plan' => PlanCode::Profissional,
            'billing_price_id' => $profissional->id,
            'amount_cents' => 17700,
        ])
            ->and($subscription->current_period_end->utc()->format('Y-m-d H:i:s'))->toBe('2026-12-01 12:00:00')
            ->and($clinic->fresh()->financial_module_since?->utc()->format('Y-m-d H:i:s'))->toBe(PLAN_CHANGE_NOW)
            ->and(planChangeRequests())->toBe([['id' => PLAN_CHANGE_SUBSCRIPTION, 'productId' => $profissional->gateway_product_id, 'quantity' => 1]])
            ->and($subscription->gateway_plan_change_id)->toStartWith('subu_')
            ->and(planChangeAlerts(($this->log)()))->toBe([])
            ->and(clinicNoticesSentTo($owner))->toBe(['SubscriptionPaymentConfirmedNotification' => 1]);
        Notification::assertSentTo($owner, SubscriptionPaymentConfirmedNotification::class, fn (SubscriptionPaymentConfirmedNotification $notification): bool => $notification->toMail()->subject === 'Upgrade confirmado: plano Profissional'
            && str_contains(clinicNoticeText($notification), '(antes, Essencial)'));

        $this->getJson('/api/v1/billing/subscription')->assertOk()->assertJsonPath('data.payments', [[
            'paid_at' => now()->toISOString(),
            'amount_cents' => 3000,
            'method' => null,
            'receipt_url' => 'https://app.abacatepay.com/receipt/tran_rX4p16esF0jbDbCqhwXD2Wp4',
            'reversal' => null,
        ]]);
    })->with([
        'webhook duplicado sem o pagamento' => [fn (string $id) => planChangeChargeCompleted($id)->assertOk()->assertJsonPath('status', 'processed')],
        'verificar pagamento' => [fn () => test()->postJson('/api/v1/billing/checkout/verify')->assertOk()],
        'reconciliação diária' => [fn () => test()->artisan('billing:reconcile')->assertSuccessful()],
    ]);

    it('não aplica a cobrança paga que não confere ou que chega depois de a assinatura mudar, e alerta o reembolso', function (Closure $meanwhile, array $paid, string $status, string $alert): void {
        $clinic = planChangeClinic();
        planChangeOwnerOf($clinic);
        planChangeRequest('profissional', 'monthly')->assertCreated();
        $charge = planChangePendingCharge();
        $meanwhile();
        $this->gateway->payOneTimeCheckout($charge->gateway_checkout_id, $paid);

        planChangeChargeCompleted($charge->gateway_checkout_id)->assertOk()->assertJsonPath('status', $status);

        expect(planChangeSubscription()->plan)->toBe(PlanCode::Essencial)
            ->and(planChangeSubscription()->amount_cents)->toBe(12700)
            ->and(BillingPayment::query()->where('gateway_checkout_id', $charge->gateway_checkout_id)->exists())->toBeFalse()
            ->and(planChangeRequests())->toBe([])
            ->and(planChangeAlerts(($this->log)()))->toBe([$alert]);
    })->with([
        'valor pago menor' => [fn () => null, ['paidAmount' => 100], 'rejected', 'payment_rejected'],
        'de outro cliente' => [fn () => null, ['customerId' => 'cust_outroCliente00000000000'], 'rejected', 'payment_rejected'],
        'de outro produto' => [fn () => null, ['items' => [['id' => 'prod_outroProduto0000000000', 'quantity' => 1]]], 'rejected', 'payment_rejected'],
        'assinatura renovada antes do pagamento' => [function (): void {
            test()->travelTo(Carbon::parse('2026-12-01 12:30:00', 'UTC'));
            planChangeSubscription()->update(['current_period_start' => Carbon::parse('2026-12-01 12:00:00', 'UTC'), 'current_period_end' => Carbon::parse('2027-01-01 12:00:00', 'UTC')]);
        }, [], 'rejected', 'upgrade_charge_unapplied'],
        'assinatura cancelada' => [fn () => planChangeSubscription()->update(['canceled_at' => now()]), [], 'rejected', 'upgrade_charge_unapplied'],
        'assinatura em atraso' => [fn () => test()->travelTo(Carbon::parse('2026-12-03 12:00:00', 'UTC')), [], 'rejected', 'upgrade_charge_unapplied'],
        'assinatura com troca agendada' => [fn () => planChangeSubscription()->update([
            'scheduled_plan' => PlanCode::Profissional,
            'scheduled_interval' => BillingInterval::Monthly,
            'scheduled_change_at' => Carbon::parse('2026-12-01 12:00:00', 'UTC'),
        ]), [], 'rejected', 'upgrade_charge_unapplied'],
        'assinatura com upgrade pago já pedido ao gateway' => [fn () => planChangeSubscription()->update([
            'gateway_plan_change_price_id' => planChangePrice(PlanCode::Profissional, BillingInterval::Annual)->id,
            'gateway_plan_change_id' => 'subu_jaPedidaAntesDoPagamento01',
        ]), [], 'rejected', 'upgrade_charge_unapplied'],
        'cobrança descartada por um pedido posterior' => [function (): void {
            test()->travelTo(Carbon::parse('2026-11-14 12:00:00', 'UTC'));
            planChangeRequest('profissional', 'monthly')->assertCreated()->assertJsonPath('data.amount_cents', 2834);
        }, [], 'unmatched', 'upgrade_charge_unapplied'],
    ]);

    it('aplica o upgrade pago entre a cobrança do gateway e o fim local da assinatura com dias creditados, cobrando os dias até o fim local', function (): void {
        $this->travelTo(Carbon::parse('2026-12-20 12:00:00', 'UTC'));
        planChangeOwnerOf(planChangeClinic([
            'current_period_start' => Carbon::parse('2026-12-27 13:00:00', 'UTC'),
            'current_period_end' => Carbon::parse('2027-01-27 13:00:00', 'UTC'),
            'gateway_anchored_at' => Carbon::parse(PLAN_CHANGE_ANCHOR, 'UTC'),
        ]));
        BillingPayment::factory()->create([
            'clinic_subscription_id' => planChangeSubscription()->id,
            'amount_cents' => 12700,
            'paid_at' => Carbon::parse('2026-12-13 13:10:00', 'UTC'),
        ]);

        $charge = planChangeUpgradePaid($this->gateway);

        expect($charge->amount_cents)->toBe(6291)
            ->and($charge->fresh()->status)->toBe(CheckoutStatus::Paid)
            ->and(planChangeSubscription()->plan)->toBe(PlanCode::Profissional)
            ->and(planChangeRequests())->toHaveCount(1);
    });

    it('recusa a diferença aberta antes da cobrança do gateway e paga com ela vencida e ainda não processada, sem pedir a troca', function (): void {
        $this->travelTo(Carbon::parse('2026-12-12 12:00:00', 'UTC'));
        planChangeOwnerOf(planChangeCreditedClinic());
        planChangeRequest('profissional', 'monthly')->assertCreated();
        $charge = planChangePendingCharge();

        $this->travelTo(Carbon::parse('2026-12-14 12:00:00', 'UTC'));
        $this->gateway->payOneTimeCheckout($charge->gateway_checkout_id);

        planChangeChargeCompleted($charge->gateway_checkout_id)->assertOk()->assertJsonPath('status', 'rejected');

        expect(planChangeSubscription()->only(['plan', 'amount_cents']))->toBe(['plan' => PlanCode::Essencial, 'amount_cents' => 12700])
            ->and(planChangeRequests())->toBe([])
            ->and(planChangeAlerts(($this->log)()))->toBe(['upgrade_charge_unapplied']);
    });
});

describe('upgrade com diferença abaixo do mínimo', function (): void {
    it('agenda o upgrade para a próxima cobrança do gateway, antes do fim local com dias creditados, só o pede ao gateway na véspera dela e só aplica na renovação pelo preço novo', function (PlanCode $renewedAt, string $status, array $expected, array $alerts, array $notices): void {
        config(['billing.min_proration_cents' => 100000]);
        $this->travelTo(Carbon::parse('2026-12-01 12:00:00', 'UTC'));
        $clinic = planChangeClinic([
            'current_period_start' => Carbon::parse(PLAN_CHANGE_ANCHOR, 'UTC'),
            'current_period_end' => Carbon::parse('2026-12-27 13:00:00', 'UTC'),
            'gateway_anchored_at' => Carbon::parse(PLAN_CHANGE_ANCHOR, 'UTC'),
        ]);
        $owner = planChangeOwnerOf($clinic);
        $this->gateway->withSubscription(PLAN_CHANGE_ACTIVATION_CHECKOUT, PLAN_CHANGE_SUBSCRIPTION, ['amount' => 12700]);
        $scheduled = ['plan' => 'profissional', 'interval' => 'monthly', 'effective_at' => '2026-12-13T13:00:00.000000Z'];

        planChangeRequest('profissional', 'monthly')->assertOk()->assertExactJson(['data' => ['scheduled_change' => $scheduled, 'lost_modules' => []]]);
        planChangeRequest('profissional', 'monthly')->assertOk()->assertJsonPath('data.scheduled_change', $scheduled);
        $this->getJson('/api/v1/billing/subscription')->assertOk()->assertJsonPath('data.scheduled_change', $scheduled);
        $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.clinic.plan.scheduled_change', $scheduled);
        $this->artisan('billing:reconcile')->assertSuccessful();

        expect(planChangeSubscription()->plan)->toBe(PlanCode::Essencial)
            ->and(BillingCheckout::query()->withoutGlobalScopes()->exists())->toBeFalse()
            ->and(planChangeRequests())->toBe([]);

        $this->travelTo(Carbon::parse('2026-12-12 02:00:00', 'UTC'));
        $this->artisan('billing:reconcile')->assertSuccessful();
        $this->artisan('billing:reconcile')->assertSuccessful();

        expect(planChangeRequests())->toHaveCount(1)
            ->and(planChangeSubscription()->gateway_plan_change_id)->toStartWith('subu_');

        $this->travelTo(Carbon::parse('2026-12-13 13:20:00', 'UTC'));
        planChangeRenewalInGateway($this->gateway, planChangePrice($renewedAt, BillingInterval::Monthly));

        planChangeWebhook('provisorias/provisoria-subscription.renewed.json', fn (array $event): array => $event)
            ->assertOk()->assertJsonPath('status', $status);

        $subscription = planChangeSubscription();

        expect([
            'plan' => $subscription->plan,
            'scheduled_plan' => $subscription->scheduled_plan,
            'change_pending_at_gateway' => $subscription->gateway_plan_change_price_id !== null || $subscription->gateway_plan_change_id !== null,
        ])->toBe($expected)
            ->and(planChangeAlerts(($this->log)()))->toBe($alerts)
            ->and(Notification::sent($owner, SubscriptionPaymentConfirmedNotification::class)->map(fn (SubscriptionPaymentConfirmedNotification $notification): string => $notification->toMail()->subject)->all())->toBe($notices);
    })->with([
        'renovação cobrada pelo preço novo' => [PlanCode::Profissional, 'processed', ['plan' => PlanCode::Profissional, 'scheduled_plan' => null, 'change_pending_at_gateway' => false], [], ['Assinatura renovada no plano Profissional']],
        'renovação cobrada pelo preço antigo' => [PlanCode::Essencial, 'rejected', ['plan' => PlanCode::Essencial, 'scheduled_plan' => PlanCode::Profissional, 'change_pending_at_gateway' => true], ['payment_rejected'], []],
    ]);

    it('pede a troca ao gateway na hora quando o upgrade é agendado já dentro da véspera da cobrança', function (): void {
        $this->travelTo(Carbon::parse('2026-11-30 12:00:00', 'UTC'));
        planChangeOwnerOf(planChangeClinic());

        planChangeRequest('profissional', 'monthly')->assertOk()
            ->assertJsonPath('data.scheduled_change.effective_at', '2026-12-01T12:00:00.000000Z');

        expect(planChangeRequests())->toHaveCount(1)
            ->and(planChangeSubscription()->gateway_plan_change_id)->toStartWith('subu_');
    });

    it('desfaz o upgrade agendado até a véspera da cobrança e recusa desfazer depois que a véspera o registrou no gateway', function (): void {
        $this->travelTo(Carbon::parse('2026-11-29 12:00:00', 'UTC'));
        planChangeOwnerOf(planChangeClinic(founder: true));
        $this->gateway->withSubscription(PLAN_CHANGE_ACTIVATION_CHECKOUT, PLAN_CHANGE_SUBSCRIPTION, ['amount' => 6350]);

        planChangeRequest('profissional', 'monthly')->assertOk()->assertJsonPath('data.scheduled_change.plan', 'profissional');
        planChangeRequest('essencial', 'monthly')->assertOk()->assertExactJson(['data' => ['scheduled_change' => null, 'lost_modules' => []]]);

        expect(planChangeSubscription()->only(['scheduled_plan', 'gateway_plan_change_price_id']))->toBe(['scheduled_plan' => null, 'gateway_plan_change_price_id' => null])
            ->and(planChangeRequests())->toBe([]);

        planChangeRequest('profissional', 'monthly')->assertOk();
        $this->travelTo(Carbon::parse('2026-11-30 01:00:00', 'UTC'));
        $this->artisan('billing:reconcile')->assertSuccessful();

        planChangeRequest('essencial', 'monthly')->assertConflict()->assertJsonPath('code', 'RESOURCE_CONFLICT');

        expect(planChangeSubscription()->scheduled_plan)->toBe(PlanCode::Profissional)
            ->and(planChangeRequests())->toHaveCount(1);
    });

    it('renova pelo preço da troca pedida ao gateway mesmo que o catálogo venda outro hoje e volta a conferir o valor na reconciliação', function (): void {
        $profissional = planChangePrice(PlanCode::Profissional, BillingInterval::Monthly);
        $clinic = planChangeClinic([
            'billing_price_id' => $profissional->id,
            'amount_cents' => $profissional->amount_cents,
            'gateway_plan_change_price_id' => $profissional->id,
            'gateway_plan_change_id' => 'subu_jaPedidaNoPrecoAntigo0001',
        ], plan: PlanCode::Profissional);
        planChangeOwnerOf($clinic);
        $clinic->update(['founder_pricing' => true]);

        $this->travelTo(Carbon::parse('2026-12-01 12:20:00', 'UTC'));
        planChangeRenewalInGateway($this->gateway, $profissional);

        planChangeWebhook('provisorias/provisoria-subscription.renewed.json', fn (array $event): array => $event)
            ->assertOk()->assertJsonPath('status', 'processed');

        expect(planChangeSubscription()->only(['billing_price_id', 'amount_cents', 'gateway_plan_change_price_id', 'gateway_plan_change_id']))->toBe([
            'billing_price_id' => $profissional->id,
            'amount_cents' => 17700,
            'gateway_plan_change_price_id' => null,
            'gateway_plan_change_id' => null,
        ]);

        $this->gateway->withSubscription(PLAN_CHANGE_ACTIVATION_CHECKOUT, PLAN_CHANGE_SUBSCRIPTION, ['amount' => 14700]);
        $this->artisan('billing:reconcile')->assertSuccessful();

        expect(planChangeAlerts(($this->log)()))->toBe(['subscription_diverged']);
    });

    it('encadeia as cobranças do gateway desde a âncora do fim do mês, pede a troca na véspera do mês curto e aplica na renovação', function (bool $renewedBefore, string $scheduledOn, string $effectiveAt, string $tooEarly, string $eve, string $endAfter): void {
        config(['billing.min_proration_cents' => 100000]);
        $this->travelTo(Carbon::parse('2027-01-31 13:00:00', 'UTC'));
        $clinic = planChangeClinic([
            'current_period_start' => Carbon::parse('2027-01-31 13:00:00', 'UTC'),
            'current_period_end' => Carbon::parse('2027-02-28 13:00:00', 'UTC'),
        ]);
        planChangeOwnerOf($clinic);
        $essencial = planChangePrice(PlanCode::Essencial, BillingInterval::Monthly);
        BillingPayment::factory()->create([
            'clinic_subscription_id' => planChangeSubscription()->id,
            'billing_checkout_id' => BillingCheckout::factory()->forPrice($essencial)->create(['clinic_id' => $clinic->id, 'status' => CheckoutStatus::Paid])->id,
            'amount_cents' => 12700,
        ]);

        if ($renewedBefore) {
            $this->travelTo(Carbon::parse('2027-02-28 13:20:00', 'UTC'));
            planChangeRenewed($this->gateway, $essencial, 'bill_RENOVACAOfevereiro000001')->assertOk()->assertJsonPath('status', 'processed');
        }

        $this->travelTo(Carbon::parse($scheduledOn, 'UTC'));
        $this->gateway->withSubscription(PLAN_CHANGE_ACTIVATION_CHECKOUT, PLAN_CHANGE_SUBSCRIPTION, ['amount' => 12700]);

        planChangeRequest('profissional', 'monthly')->assertOk()->assertJsonPath('data.scheduled_change.effective_at', $effectiveAt);

        expect(planChangeSubscription()->current_period_end->toISOString())->toBe($effectiveAt);

        $this->travelTo(Carbon::parse($tooEarly, 'UTC'));
        $this->artisan('billing:reconcile')->assertSuccessful();

        expect(planChangeRequests())->toBe([]);

        $this->travelTo(Carbon::parse($eve, 'UTC'));
        $this->artisan('billing:reconcile')->assertSuccessful();

        expect(planChangeRequests())->toHaveCount(1);

        $this->travelTo(Carbon::parse($effectiveAt)->addMinutes(20));
        planChangeRenewed($this->gateway, planChangePrice(PlanCode::Profissional, BillingInterval::Monthly), 'bill_RENOVACAOcomAtroca0000001')
            ->assertOk()->assertJsonPath('status', 'processed');

        expect(planChangeSubscription()->plan)->toBe(PlanCode::Profissional)
            ->and(planChangeSubscription()->current_period_end->utc()->format('Y-m-d H:i:s'))->toBe($endAfter);
    })->with([
        'agendado em fevereiro' => [false, '2027-02-10 12:00:00', '2027-02-28T13:00:00.000000Z', '2027-02-26 04:05:00', '2027-02-27 04:05:00', '2027-03-28 13:00:00'],
        'agendado em março, depois da renovação de fevereiro' => [true, '2027-03-10 12:00:00', '2027-03-28T13:00:00.000000Z', '2027-03-26 04:05:00', '2027-03-27 04:05:00', '2027-04-28 13:00:00'],
    ]);

    it('aceita a renovação pelo preço antigo quando a troca agendada não chegou ao gateway e passa a troca para a cobrança seguinte', function (): void {
        config(['billing.min_proration_cents' => 100000]);
        $this->travelTo(Carbon::parse('2026-12-01 12:00:00', 'UTC'));
        planChangeOwnerOf(planChangeCreditedClinic());
        $this->gateway->withSubscription(PLAN_CHANGE_ACTIVATION_CHECKOUT, PLAN_CHANGE_SUBSCRIPTION, ['amount' => 12700]);
        $profissional = planChangePrice(PlanCode::Profissional, BillingInterval::Monthly);

        planChangeRequest('profissional', 'monthly')->assertOk()->assertJsonPath('data.scheduled_change.effective_at', '2026-12-13T13:00:00.000000Z');

        $this->gateway->failChangePlanWith(500);
        $this->travelTo(Carbon::parse('2026-12-12 04:05:00', 'UTC'));
        $this->artisan('billing:reconcile')->assertFailed();
        $this->gateway->failChangePlanWith(null);
        $attempts = count(planChangeRequests());

        $this->travelTo(Carbon::parse('2026-12-14 04:05:00', 'UTC'));
        $this->artisan('billing:reconcile')->assertSuccessful();

        expect(planChangeRequests())->toHaveCount($attempts)
            ->and(planChangeSubscription()->gateway_plan_change_id)->toBeNull();

        $this->travelTo(Carbon::parse('2026-12-15 13:10:00', 'UTC'));
        $logBeforeRenewal = strlen(($this->log)());
        planChangeRenewed($this->gateway, planChangePrice(PlanCode::Essencial, BillingInterval::Monthly), 'bill_RETENTATIVAdezembro000001')
            ->assertOk()->assertJsonPath('status', 'processed');

        $subscription = planChangeSubscription();

        expect($subscription->only(['plan', 'scheduled_plan', 'gateway_plan_change_price_id']))->toBe([
            'plan' => PlanCode::Essencial,
            'scheduled_plan' => PlanCode::Profissional,
            'gateway_plan_change_price_id' => $profissional->id,
        ])
            ->and($subscription->scheduled_change_at->toISOString())->toBe('2027-01-13T13:00:00.000000Z')
            ->and($subscription->current_period_end->toISOString())->toBe('2027-01-27T13:00:00.000000Z')
            ->and(planChangePostponements()->map(fn (Activity $activity): array => $activity->properties->only(['previous_effective_at', 'effective_at'])->all())->all())->toBe([
                ['previous_effective_at' => '2026-12-13T13:00:00.000000Z', 'effective_at' => '2027-01-13T13:00:00.000000Z'],
            ])
            ->and(planChangeAlerts(substr(($this->log)(), $logBeforeRenewal)))->toBe(['gateway_plan_change_failed']);

        $this->travelTo(Carbon::parse('2027-01-12 04:05:00', 'UTC'));
        $this->artisan('billing:reconcile')->assertSuccessful();

        expect(planChangeRequests())->toHaveCount($attempts + 1);

        $this->travelTo(Carbon::parse('2027-01-13 13:20:00', 'UTC'));
        planChangeRenewed($this->gateway, $profissional, 'bill_RENOVACAOjaneiro0000000001')->assertOk()->assertJsonPath('status', 'processed');

        expect(planChangeSubscription()->only(['plan', 'scheduled_plan']))->toBe(['plan' => PlanCode::Profissional, 'scheduled_plan' => null])
            ->and(planChangePostponements())->toHaveCount(1);
    });
});

it('troca a mensal pela anual paga na hora, credita os dias restantes e só cancela a mensal no gateway depois', function (string $plan, PlanCode $expectedPlan, int $amount, string $expectedEnd): void {
    Queue::fake([CancelReplacedSubscription::class]);
    $clinic = planChangeClinic([
        'scheduled_plan' => PlanCode::Profissional,
        'scheduled_interval' => BillingInterval::Monthly,
        'scheduled_change_at' => Carbon::parse('2026-12-01 12:00:00', 'UTC'),
    ]);
    planChangeOwnerOf($clinic);
    $this->gateway->withSubscription(PLAN_CHANGE_ACTIVATION_CHECKOUT, PLAN_CHANGE_SUBSCRIPTION, ['amount' => 12700]);

    planChangeRequest($plan, 'annual')->assertCreated()->assertJsonPath('data.amount_cents', $amount);

    $annual = BillingCheckout::query()->withoutGlobalScopes()->where('purpose', CheckoutPurpose::IntervalSwitch)->sole();
    $this->gateway->withSubscriptionCheckout($annual->gateway_checkout_id, [
        'amount' => $amount,
        'paidAmount' => $amount,
        'customerId' => $annual->gateway_customer_id,
        'items' => [['id' => planChangePrice($expectedPlan, BillingInterval::Annual)->gateway_product_id, 'quantity' => 1]],
    ]);
    $this->gateway->withSubscription($annual->gateway_checkout_id, PLAN_CHANGE_ANNUAL_SUBSCRIPTION, [
        'amount' => $amount,
        'customerId' => $annual->gateway_customer_id,
        'createdAt' => '2026-11-13T12:00:00.000Z',
    ]);

    expect(FakeAbacatePay::callPaths())->not->toContain('POST /subscriptions/cancel');

    planChangeWebhook('09-1-subscription.completed.json', function (array $event) use ($annual): array {
        $event['data']['checkout']['id'] = $annual->gateway_checkout_id;
        $event['data']['subscription']['id'] = PLAN_CHANGE_ANNUAL_SUBSCRIPTION;
        unset($event['data']['payment']);

        return $event;
    })->assertOk()->assertJsonPath('status', 'processed');

    $current = planChangeSubscription(PLAN_CHANGE_ANNUAL_SUBSCRIPTION);

    expect($current->only(['plan', 'interval', 'status', 'amount_cents', 'scheduled_plan']))->toBe([
        'plan' => $expectedPlan,
        'interval' => BillingInterval::Annual,
        'status' => SubscriptionStatus::Active,
        'amount_cents' => $amount,
        'scheduled_plan' => null,
    ])
        ->and($current->current_period_end->utc()->format('Y-m-d H:i'))->toBe($expectedEnd)
        ->and(planChangeSubscription()->status)->toBe(SubscriptionStatus::Ended)
        ->and($clinic->fresh()->access_status)->toBe(ClinicAccessStatus::Active)
        ->and($this->gateway->subscriptionStatus(PLAN_CHANGE_SUBSCRIPTION))->toBe('ACTIVE');

    Queue::pushed(CancelReplacedSubscription::class)->each(fn (CancelReplacedSubscription $job) => app()->call([$job, 'handle']));

    expect($this->gateway->subscriptionStatus(PLAN_CHANGE_SUBSCRIPTION))->toBe('CANCELLED')
        ->and($this->gateway->subscriptionStatus(PLAN_CHANGE_ANNUAL_SUBSCRIPTION))->toBe('ACTIVE');
})->with([
    'mesmo plano, dias creditados um por um' => ['essencial', PlanCode::Essencial, 127200, '2027-12-01 12:00'],
    'plano maior, dias creditados pelo valor' => ['profissional', PlanCode::Profissional, 177600, '2027-11-26 09:57'],
]);

it('recusa a troca que não é upgrade nem mensal para anual de uma assinatura paga em dia, sem chamar o gateway', function (Closure $clinic, string $plan, string $interval, int $status, ?string $field): void {
    planChangeOwnerOf($clinic());

    $response = planChangeRequest($plan, $interval)->assertStatus($status);

    if ($field !== null) {
        $response->assertJsonPath('code', 'VALIDATION_ERROR')->assertJsonStructure(['details' => [$field]]);
    } else {
        $response->assertJsonPath('code', 'RESOURCE_CONFLICT');
    }

    expect(FakeAbacatePay::calls())->toBe([])
        ->and(BillingCheckout::query()->withoutGlobalScopes()->exists())->toBeFalse();
})->with([
    'anual para mensal' => [fn () => planChangeClinic(['current_period_end' => Carbon::parse('2027-06-01 12:00:00', 'UTC')], interval: BillingInterval::Annual), 'profissional', 'monthly', 422, 'interval'],
    'mesmo plano e ciclo sem troca agendada' => [fn () => planChangeClinic(), 'essencial', 'monthly', 422, 'plan'],
    'clínica em teste, sem assinatura' => [fn () => Clinic::factory()->trial()->create(), 'profissional', 'monthly', 409, null],
    'assinatura cancelada' => [fn () => planChangeClinic(['canceled_at' => Carbon::parse('2026-11-10 12:00:00', 'UTC')]), 'profissional', 'monthly', 409, null],
    'assinatura em atraso' => [fn () => planChangeClinic(['current_period_start' => Carbon::parse('2026-10-10 12:00:00', 'UTC'), 'current_period_end' => Carbon::parse('2026-11-10 12:00:00', 'UTC')]), 'profissional', 'monthly', 409, null],
    'plano menor trocando o ciclo' => [fn () => planChangeClinic(plan: PlanCode::Profissional), 'essencial', 'annual', 422, 'interval'],
    'upgrade pago ainda não cobrado numa renovação' => [fn () => planChangeClinic([
        'gateway_plan_change_price_id' => fn () => planChangePrice(PlanCode::Profissional, BillingInterval::Annual)->id,
        'gateway_plan_change_id' => 'subu_upgradePagoAindaPendente01',
    ]), 'profissional', 'monthly', 409, null],
    'plano menor já cobrado, trocando o ciclo para o Profissional anual' => [fn () => planChangeChargedDowngrade('2026-11-20 13:00:00'), 'profissional', 'annual', 409, null],
]);

it('mantém o upgrade aplicado quando o gateway recusa a troca, alerta e a reconciliação pede de novo uma vez só', function (): void {
    $clinic = planChangeClinic();
    planChangeOwnerOf($clinic);
    $this->gateway->failChangePlanWith(500);

    planChangeUpgradePaid($this->gateway);

    expect(planChangeSubscription()->plan)->toBe(PlanCode::Profissional)
        ->and(planChangeSubscription()->gateway_plan_change_id)->toBeNull()
        ->and(planChangeAlerts(($this->log)()))->toContain('gateway_plan_change_failed');

    $this->gateway->failChangePlanWith(null);
    $this->gateway->withSubscription(PLAN_CHANGE_ACTIVATION_CHECKOUT, PLAN_CHANGE_SUBSCRIPTION, ['amount' => 12700]);
    $failedAttempts = count(planChangeRequests());

    $this->artisan('billing:reconcile')->assertSuccessful();
    $this->artisan('billing:reconcile')->assertSuccessful();
    app()->call([new RequestGatewayPlanChange(planChangeSubscription()->id), 'handle']);

    expect(count(planChangeRequests()))->toBe($failedAttempts + 1)
        ->and(planChangeSubscription()->gateway_plan_change_id)->toStartWith('subu_')
        ->and(planChangeAlerts(($this->log)()))->not->toContain('subscription_diverged');
});

it('estorna a diferença avulsa só no pagamento dela e o estorno sem checkout fica com o pagamento do período', function (bool $byCheckout, bool $chargeReversed): void {
    $clinic = planChangeClinic();
    planChangeOwnerOf($clinic);
    $periodPayment = BillingPayment::factory()->create([
        'clinic_subscription_id' => planChangeSubscription()->id,
        'gateway_checkout_id' => PLAN_CHANGE_ACTIVATION_CHECKOUT,
        'paid_at' => Carbon::parse('2026-11-01 12:00:00', 'UTC'),
    ]);
    $this->gateway->withSubscription(PLAN_CHANGE_ACTIVATION_CHECKOUT, PLAN_CHANGE_SUBSCRIPTION);
    $charge = planChangeUpgradePaid($this->gateway);
    $chargePayment = BillingPayment::query()->where('gateway_checkout_id', $charge->gateway_checkout_id)->sole();
    $before = count(Http::recorded());

    $this->artisan('billing:refund', ['document' => $clinic->document, ...($byCheckout ? ['--checkout' => $charge->gateway_checkout_id] : [])])->assertSuccessful();

    expect($chargePayment->fresh()->reversal !== null)->toBe($chargeReversed)
        ->and($periodPayment->fresh()->reversal !== null)->toBe(! $chargeReversed);

    if ($byCheckout) {
        expect(planChangeSubscription()->plan)->toBe(PlanCode::Profissional)
            ->and(planChangeSubscription()->current_period_end->utc()->format('Y-m-d H:i:s'))->toBe('2026-12-01 12:00:00')
            ->and($clinic->fresh()->access_status)->toBe(ClinicAccessStatus::Active)
            ->and(Http::recorded())->toHaveCount($before)
            ->and(planChangeAlerts(($this->log)()))->toContain('payment_reversed');
    }
})->with([
    'pelo checkout da diferença' => [true, true],
    'sem checkout' => [false, false],
]);

it('recusa o upgrade com a cobrança do gateway vencida e ainda não processada, sem chamar o gateway, e o agenda para a cobrança seguinte depois da retentativa paga', function (): void {
    $this->travelTo(Carbon::parse('2026-12-14 12:00:00', 'UTC'));
    planChangeOwnerOf(planChangeCreditedClinic());

    config(['billing.min_proration_cents' => 100000]);
    planChangeRequest('profissional', 'monthly')->assertConflict()->assertJsonPath('code', 'RESOURCE_CONFLICT');
    config(['billing.min_proration_cents' => 0]);
    planChangeRequest('profissional', 'monthly')->assertConflict()->assertJsonPath('code', 'RESOURCE_CONFLICT');

    expect(FakeAbacatePay::calls())->toBe([])
        ->and(planChangeSubscription()->scheduled_plan)->toBeNull();

    $this->travelTo(Carbon::parse('2026-12-15 13:10:00', 'UTC'));
    planChangeRenewed($this->gateway, planChangePrice(PlanCode::Essencial, BillingInterval::Monthly), 'bill_RETENTATIVAdezembro000001')
        ->assertOk()->assertJsonPath('status', 'processed');

    config(['billing.min_proration_cents' => 100000]);
    planChangeRequest('profissional', 'monthly')->assertOk()->assertJsonPath('data.scheduled_change.effective_at', '2027-01-13T13:00:00.000000Z');
});

describe('renovação recusada na cadeia de cobranças do gateway', function (): void {
    it('conta a renovação cobrada pelo valor errado e recusada como feita uma vez só, aceita o upgrade agendado para a cobrança seguinte e o pede na véspera dela', function (): void {
        config(['billing.min_proration_cents' => 100000]);
        planChangeOwnerOf(planChangeCreditedClinic());
        $this->travelTo(Carbon::parse('2026-12-13 13:20:00', 'UTC'));

        planChangeRenewalChargedAs($this->gateway, ['amount' => 24700, 'paidAmount' => 24700])->assertOk()->assertJsonPath('status', 'rejected');
        planChangeRenewalChargedAs($this->gateway, ['amount' => 24700, 'paidAmount' => 24700])->assertOk();

        expect(BillingRefusedRenewal::query()->withoutGlobalScopes()->pluck('gateway_checkout_id')->all())->toBe([PLAN_CHANGE_RENEWAL_CHECKOUT]);

        planChangeSubscription()->update(['current_period_end' => Carbon::parse('2027-01-27 13:00:00', 'UTC')]);
        planChangeRequest('profissional', 'monthly')->assertOk()->assertJsonPath('data.scheduled_change.effective_at', '2027-01-13T13:00:00.000000Z');

        $this->travelTo(Carbon::parse('2027-01-12 04:05:00', 'UTC'));
        $this->artisan('billing:reconcile')->assertSuccessful();

        expect(planChangeRequests())->toHaveCount(1);
    });

    it('não conta como cobrança feita a renovação que o gateway não dá como paga, e o upgrade segue recusado com a cobrança vencida', function (): void {
        planChangeOwnerOf(planChangeCreditedClinic());
        $this->travelTo(Carbon::parse('2026-12-13 13:20:00', 'UTC'));

        planChangeRenewalChargedAs($this->gateway, ['status' => 'EXPIRED'])->assertOk()->assertJsonPath('status', 'rejected');

        expect(BillingRefusedRenewal::query()->withoutGlobalScopes()->exists())->toBeFalse();

        config(['billing.min_proration_cents' => 100000]);
        planChangeRequest('profissional', 'monthly')->assertConflict()->assertJsonPath('code', 'RESOURCE_CONFLICT');
    });

    it('conta uma vez só a renovação recusada que depois é aceita', function (): void {
        planChangeOwnerOf(planChangeCreditedClinic());
        $this->travelTo(Carbon::parse('2026-12-13 13:20:00', 'UTC'));

        planChangeRenewalChargedAs($this->gateway, ['amount' => 24700, 'paidAmount' => 24700])->assertOk()->assertJsonPath('status', 'rejected');
        planChangeRenewalChargedAs($this->gateway, [])->assertOk()->assertJsonPath('status', 'processed');

        config(['billing.min_proration_cents' => 100000]);
        planChangeRequest('profissional', 'monthly')->assertOk()->assertJsonPath('data.scheduled_change.effective_at', '2027-01-13T13:00:00.000000Z');
    });
});

it('dá a cobrança do gateway sem aviso como encerrada só depois de passada a janela inteira de retentativas', function (string $now, int $status, ?string $effectiveAt): void {
    config(['billing.min_proration_cents' => 100000]);
    planChangeOwnerOf(planChangeCreditedClinic());
    $this->travelTo(Carbon::parse($now, 'UTC'));

    planChangeRequest('profissional', 'monthly')->assertStatus($status)->assertJsonPath('data.scheduled_change.effective_at', $effectiveAt);
})->with([
    'exatamente dez dias depois' => ['2026-12-23 13:00:00', 409, null],
    'dez dias e um minuto depois' => ['2026-12-23 13:01:00', 200, '2027-01-13T13:00:00.000000Z'],
]);

it('ancora a assinatura do gateway existente no pagamento da ativação e, sem pagamento, na criação dela', function (): void {
    $renewed = planChangeClinic(['created_at' => Carbon::parse('2026-10-01 09:00:00', 'UTC')]);
    $subscription = planChangeSubscription();
    $activation = BillingCheckout::factory()->forPrice(planChangePrice(PlanCode::Essencial, BillingInterval::Monthly))->create(['clinic_id' => $renewed->id, 'status' => CheckoutStatus::Paid]);
    BillingPayment::factory()->create(['clinic_subscription_id' => $subscription->id, 'paid_at' => Carbon::parse('2026-11-01 12:00:00', 'UTC')]);
    BillingPayment::factory()->create(['clinic_subscription_id' => $subscription->id, 'billing_checkout_id' => $activation->id, 'paid_at' => Carbon::parse('2026-10-01 09:00:07', 'UTC')]);
    $unpaid = ClinicSubscription::factory()->gateway()->create(['created_at' => Carbon::parse('2026-10-05 10:00:00', 'UTC')]);

    $migration = require database_path('migrations/2026_10_13_000006_add_plan_change_to_billing_tables.php');
    $migration->down();
    $migration->up();

    expect(planChangeSubscription()->gateway_anchored_at->utc()->format('Y-m-d H:i:s'))->toBe('2026-10-01 09:00:07')
        ->and($unpaid->fresh()->gateway_anchored_at->utc()->format('Y-m-d H:i:s'))->toBe('2026-10-05 10:00:00');
});

function planChangeProfissionalUntil(string $periodEnd): Clinic
{
    return planChangeClinic([
        'current_period_start' => Carbon::parse(PLAN_CHANGE_ANCHOR, 'UTC'),
        'current_period_end' => Carbon::parse($periodEnd, 'UTC'),
        'gateway_anchored_at' => Carbon::parse(PLAN_CHANGE_ANCHOR, 'UTC'),
    ], plan: PlanCode::Profissional);
}

describe('downgrade para o fim do período pago', function (): void {
    it('agenda a saída do premium para o fim local do período, sem chamar o gateway, com as análises entre os módulos que somem', function (string $plan, array $lostModules): void {
        planChangeOwnerOf(planChangeClinic(plan: PlanCode::Premium));

        planChangeRequest($plan, 'monthly')->assertOk()->assertExactJson(['data' => [
            'scheduled_change' => ['plan' => $plan, 'interval' => 'monthly', 'effective_at' => '2026-12-01T12:00:00.000000Z'],
            'lost_modules' => $lostModules,
        ]]);

        expect(FakeAbacatePay::calls())->toBe([])
            ->and(planChangeSubscription()->plan)->toBe(PlanCode::Premium);
    })->with([
        'para o profissional' => ['profissional', ['predictive_analytics']],
        'para o essencial' => ['essencial', ['financial', 'client_portal', 'predictive_analytics']],
    ]);

    it('agenda o plano menor para o fim local do período, lista os módulos que somem e deixa desfazer só até a véspera da cobrança', function (): void {
        $this->travelTo(Carbon::parse('2026-11-20 12:00:00', 'UTC'));
        planChangeOwnerOf(planChangeProfissionalUntil('2026-12-27 13:00:00'));
        $this->gateway->withSubscription(PLAN_CHANGE_ACTIVATION_CHECKOUT, PLAN_CHANGE_SUBSCRIPTION, ['amount' => 17700]);
        $scheduled = ['data' => [
            'scheduled_change' => ['plan' => 'essencial', 'interval' => 'monthly', 'effective_at' => '2026-12-27T13:00:00.000000Z'],
            'lost_modules' => ['financial', 'client_portal'],
        ]];

        planChangeRequest('essencial', 'monthly')->assertOk()->assertExactJson($scheduled);
        planChangeRequest('essencial', 'monthly')->assertOk()->assertExactJson($scheduled);

        expect(FakeAbacatePay::calls())->toBe([]);

        $this->deleteJson('/api/v1/billing/subscription/scheduled-change')->assertOk()
            ->assertJsonPath('data.plan', 'profissional')
            ->assertJsonPath('data.scheduled_change', null);
        $this->deleteJson('/api/v1/billing/subscription/scheduled-change')->assertConflict()->assertJsonPath('code', 'RESOURCE_CONFLICT');

        $this->travelTo(Carbon::parse('2026-11-21 12:00:00', 'UTC'));
        planChangeRequest('essencial', 'monthly')->assertOk();
        planChangeRequest('profissional', 'monthly')->assertOk()->assertExactJson(['data' => ['scheduled_change' => null, 'lost_modules' => []]]);
        planChangeRequest('essencial', 'monthly')->assertOk()->assertExactJson($scheduled);

        $this->travelTo(Carbon::parse('2026-12-12 04:05:00', 'UTC'));
        $this->artisan('billing:reconcile')->assertSuccessful();

        expect(planChangeRequests())->toBe([['id' => PLAN_CHANGE_SUBSCRIPTION, 'productId' => planChangePrice(PlanCode::Essencial, BillingInterval::Monthly)->gateway_product_id, 'quantity' => 1]]);

        $this->deleteJson('/api/v1/billing/subscription/scheduled-change')->assertConflict()->assertJsonPath('code', 'RESOURCE_CONFLICT');
        planChangeRequest('profissional', 'monthly')->assertConflict()->assertJsonPath('code', 'RESOURCE_CONFLICT');

        expect(planChangeSubscription()->only(['plan', 'scheduled_plan']))->toBe(['plan' => PlanCode::Profissional, 'scheduled_plan' => PlanCode::Essencial]);
    });

    it('cobra o plano menor na renovação do gateway sem tirar os módulos pagos até o fim local, aplica o plano menor na rotina depois dele e renova pelo menor', function (): void {
        config(['billing.enforce_modules' => true]);
        $this->travelTo(Carbon::parse('2026-11-20 12:00:00', 'UTC'));
        $clinic = planChangeProfissionalUntil('2026-12-27 13:00:00');
        $owner = planChangeOwnerOf($clinic);
        $this->gateway->withSubscription(PLAN_CHANGE_ACTIVATION_CHECKOUT, PLAN_CHANGE_SUBSCRIPTION, ['amount' => 17700]);
        $essencial = planChangePrice(PlanCode::Essencial, BillingInterval::Monthly);

        planChangeRequest('essencial', 'monthly')->assertOk();
        $this->travelTo(Carbon::parse('2026-12-12 04:05:00', 'UTC'));
        $this->artisan('billing:reconcile')->assertSuccessful();

        $this->travelTo(Carbon::parse('2026-12-13 13:05:00', 'UTC'));
        planChangeRenewed($this->gateway, $essencial, 'bill_RENOVACAOdezembro00000001')->assertOk()->assertJsonPath('status', 'processed');

        expect(planChangeSubscription()->only(['plan', 'billing_price_id', 'amount_cents']))->toBe(['plan' => PlanCode::Profissional, 'billing_price_id' => $essencial->id, 'amount_cents' => 12700])
            ->and(planChangeSubscription()->current_period_end->toISOString())->toBe('2027-01-27T13:00:00.000000Z');

        $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.clinic.plan.modules', ['financial', 'client_portal']);
        $this->deleteJson('/api/v1/billing/subscription/scheduled-change')->assertConflict()->assertJsonPath('code', 'RESOURCE_CONFLICT');

        $this->travelTo(Carbon::parse('2026-12-27 12:59:00', 'UTC'));
        $this->artisan('billing:process')->assertSuccessful();

        expect(planChangeSubscription()->plan)->toBe(PlanCode::Profissional)
            ->and($clinic->fresh()->financial_module_since)->toBeNull();
        Notification::assertSentTimes(SubscriptionDowngradedNotification::class, 0);

        $this->travelTo(Carbon::parse('2026-12-27 13:01:00', 'UTC'));
        $this->artisan('billing:process')->assertSuccessful();
        $this->artisan('billing:process')->assertSuccessful();

        Notification::assertSentToTimes($owner, SubscriptionDowngradedNotification::class, 1);
        Notification::assertSentTo($owner, SubscriptionDowngradedNotification::class, fn (SubscriptionDowngradedNotification $notification): bool => str_contains(clinicNoticeText($notification), 'passou do plano Profissional para o Essencial mensal')
            && str_contains(clinicNoticeText($notification), 'Os módulos Financeiro e Portal do cliente não fazem parte do plano novo')
            && str_contains(clinicNoticeText($notification), 'exporte o prontuário'));

        expect(planChangeSubscription()->only(['plan', 'scheduled_plan']))->toBe(['plan' => PlanCode::Essencial, 'scheduled_plan' => null])
            ->and($clinic->fresh()->financial_module_since?->toISOString())->toBe(now()->toISOString());

        $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.clinic.plan.modules', []);

        $this->travelTo(Carbon::parse('2027-01-13 13:05:00', 'UTC'));
        planChangeRenewed($this->gateway, $essencial, 'bill_RENOVACAOjaneiro0000000001')->assertOk()->assertJsonPath('status', 'processed');

        expect(planChangeSubscription()->plan)->toBe(PlanCode::Essencial)
            ->and(planChangeSubscription()->current_period_end->toISOString())->toBe('2027-02-27T13:00:00.000000Z')
            ->and(planChangeAlerts(($this->log)()))->toBe([]);
    });

    it('resolve o downgrade na renovação que chega depois do fim local conforme o gateway cobrou o plano menor ou o anterior', function (bool $registeredInGateway, string $renewedAt, PlanCode $chargedAt, array $expected, array $alerts): void {
        $this->travelTo(Carbon::parse('2026-11-20 12:00:00', 'UTC'));
        $clinic = planChangeProfissionalUntil('2026-12-13 13:00:00');
        planChangeOwnerOf($clinic);
        $this->gateway->withSubscription(PLAN_CHANGE_ACTIVATION_CHECKOUT, PLAN_CHANGE_SUBSCRIPTION, ['amount' => 17700]);

        planChangeRequest('essencial', 'monthly')->assertOk()->assertJsonPath('data.scheduled_change.effective_at', '2026-12-13T13:00:00.000000Z');

        if ($registeredInGateway) {
            $this->travelTo(Carbon::parse('2026-12-12 04:05:00', 'UTC'));
            $this->artisan('billing:reconcile')->assertSuccessful();
        }

        $this->travelTo(Carbon::parse($renewedAt, 'UTC'));
        $logBeforeRenewal = strlen(($this->log)());
        planChangeRenewed($this->gateway, planChangePrice($chargedAt, BillingInterval::Monthly), 'bill_RENOVACAOdezembro00000001')
            ->assertOk()->assertJsonPath('status', 'processed');

        $subscription = planChangeSubscription();

        expect([
            'plan' => $subscription->plan,
            'scheduled_plan' => $subscription->scheduled_plan,
            'scheduled_change_at' => $subscription->scheduled_change_at?->toISOString(),
            'current_period_end' => $subscription->current_period_end->toISOString(),
            'postponed' => planChangePostponements()->count(),
        ])->toBe($expected)
            ->and(planChangeAlerts(substr(($this->log)(), $logBeforeRenewal)))->toBe($alerts);
    })->with([
        'plano menor cobrado numa retentativa' => [true, '2026-12-17 13:00:00', PlanCode::Essencial, [
            'plan' => PlanCode::Essencial,
            'scheduled_plan' => null,
            'scheduled_change_at' => null,
            'current_period_end' => '2027-01-13T13:00:00.000000Z',
            'postponed' => 0,
        ], []],
        'troca que não chegou ao gateway, renovada pelo preço anterior' => [false, '2026-12-13 13:05:00', PlanCode::Profissional, [
            'plan' => PlanCode::Profissional,
            'scheduled_plan' => PlanCode::Essencial,
            'scheduled_change_at' => '2027-01-13T13:00:00.000000Z',
            'current_period_end' => '2027-01-13T13:00:00.000000Z',
            'postponed' => 1,
        ], ['gateway_plan_change_failed']],
    ]);

    it('aplica o plano menor pela rotina sem apagar as comissões nem as permissões financeiras da matriz, só recusando o módulo na rota', function (): void {
        config(['billing.enforce_modules' => true]);
        $clinic = planChangeChargedDowngrade('2026-12-27 13:00:00');
        $clinic->update(['uses_commission' => true]);
        $owner = planChangeOwnerOf($clinic);
        $professional = User::factory()->create(['clinic_id' => $clinic->id, 'is_active' => true]);
        $professional->assignRole('professional');
        $client = User::factory()->create(['clinic_id' => $clinic->id, 'is_active' => true]);
        $client->assignRole('client');
        $procedure = Procedure::factory()->create(['clinic_id' => $clinic->id]);
        Commission::factory()->count(2)->create([
            'clinic_id' => $clinic->id,
            'professional_id' => $professional->id,
            'procedure_id' => $procedure->id,
            'appointment_id' => fn (): string => Appointment::factory()->create(['clinic_id' => $clinic->id, 'client_id' => $client->id, 'professional_id' => $professional->id, 'procedure_id' => $procedure->id])->id,
        ]);
        Role::query()->where(['clinic_id' => $clinic->id, 'name' => 'receptionist'])->sole()->givePermissionTo('financial.view-reports');
        $commissions = planChangeCommissionsOf($clinic);
        $financialMatrix = planChangeFinancialMatrixOf($clinic);

        $this->travelTo(Carbon::parse('2026-12-27 12:59:00', 'UTC'));
        $this->getJson('/api/v1/financial/summary')->assertOk();

        $this->travelTo(Carbon::parse('2026-12-28 04:15:00', 'UTC'));
        $this->artisan('billing:process')->assertSuccessful();

        expect(planChangeSubscription()->plan)->toBe(PlanCode::Essencial);

        Passport::actingAs($owner);
        $this->getJson('/api/v1/financial/summary')->assertForbidden()->assertJsonPath('code', 'PLAN_UPGRADE_REQUIRED');

        expect($commissions)->toHaveCount(2)
            ->and(planChangeCommissionsOf($clinic))->toBe($commissions)
            ->and($financialMatrix)->toContain('owner:financial.view-reports', 'professional:financial.view-own-commissions', 'receptionist:financial.view-reports')
            ->and(planChangeFinancialMatrixOf($clinic))->toBe($financialMatrix);
    });
});

function planChangeCommissionsOf(Clinic $clinic): array
{
    return DB::table('commissions')->where('clinic_id', $clinic->id)->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();
}

function planChangeFinancialMatrixOf(Clinic $clinic): array
{
    return DB::table('role_has_permissions')
        ->join('roles', 'roles.id', '=', 'role_has_permissions.role_id')
        ->join('permissions', 'permissions.id', '=', 'role_has_permissions.permission_id')
        ->where('roles.clinic_id', $clinic->id)
        ->where('permissions.name', 'like', 'financial.%')
        ->orderBy('roles.name')->orderBy('permissions.name')
        ->get(['roles.name as role', 'permissions.name as permission'])
        ->map(fn (object $row): string => $row->role.':'.$row->permission)
        ->all();
}

it('não adia nem alerta a troca agendada ainda futura quando a reconciliação recupera uma renovação antiga sem webhook', function (): void {
    config(['billing.min_proration_cents' => 100000]);
    $this->travelTo(Carbon::parse('2026-12-24 12:00:00', 'UTC'));
    planChangeOwnerOf(planChangeCreditedClinic());

    planChangeRequest('profissional', 'monthly')->assertOk()->assertJsonPath('data.scheduled_change.effective_at', '2027-01-13T13:00:00.000000Z');

    $essencial = planChangePrice(PlanCode::Essencial, BillingInterval::Monthly);
    planChangeRenewalInGateway($this->gateway, $essencial);
    $this->gateway->withSubscriptionCheckout(PLAN_CHANGE_RENEWAL_CHECKOUT, [
        ...json_decode((string) file_get_contents(__DIR__.'/../../Support/abacatepay/provisorias/provisoria-renewal-checkout-get.json'), true)['data'],
        'amount' => $essencial->amount_cents,
        'paidAmount' => $essencial->amount_cents,
        'items' => [['id' => $essencial->gateway_product_id, 'quantity' => 1]],
        'createdAt' => '2026-12-13T13:00:00.000Z',
    ]);

    $this->travelTo(Carbon::parse('2026-12-28 04:05:00', 'UTC'));
    $this->artisan('billing:reconcile')->assertSuccessful();

    $subscription = planChangeSubscription();

    expect($subscription->current_period_end->toISOString())->toBe('2027-01-27T13:00:00.000000Z')
        ->and($subscription->scheduled_change_at?->toISOString())->toBe('2027-01-13T13:00:00.000000Z')
        ->and(planChangePostponements())->toHaveCount(0)
        ->and(planChangeAlerts(($this->log)()))->toBe([]);
});

it('vale o plano menor já cobrado a partir do fim local, sem esperar a rotina, na leitura, no módulo financeiro e na comissão', function (): void {
    config(['billing.enforce_modules' => true]);
    $clinic = planChangeChargedDowngrade('2026-12-27 13:00:00');
    $clinic->update(['uses_commission' => true]);
    $owner = planChangeOwnerOf($clinic);
    $entitlements = app(EntitlementService::class);

    $this->travelTo(Carbon::parse('2026-12-27 12:59:00', 'UTC'));

    $this->getJson('/api/v1/me')->assertOk()
        ->assertJsonPath('data.clinic.plan.code', 'profissional')
        ->assertJsonPath('data.clinic.plan.scheduled_change.effective_at', '2026-12-27T13:00:00.000000Z');
    $this->getJson('/api/v1/financial/summary')->assertOk();

    expect($entitlements->hasModule($clinic->fresh(), PlanModule::Financial))->toBeTrue();

    $this->travelTo(Carbon::parse('2026-12-27 13:01:00', 'UTC'));

    expect($entitlements->hasModule($clinic->fresh(), PlanModule::Financial))->toBeFalse();

    $this->getJson('/api/v1/me')->assertOk()
        ->assertJsonPath('data.clinic.plan.code', 'essencial')
        ->assertJsonPath('data.clinic.plan.modules', [])
        ->assertJsonPath('data.clinic.plan.scheduled_change', null);
    $this->getJson('/api/v1/billing/subscription')->assertOk()
        ->assertJsonPath('data.plan', 'essencial')
        ->assertJsonPath('data.scheduled_change', null);
    $this->getJson('/api/v1/financial/summary')->assertForbidden()->assertJsonPath('code', 'PLAN_UPGRADE_REQUIRED');

    $professional = User::factory()->create(['clinic_id' => $clinic->id, 'is_active' => true]);
    $professional->assignRole('professional');
    $client = User::factory()->create(['clinic_id' => $clinic->id, 'is_active' => true]);
    $client->assignRole('client');
    $startsAt = Carbon::parse('2026-12-27 13:00:30', 'UTC');
    $appointment = Appointment::factory()->create([
        'clinic_id' => $clinic->id,
        'client_id' => $client->id,
        'professional_id' => $professional->id,
        'procedure_id' => Procedure::factory()->create(['clinic_id' => $clinic->id, 'commission_type' => 'percentage', 'commission_value' => 10.00])->id,
        'status' => AppointmentStatus::InProgress,
        'price' => 200.00,
        'starts_at' => $startsAt,
        'ends_at' => $startsAt->copy()->addHour(),
    ]);
    $record = ClinicalRecord::factory()->create([
        'clinic_id' => $clinic->id,
        'appointment_id' => $appointment->id,
        'client_id' => $client->id,
        'professional_id' => $professional->id,
    ]);
    Passport::actingAs($professional);

    $this->postJson("/api/v1/records/{$record->id}/finalize")->assertOk();

    expect(Commission::query()->withoutGlobalScopes()->where('appointment_id', $appointment->id)->exists())->toBeFalse()
        ->and(planChangeSubscription()->plan)->toBe(PlanCode::Profissional);

    $this->travelTo(Carbon::parse('2026-12-28 04:15:00', 'UTC'));
    $this->artisan('billing:process')->assertSuccessful();

    expect(planChangeSubscription()->only(['plan', 'scheduled_plan']))->toBe(['plan' => PlanCode::Essencial, 'scheduled_plan' => null])
        ->and($clinic->fresh()->financial_module_since?->toISOString())->toBe(now()->toISOString())
        ->and(Activity::query()->where('log_name', 'billing')->where('description', 'scheduled_plan_change_applied')->count())->toBe(1);

    Passport::actingAs($owner);
    $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.clinic.plan.code', 'essencial');
});

function planChangeApplications(): Collection
{
    return Activity::query()->where('log_name', 'billing')->where('description', 'scheduled_plan_change_applied')->orderBy('id')->get();
}

it('recusa o upgrade sobre o plano menor já cobrado até o fim local e, depois dele e antes da rotina, grava o plano menor e cobra a diferença a partir dele', function (): void {
    $clinic = planChangeChargedDowngrade('2026-12-27 13:00:00');
    planChangeOwnerOf($clinic);

    $this->travelTo(Carbon::parse('2026-12-27 12:59:00', 'UTC'));
    planChangeRequest('profissional', 'monthly')->assertConflict()
        ->assertJsonPath('code', 'RESOURCE_CONFLICT')
        ->assertJsonPath('message', 'A troca de plano agendada já foi cobrada na renovação e vale a partir do fim do período pago. Peça outra troca depois que ela valer.');

    expect(FakeAbacatePay::calls())->toBe([])
        ->and(planChangeSubscription()->scheduled_plan)->toBe(PlanCode::Essencial);

    $this->travelTo(Carbon::parse('2026-12-27 13:01:00', 'UTC'));
    planChangeRequest('profissional', 'monthly')->assertCreated()->assertJsonPath('data.amount_cents', 5000);

    expect(array_values(array_filter(FakeAbacatePay::calls(), fn (array $call): bool => $call[1] === '/checkouts/create')))->toHaveCount(1)
        ->and(planChangePendingCharge()->amount_cents)->toBe(5000)
        ->and(planChangeSubscription()->only(['plan', 'scheduled_plan']))->toBe(['plan' => PlanCode::Essencial, 'scheduled_plan' => null])
        ->and(planChangeApplications())->toHaveCount(1)
        ->and($clinic->fresh()->financial_module_since?->toISOString())->toBe(now()->toISOString());
});

it('julga a troca pelo plano menor que a rotina gravou entre a leitura da assinatura e o lock', function (): void {
    planChangeOwnerOf(planChangeChargedDowngrade('2026-12-27 13:00:00'));
    $this->gateway->withSubscription(PLAN_CHANGE_ACTIVATION_CHECKOUT, PLAN_CHANGE_SUBSCRIPTION, ['amount' => 12700]);
    $dependencies = array_map(
        fn (ReflectionParameter $parameter): object => app($parameter->getType()->getName()),
        (new ReflectionMethod(ScheduledPlanChangeService::class, '__construct'))->getParameters(),
    );
    app()->instance(ScheduledPlanChangeService::class, new class(...$dependencies) extends ScheduledPlanChangeService
    {
        // A rotina grava o plano menor logo antes de quem pediu a troca travar a clínica, e o pedido não encontra nada a gravar; não reproduz dois processos concorrendo.
        public function applyDue(Clinic $clinic, ClinicSubscription $subscription): ?ClinicSubscription
        {
            parent::applyDue($clinic, $subscription);

            return null;
        }
    });
    $this->travelTo(Carbon::parse('2026-12-27 13:01:00', 'UTC'));

    planChangeRequest('profissional', 'monthly')->assertCreated()->assertJsonPath('data.amount_cents', 5000);

    expect(planChangeSubscription()->only(['plan', 'scheduled_plan']))->toBe(['plan' => PlanCode::Essencial, 'scheduled_plan' => null])
        ->and(planChangeApplications())->toHaveCount(1);
});

it('julga contra o plano menor já cobrado, depois do fim local e antes da rotina, a troca, o desfazer e o cancelamento, gravando o plano menor antes', function (Closure $request, Closure $assert): void {
    planChangeOwnerOf(planChangeChargedDowngrade('2026-12-27 13:00:00'));
    $this->gateway->withSubscription(PLAN_CHANGE_ACTIVATION_CHECKOUT, PLAN_CHANGE_SUBSCRIPTION, ['amount' => 12700]);
    $this->travelTo(Carbon::parse('2026-12-27 13:01:00', 'UTC'));

    $assert($request());

    expect(planChangeSubscription()->only(['plan', 'scheduled_plan']))->toBe(['plan' => PlanCode::Essencial, 'scheduled_plan' => null])
        ->and(planChangeApplications())->toHaveCount(1);
})->with([
    'pedir o plano e o ciclo que já valem' => [
        fn () => planChangeRequest('essencial', 'monthly'),
        fn (TestResponse $response) => $response->assertUnprocessable()->assertJsonPath('code', 'VALIDATION_ERROR')->assertJsonStructure(['details' => ['plan']]),
    ],
    'desfazer a troca agendada' => [
        fn () => test()->deleteJson('/api/v1/billing/subscription/scheduled-change'),
        fn (TestResponse $response) => $response->assertConflict()->assertJsonPath('message', 'A assinatura não tem troca de plano agendada.'),
    ],
    'trocar o ciclo do plano que vale para o anual' => [
        fn () => planChangeRequest('essencial', 'annual'),
        function (TestResponse $response): void {
            $response->assertCreated()->assertJsonPath('data.amount_cents', 127200);

            expect(BillingCheckout::query()->withoutGlobalScopes()->where('purpose', CheckoutPurpose::IntervalSwitch)->where('status', CheckoutStatus::Pending)->sole()->amount_cents)->toBe(127200);
        },
    ],
    'cancelar a assinatura' => [
        fn () => test()->postJson('/api/v1/billing/subscription/cancel', ['reason' => 'other']),
        function (TestResponse $response): void {
            $response->assertOk()->assertJsonPath('data.plan', 'essencial')->assertJsonPath('data.scheduled_change', null);

            $trail = Activity::query()->where('log_name', 'billing')->whereIn('description', ['scheduled_plan_change_applied', 'cancellation_requested'])->orderBy('id')->get();

            expect($trail->pluck('description')->all())->toBe(['scheduled_plan_change_applied', 'cancellation_requested'])
                ->and($trail->last()->properties->toArray())->toHaveKey('undone_plan', null);
        },
    ],
]);

it('mantém o plano maior pago com crédito por meses nas renovações que já cobram o plano menor, troca a leitura no fim local e a rotina grava o menor depois dele', function (): void {
    $this->travelTo(Carbon::parse('2026-12-20 12:00:00', 'UTC'));
    $clinic = planChangeClinic([
        'current_period_start' => Carbon::parse('2026-12-13 13:00:00', 'UTC'),
        'current_period_end' => Carbon::parse('2027-12-14 13:00:00', 'UTC'),
        'gateway_anchored_at' => Carbon::parse('2026-12-13 13:00:00', 'UTC'),
    ], plan: PlanCode::Profissional);
    planChangeOwnerOf($clinic);
    $this->gateway->withSubscription(PLAN_CHANGE_ACTIVATION_CHECKOUT, PLAN_CHANGE_SUBSCRIPTION, ['amount' => 17700]);
    $essencial = planChangePrice(PlanCode::Essencial, BillingInterval::Monthly);

    planChangeRequest('essencial', 'monthly')->assertOk()->assertJsonPath('data.scheduled_change.effective_at', '2027-12-14T13:00:00.000000Z');

    $this->travelTo(Carbon::parse('2027-01-12 04:05:00', 'UTC'));
    $this->artisan('billing:reconcile')->assertSuccessful();

    expect(planChangeRequests())->toHaveCount(1);

    foreach (['2027-01-13' => '2028-01-14', '2027-02-13' => '2028-02-14', '2027-03-13' => '2028-03-14'] as $chargedOn => $periodEnd) {
        $this->travelTo(Carbon::parse("{$chargedOn} 13:05:00", 'UTC'));
        planChangeRenewed($this->gateway, $essencial, 'bill_RENOVACAO'.str_replace('-', '', $chargedOn).'000000')->assertOk()->assertJsonPath('status', 'processed');

        $subscription = planChangeSubscription();

        expect([
            'plan' => $subscription->plan,
            'scheduled_change_at' => $subscription->scheduled_change_at?->toISOString(),
            'current_period_end' => $subscription->current_period_end->toISOString(),
        ])->toBe([
            'plan' => PlanCode::Profissional,
            'scheduled_change_at' => '2027-12-14T13:00:00.000000Z',
            'current_period_end' => "{$periodEnd}T13:00:00.000000Z",
        ]);
    }

    expect(planChangeApplications())->toHaveCount(0)
        ->and(planChangePostponements())->toHaveCount(0)
        ->and(planChangeAlerts(($this->log)()))->toBe([]);

    $this->getJson('/api/v1/me')->assertOk()
        ->assertJsonPath('data.clinic.plan.code', 'profissional')
        ->assertJsonPath('data.clinic.plan.scheduled_change.effective_at', '2027-12-14T13:00:00.000000Z');

    $this->travelTo(Carbon::parse('2027-12-14 12:59:00', 'UTC'));
    $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.clinic.plan.code', 'profissional');

    $this->travelTo(Carbon::parse('2027-12-14 13:01:00', 'UTC'));
    $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.clinic.plan.code', 'essencial');

    $this->travelTo(Carbon::parse('2027-12-15 04:15:00', 'UTC'));
    $this->artisan('billing:process')->assertSuccessful();

    expect(planChangeSubscription()->only(['plan', 'scheduled_plan']))->toBe(['plan' => PlanCode::Essencial, 'scheduled_plan' => null])
        ->and(planChangeApplications())->toHaveCount(1);
});
