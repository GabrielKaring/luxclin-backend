<?php

declare(strict_types=1);

use App\Enums\BillingActivity;
use App\Enums\OperatorAlertType;
use App\Enums\PlanCode;
use App\Enums\SubscriptionStatus;
use App\Jobs\RequestGatewayPlanChange;
use App\Models\BillingPrice;
use App\Models\Clinic;
use App\Models\ClinicSubscription;
use Database\Seeders\BillingPriceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\FakeAbacatePay;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2026-10-13T12:20:00Z'));
    Notification::fake();
    $this->gateway = FakeAbacatePay::install();
    config([
        'services.abacatepay.webhook_secret' => 'segredo-do-webhook-do-teste',
        'billing.operator_alert_email' => 'operador@luxclin.test',
    ]);
    $this->seed(BillingPriceSeeder::class);
    BillingPrice::query()->each(fn (BillingPrice $price) => $price->update(['gateway_product_id' => 'prod_'.substr(md5($price->external_id), 0, 24)]));
    $this->target = BillingPrice::query()->where('external_id', 'luxclin-profissional-mensal-v2')->sole();
    $this->log = captureLogLines();

    $this->post = function (string $fixture, Closure $mutate): string {
        $event = json_decode((string) file_get_contents(__DIR__.'/../../Support/abacatepay/'.$fixture), true);
        $event['id'] = 'log_'.fake()->unique()->bothify('????????????????????????');
        $body = json_encode($mutate($event), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return $this->call('POST', '/api/webhooks/abacatepay?webhookSecret=segredo-do-webhook-do-teste', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_WEBHOOK_SIGNATURE' => base64_encode(hash_hmac('sha256', $body, (string) config('services.abacatepay.webhook_public_key'), true)),
        ], $body)->assertOk()->json('status');
    };

    $this->planChanged = fn (string $subscriptionId, string $pendingUpdateId): string => ($this->post)('14-1-subscription.plan_changed.json', function (array $event) use ($subscriptionId, $pendingUpdateId): array {
        $event['data']['subscription']['id'] = $subscriptionId;
        $event['data']['pendingUpdateId'] = $pendingUpdateId;
        $event['data']['productId'] = $this->target->gateway_product_id;
        $event['data']['items'][0]['productId'] = $this->target->gateway_product_id;

        return $event;
    });

    $this->alerts = function (): array {
        preg_match_all('/"alert":"([a-z_]+)"/', ($this->log)(), $matches);

        return $matches[1];
    };
});

it('alerta a renovação paga de uma assinatura desconhecida mesmo logo depois de alertar a troca de plano dessa mesma assinatura', function (): void {
    $unknown = 'subs_desconhecidaDoLuxclin000';
    $renewalCheckout = 'bill_RENOVACAOdesconhecida0001';
    $this->gateway->withSubscription($renewalCheckout, $unknown);

    $planChanged = ($this->planChanged)($unknown, 'subu_trocaDeAssinaturaAlheia00');
    $renewed = ($this->post)('provisorias/provisoria-subscription.renewed.json', function (array $event) use ($unknown, $renewalCheckout): array {
        $event['data']['subscription']['id'] = $unknown;
        $event['data']['checkout']['id'] = $renewalCheckout;

        return $event;
    });

    expect([$planChanged, $renewed])->toBe(['unmatched', 'unmatched'])
        ->and(($this->alerts)())->toHaveCount(2)
        ->and(($this->alerts)()[1])->toBe(OperatorAlertType::UnmatchedPayment->value)
        ->and(($this->log)())->toContain('"gateway_checkout_id":"'.$renewalCheckout.'"');
});

it('recusa e alerta a troca pedida para a assinatura antiga da clínica chegando com a assinatura nova dela, sem registrar a troca', function (): void {
    $clinic = Clinic::factory()->create();
    $essencial = BillingPrice::query()->where('external_id', 'luxclin-essencial-mensal-v2')->sole();
    $old = ClinicSubscription::factory()->gateway()->create([
        'clinic_id' => $clinic->id,
        'plan' => PlanCode::Essencial,
        'billing_price_id' => $essencial->id,
        'amount_cents' => $essencial->amount_cents,
        'gateway_subscription_id' => 'subs_antigaDaClinica00000000',
        'gateway_plan_change_price_id' => $this->target->id,
    ]);
    app()->call([new RequestGatewayPlanChange($old->id), 'handle']);
    $oldRequest = (string) $old->fresh()->gateway_plan_change_id;
    ClinicSubscription::query()->whereKey($old->id)->update(['status' => SubscriptionStatus::Ended, 'ended_at' => now()]);
    ClinicSubscription::factory()->gateway()->create([
        'clinic_id' => $clinic->id,
        'plan' => PlanCode::Essencial,
        'billing_price_id' => $essencial->id,
        'amount_cents' => $essencial->amount_cents,
        'gateway_subscription_id' => 'subs_novaDaClinica0000000000',
    ]);

    expect(($this->planChanged)('subs_novaDaClinica0000000000', $oldRequest))->toBe('rejected')
        ->and(($this->alerts)())->toBe([OperatorAlertType::GatewayPlanChangeDiverged->value])
        ->and(Activity::query()->where('description', BillingActivity::GatewayPlanChangeConfirmed->value)->count())->toBe(0);
});

it('responde unmatched e alerta o operador a troca pedida e conferida de uma clínica já excluída, sem registrar a troca nem chamar o gateway', function (): void {
    $clinic = Clinic::factory()->create();
    $essencial = BillingPrice::query()->where('external_id', 'luxclin-essencial-mensal-v2')->sole();
    $subscription = ClinicSubscription::factory()->gateway()->create([
        'clinic_id' => $clinic->id,
        'plan' => PlanCode::Essencial,
        'billing_price_id' => $essencial->id,
        'amount_cents' => $essencial->amount_cents,
        'gateway_subscription_id' => 'subs_daClinicaExcluida0000000',
        'gateway_plan_change_price_id' => $this->target->id,
    ]);
    app()->call([new RequestGatewayPlanChange($subscription->id), 'handle']);
    $request = (string) $subscription->fresh()->gateway_plan_change_id;
    $clinic->delete();
    $gatewayCalls = count(FakeAbacatePay::calls());

    expect(($this->planChanged)('subs_daClinicaExcluida0000000', $request))->toBe('unmatched')
        ->and(($this->alerts)())->toBe([OperatorAlertType::UnmatchedPayment->value])
        ->and(Activity::query()->where('description', BillingActivity::GatewayPlanChangeConfirmed->value)->count())->toBe(0)
        ->and(FakeAbacatePay::calls())->toHaveCount($gatewayCalls);
});
