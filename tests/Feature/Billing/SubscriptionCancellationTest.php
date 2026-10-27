<?php

declare(strict_types=1);

use App\Enums\BillingInterval;
use App\Enums\CancellationReason;
use App\Enums\CheckoutStatus;
use App\Enums\PlanCode;
use App\Models\BillingCheckout;
use App\Models\BillingPayment;
use App\Models\BillingPrice;
use App\Models\Clinic;
use App\Models\ClinicSubscription;
use App\Models\User;
use App\Notifications\SubscriptionCancellationScheduledNotification;
use Database\Seeders\BillingPriceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\FakeAbacatePay;

uses(RefreshDatabase::class);

const CANCELLATION_SUBSCRIPTION = 'subs_CG3AfeTHwpng5X6mGjhjRM3Q';

const CANCELLATION_ACTIVATION_CHECKOUT = 'bill_3nd6qP0D6W1XT4S3pMWC2MeG';

const CANCELLATION_CUSTOMER = 'cust_erkEkjRmQhsrcYsnaGLAN5bT';

beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2026-11-20 12:00:00', 'UTC'));
    Notification::fake();
    $this->gateway = FakeAbacatePay::install();
    $this->seed(BillingPriceSeeder::class);

    BillingPrice::query()->each(fn (BillingPrice $price) => $price->update([
        'gateway_product_id' => $this->gateway->withProduct(
            $price->external_id,
            $price->amount_cents,
            $price->interval === BillingInterval::Monthly ? 'MONTHLY' : 'ANNUALLY',
        ),
    ]));

    $this->gateway->withSubscription(CANCELLATION_ACTIVATION_CHECKOUT, CANCELLATION_SUBSCRIPTION);
});

function cancellationPrice(PlanCode $plan): BillingPrice
{
    return BillingPrice::query()->where(['plan' => $plan, 'interval' => BillingInterval::Monthly, 'founder' => false, 'active' => true])->sole();
}

function cancellationClinic(PlanCode $plan = PlanCode::Essencial, string $periodEnd = '2026-12-13 13:00:00', array $subscription = []): Clinic
{
    $clinic = Clinic::factory()->create();
    $price = cancellationPrice($plan);

    ClinicSubscription::factory()->gateway()->create([
        'clinic_id' => $clinic->id,
        'plan' => $plan,
        'billing_price_id' => $price->id,
        'amount_cents' => $price->amount_cents,
        'gateway_subscription_id' => CANCELLATION_SUBSCRIPTION,
        'gateway_customer_id' => CANCELLATION_CUSTOMER,
        'current_period_start' => Carbon::parse('2026-11-13 13:00:00', 'UTC'),
        'current_period_end' => Carbon::parse($periodEnd, 'UTC'),
        'gateway_anchored_at' => Carbon::parse('2026-11-13 13:00:00', 'UTC'),
        ...$subscription,
    ]);

    return $clinic;
}

function cancellationOwnerOf(Clinic $clinic): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $owner = User::factory()->create(['clinic_id' => $clinic->id, 'is_active' => true]);
    $owner->assignRole('owner');
    Passport::actingAs($owner);

    return $owner;
}

function cancellationRequest(array $body): TestResponse
{
    return test()->postJson('/api/v1/billing/subscription/cancel', $body);
}

function cancellationSubscription(): ClinicSubscription
{
    return ClinicSubscription::query()->withoutGlobalScopes()->where('gateway_subscription_id', CANCELLATION_SUBSCRIPTION)->sole();
}

function cancellationsRequested(): int
{
    return Activity::query()->where('log_name', 'billing')->where('description', 'cancellation_requested')->count();
}

it('cancela no gateway na hora, registra quem pediu, o motivo e o comentário, descarta o checkout pendente e mantém o acesso até o fim do período pago', function (?string $comment, ?string $stored): void {
    $owner = cancellationOwnerOf(cancellationClinic());
    $this->postJson('/api/v1/billing/subscription/change', ['plan' => 'essencial', 'interval' => 'annual'])->assertCreated();

    cancellationRequest(['reason' => 'switching_provider', 'comment' => $comment])->assertOk()
        ->assertJsonPath('data.status', 'active')
        ->assertJsonPath('data.cancel_at_period_end', true)
        ->assertJsonPath('data.current_period_end', '2026-12-13T13:00:00.000000Z')
        ->assertJsonPath('data.pending_checkout', null);

    $subscription = cancellationSubscription();

    expect($subscription->canceled_at?->toISOString())->toBe(now()->toISOString())
        ->and($subscription->canceled_by_user_id)->toBe($owner->id)
        ->and($subscription->cancellation_reason)->toBe(CancellationReason::SwitchingProvider)
        ->and($subscription->cancellation_comment)->toBe($stored)
        ->and($this->gateway->subscriptionStatus(CANCELLATION_SUBSCRIPTION))->toBe('CANCELLED')
        ->and(BillingCheckout::query()->withoutGlobalScopes()->where('status', CheckoutStatus::Pending)->exists())->toBeFalse()
        ->and(cancellationsRequested())->toBe(1);

    cancellationRequest(['reason' => 'other'])->assertConflict()->assertJsonPath('code', 'RESOURCE_CONFLICT');

    Notification::assertSentToTimes($owner, SubscriptionCancellationScheduledNotification::class, 1);
    Notification::assertSentTo($owner, SubscriptionCancellationScheduledNotification::class, fn (SubscriptionCancellationScheduledNotification $notification): bool => str_contains(clinicNoticeText($notification), 'O acesso completo segue até 13/12/2026')
        && str_contains(clinicNoticeText($notification), 'Em 12/01/2027, o acesso é bloqueado'));

    $this->travelTo(Carbon::parse('2026-12-13 12:59:00', 'UTC'));
    $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.clinic.access.status', 'active');

    $this->travelTo(Carbon::parse('2026-12-13 13:01:00', 'UTC'));
    $this->getJson('/api/v1/me')->assertOk()
        ->assertJsonPath('data.clinic.access.status', 'canceled')
        ->assertJsonPath('data.clinic.access.grace_ends_at', null);
})->with([
    'comentário só de espaços' => ['   ', null],
    'comentário escrito' => ['Vou testar outro sistema.', 'Vou testar outro sistema.'],
]);

it('recusa motivo ausente ou fora da lista e comentário longo demais, sem cancelar nada', function (array $body, string $field): void {
    cancellationOwnerOf(cancellationClinic());

    cancellationRequest($body)->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['details' => [$field]]);

    expect(cancellationSubscription()->canceled_at)->toBeNull()
        ->and(FakeAbacatePay::calls())->toBe([]);
})->with([
    'sem motivo' => [['comment' => 'Caro demais.'], 'reason'],
    'motivo fora da lista' => [['reason' => 'price'], 'reason'],
    'comentário com mais de 1000 caracteres' => [['reason' => 'other', 'comment' => Str::repeat('a', 1001)], 'comment'],
]);

it('recusa o cancelamento sem gravar nada quando não há assinatura paga ou o gateway está fora', function (Closure $setup, int $status, string $code): void {
    $setup($this->gateway);
    $before = ClinicSubscription::query()->withoutGlobalScopes()->get()->toArray();

    cancellationRequest(['reason' => 'too_expensive'])->assertStatus($status)->assertJsonPath('code', $code);

    expect(ClinicSubscription::query()->withoutGlobalScopes()->get()->toArray())->toBe($before)
        ->and(cancellationsRequested())->toBe(0);
})->with([
    'clínica em teste' => [fn () => cancellationOwnerOf(Clinic::factory()->trial()->create()), 409, 'RESOURCE_CONFLICT'],
    'assinatura manual' => [fn () => cancellationOwnerOf(Clinic::factory()->subscribed(PlanCode::Profissional)->create()), 409, 'RESOURCE_CONFLICT'],
    'gateway fora, com downgrade agendado' => [function (FakeAbacatePay $gateway): void {
        cancellationOwnerOf(cancellationClinic(PlanCode::Profissional, subscription: [
            'scheduled_plan' => PlanCode::Essencial,
            'scheduled_interval' => BillingInterval::Monthly,
            'scheduled_change_at' => Carbon::parse('2026-12-13 13:00:00', 'UTC'),
            'gateway_plan_change_price_id' => cancellationPrice(PlanCode::Essencial)->id,
        ]));
        $gateway->failWith(500);
    }, 503, 'SERVICE_UNAVAILABLE'],
]);

it('descarta com o cancelamento a troca para o plano menor ainda não cobrada e mantém a que a renovação já cobrou', function (bool $charged, ?array $expected): void {
    cancellationOwnerOf(cancellationClinic(PlanCode::Profissional, '2027-01-27 13:00:00', [
        'current_period_start' => Carbon::parse('2026-12-27 13:00:00', 'UTC'),
        'billing_price_id' => $charged ? cancellationPrice(PlanCode::Essencial)->id : cancellationPrice(PlanCode::Profissional)->id,
        'scheduled_plan' => PlanCode::Essencial,
        'scheduled_interval' => BillingInterval::Monthly,
        'scheduled_change_at' => Carbon::parse('2026-12-27 13:00:00', 'UTC'),
        'gateway_plan_change_price_id' => $charged ? null : cancellationPrice(PlanCode::Essencial)->id,
    ]));

    cancellationRequest(['reason' => 'not_using'])->assertOk()->assertJsonPath('data.scheduled_change', $expected);

    expect(cancellationSubscription()->scheduled_plan)->toBe($charged ? PlanCode::Essencial : null);
})->with([
    'ainda não cobrada' => [false, null],
    'já cobrada na renovação' => [true, ['plan' => 'essencial', 'interval' => 'monthly', 'effective_at' => '2026-12-27T13:00:00.000000Z']],
]);

it('mantém na régua do atraso, com a tolerância, a clínica que cancela depois do fim do período sem pagamento', function (): void {
    $this->travelTo(Carbon::parse('2026-12-15 12:00:00', 'UTC'));
    cancellationOwnerOf(cancellationClinic());

    cancellationRequest(['reason' => 'closing_business'])->assertOk();

    expect($this->gateway->subscriptionStatus(CANCELLATION_SUBSCRIPTION))->toBe('CANCELLED');

    $this->getJson('/api/v1/me')->assertOk()
        ->assertJsonPath('data.clinic.access.status', 'past_due')
        ->assertJsonPath('data.clinic.access.grace_ends_at', '2026-12-20T13:00:00.000000Z');
});

function cancellationChargedDowngradeClinic(): Clinic
{
    return cancellationClinic(PlanCode::Profissional, '2027-01-27 13:00:00', [
        'current_period_start' => Carbon::parse('2026-12-27 13:00:00', 'UTC'),
        'billing_price_id' => cancellationPrice(PlanCode::Essencial)->id,
        'amount_cents' => cancellationPrice(PlanCode::Essencial)->amount_cents,
        'scheduled_plan' => PlanCode::Essencial,
        'scheduled_interval' => BillingInterval::Monthly,
        'scheduled_change_at' => Carbon::parse('2026-12-27 13:00:00', 'UTC'),
        'gateway_plan_change_price_id' => null,
    ]);
}

function cancellationReactivationPaid(FakeAbacatePay $gateway, PlanCode $plan): TestResponse
{
    $checkout = BillingCheckout::query()->withoutGlobalScopes()->where('status', CheckoutStatus::Pending)->sole();
    $price = cancellationPrice($plan);
    $subscriptionId = 'subs_REATIVADAdepoisDoCancel01';
    $gateway->withSubscriptionCheckout($checkout->gateway_checkout_id, [
        'customerId' => $checkout->gateway_customer_id,
        'amount' => $price->amount_cents,
        'paidAmount' => $price->amount_cents,
        'items' => [['id' => $price->gateway_product_id, 'quantity' => 1]],
    ]);
    $gateway->withSubscription($checkout->gateway_checkout_id, $subscriptionId, [
        'customerId' => $checkout->gateway_customer_id,
        'amount' => $price->amount_cents,
        'createdAt' => now()->toISOString(),
    ]);

    $event = json_decode((string) file_get_contents(__DIR__.'/../../Support/abacatepay/09-1-subscription.completed.json'), true, flags: JSON_THROW_ON_ERROR);
    $event['id'] = 'log_reativacaoDepoisDoCancel01';
    $event['data']['checkout']['id'] = $checkout->gateway_checkout_id;
    $event['data']['subscription']['id'] = $subscriptionId;
    $body = json_encode($event, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $signature = base64_encode(hash_hmac('sha256', $body, (string) config('services.abacatepay.webhook_public_key'), true));

    return test()->call('POST', '/api/webhooks/abacatepay?webhookSecret='.urlencode((string) config('services.abacatepay.webhook_secret')), [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_WEBHOOK_SIGNATURE' => $signature,
    ], $body);
}

it('reativa depois de cancelar com o plano menor já cobrado creditando cada trecho pago pelo preço do plano em que foi pago', function (string $reactivatedAt, PlanCode $plan, int $creditedSeconds, string $financialModuleSince): void {
    config(['billing.enforce_modules' => true, 'services.abacatepay.webhook_secret' => 'segredo-do-webhook-da-reativacao']);
    $clinic = cancellationChargedDowngradeClinic();
    cancellationOwnerOf($clinic);
    $this->travelTo(Carbon::parse('2026-12-17 12:00:00', 'UTC'));
    cancellationRequest(['reason' => 'other'])->assertOk();

    $this->travelTo(Carbon::parse($reactivatedAt, 'UTC'));
    $this->postJson('/api/v1/billing/checkout', ['plan' => $plan->value, 'interval' => 'monthly'])->assertCreated();
    cancellationReactivationPaid($this->gateway, $plan)->assertOk()->assertJsonPath('status', 'processed');

    $activation = Activity::query()->where('log_name', 'billing')->where('description', 'subscription_activated')->sole();
    $reactivated = ClinicSubscription::query()->withoutGlobalScopes()->where('gateway_subscription_id', 'subs_REATIVADAdepoisDoCancel01')->sole();

    expect($activation->properties['credited_seconds'])->toBe($creditedSeconds)
        ->and($reactivated->current_period_end->toISOString())->toBe(now()->addMonthNoOverflow()->addSeconds($creditedSeconds)->toISOString())
        ->and($clinic->fresh()->financial_module_since?->toISOString())->toBe(Carbon::parse($financialModuleSince, 'UTC')->toISOString());
})->with([
    'no Profissional antes do fim local: 10 dias como estão e 31 de Essencial convertidos' => ['2026-12-17 13:00:00', PlanCode::Profissional, 2785789, '2026-11-20 12:00:00'],
    'no Essencial antes do fim local: 10 dias de Profissional convertidos e 31 como estão' => ['2026-12-17 13:00:00', PlanCode::Essencial, 3882557, '2026-12-17 13:00:00'],
    'no Profissional depois do fim local e antes da rotina: só o trecho de Essencial, convertido' => ['2026-12-27 14:00:00', PlanCode::Profissional, 1919206, '2026-12-27 14:00:00'],
]);

it('converte o trecho pago no plano maior pelo valor pago no preço aposentado, e não pelo catálogo de hoje, e sem pagamento nele cai no catálogo', function (bool $paidInProfissional, int $creditedSeconds): void {
    config(['services.abacatepay.webhook_secret' => 'segredo-do-webhook-da-reativacao']);
    cancellationOwnerOf(cancellationChargedDowngradeClinic());

    if ($paidInProfissional) {
        $retiredProfissional = BillingPrice::factory()->create(['plan' => PlanCode::Profissional, 'amount_cents' => 24700, 'external_id' => 'luxclin-profissional-mensal-v1', 'active' => false]);
        $retiredEssencial = BillingPrice::factory()->create(['plan' => PlanCode::Essencial, 'amount_cents' => 14700, 'external_id' => 'luxclin-essencial-mensal-v1', 'active' => false]);
        BillingPayment::factory()->create(['clinic_subscription_id' => cancellationSubscription()->id, 'billing_price_id' => $retiredProfissional->id, 'amount_cents' => 24700, 'paid_at' => Carbon::parse('2026-11-13 13:00:00', 'UTC')]);
        BillingPayment::factory()->create(['clinic_subscription_id' => cancellationSubscription()->id, 'billing_price_id' => $retiredEssencial->id, 'amount_cents' => 14700, 'paid_at' => Carbon::parse('2026-12-13 13:05:00', 'UTC')]);
    }

    $this->travelTo(Carbon::parse('2026-12-17 12:00:00', 'UTC'));
    cancellationRequest(['reason' => 'other'])->assertOk();

    $this->travelTo(Carbon::parse('2026-12-17 13:00:00', 'UTC'));
    $this->postJson('/api/v1/billing/checkout', ['plan' => 'essencial', 'interval' => 'monthly'])->assertCreated();
    cancellationReactivationPaid($this->gateway, PlanCode::Essencial)->assertOk()->assertJsonPath('status', 'processed');

    expect(Activity::query()->where('log_name', 'billing')->where('description', 'subscription_activated')->sole()->properties['credited_seconds'])->toBe($creditedSeconds);
})->with([
    'pago a 24700 com o catálogo a 17700' => [true, 4358777],
    'sem pagamento no plano maior, pelo catálogo a 17700' => [false, 3882557],
]);

it('converte os dias restantes da fundadora que reativa no premium sem pagamento registrado pelo preço de fundadora do profissional', function (): void {
    config(['services.abacatepay.webhook_secret' => 'segredo-do-webhook-da-reativacao']);
    $founderProfissional = BillingPrice::query()->where(['plan' => PlanCode::Profissional, 'interval' => BillingInterval::Monthly, 'founder' => true])->sole();
    $clinic = cancellationClinic(PlanCode::Profissional, subscription: ['billing_price_id' => $founderProfissional->id, 'amount_cents' => $founderProfissional->amount_cents]);
    $clinic->update(['founder_pricing' => true]);
    cancellationOwnerOf($clinic);
    cancellationRequest(['reason' => 'other'])->assertOk();

    $this->travelTo(Carbon::parse('2026-11-20 13:00:00', 'UTC'));
    $this->postJson('/api/v1/billing/checkout', ['plan' => 'premium', 'interval' => 'monthly'])->assertCreated();
    cancellationReactivationPaid($this->gateway, PlanCode::Premium)->assertOk()->assertJsonPath('status', 'processed');

    expect(Activity::query()->where('log_name', 'billing')->where('description', 'subscription_activated')->sole()->properties['credited_seconds'])
        ->toBe(intdiv(23 * 86400 * 8850, 49700));
});
