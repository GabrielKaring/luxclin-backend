<?php

declare(strict_types=1);

use App\Enums\BillingActivity;
use App\Enums\OperatorAlertType;
use App\Enums\PlanCode;
use App\Jobs\RequestGatewayPlanChange;
use App\Models\BillingPrice;
use App\Models\BillingWebhookEvent;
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
    FakeAbacatePay::install();
    config([
        'services.abacatepay.webhook_secret' => 'segredo-do-webhook-do-teste',
        'billing.operator_alert_email' => 'operador@luxclin.test',
    ]);
    $this->seed(BillingPriceSeeder::class);
    BillingPrice::query()->each(fn (BillingPrice $price) => $price->update(['gateway_product_id' => 'prod_'.substr(md5($price->external_id), 0, 24)]));
    $this->log = captureLogLines();
});

it('recusa com 200 rejected e alerta o operador a troca sem o produto no corpo, sem registrar a troca', function (): void {
    $target = BillingPrice::query()->where('external_id', 'luxclin-profissional-mensal-v2')->sole();
    $essencial = BillingPrice::query()->where('external_id', 'luxclin-essencial-mensal-v2')->sole();
    $subscription = ClinicSubscription::factory()->gateway()->create([
        'clinic_id' => Clinic::factory()->create()->id,
        'plan' => PlanCode::Essencial,
        'billing_price_id' => $essencial->id,
        'amount_cents' => $essencial->amount_cents,
        'gateway_subscription_id' => 'subs_CG3AfeTHwpng5X6mGjhjRM3Q',
        'gateway_plan_change_price_id' => $target->id,
    ]);
    app()->call([new RequestGatewayPlanChange($subscription->id), 'handle']);

    $event = json_decode((string) file_get_contents(__DIR__.'/../../Support/abacatepay/14-1-subscription.plan_changed.json'), true);
    $event['data']['pendingUpdateId'] = $subscription->fresh()->gateway_plan_change_id;
    $event['data']['items'][0]['productId'] = $target->gateway_product_id;
    unset($event['data']['productId']);
    $body = json_encode($event, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $signature = base64_encode(hash_hmac('sha256', $body, (string) config('services.abacatepay.webhook_public_key'), true));

    $this->call('POST', '/api/webhooks/abacatepay?webhookSecret=segredo-do-webhook-do-teste', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_WEBHOOK_SIGNATURE' => $signature,
    ], $body)
        ->assertOk()
        ->assertExactJson(['received' => true, 'status' => 'rejected']);

    preg_match_all('/"alert":"([a-z_]+)"/', ($this->log)(), $alerts);

    expect($alerts[1])->toBe([OperatorAlertType::GatewayPlanChangeDiverged->value])
        ->and(Activity::query()->where('description', BillingActivity::GatewayPlanChangeConfirmed->value)->count())->toBe(0)
        ->and(BillingWebhookEvent::query()->sole()->status->value)->toBe('rejected');
});
