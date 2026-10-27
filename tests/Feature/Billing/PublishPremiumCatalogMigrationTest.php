<?php

declare(strict_types=1);

use App\Enums\PlanCode;
use App\Models\BillingCheckout;
use App\Models\BillingPayment;
use App\Models\BillingPrice;
use App\Models\Clinic;
use App\Models\ClinicSubscription;
use Database\Seeders\BillingPriceSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

const RETIRED_CATALOG = [
    ['luxclin-essencial-mensal-v1', 'essencial', 'monthly', 14700, false],
    ['luxclin-essencial-anual-v1', 'essencial', 'annual', 147000, false],
    ['luxclin-profissional-mensal-v1', 'profissional', 'monthly', 24700, false],
    ['luxclin-profissional-anual-v1', 'profissional', 'annual', 247000, false],
    ['luxclin-essencial-mensal-fundadora-v1', 'essencial', 'monthly', 7350, true],
    ['luxclin-essencial-anual-fundadora-v1', 'essencial', 'annual', 73500, true],
    ['luxclin-profissional-mensal-fundadora-v1', 'profissional', 'monthly', 12350, true],
    ['luxclin-profissional-anual-fundadora-v1', 'profissional', 'annual', 123500, true],
];

const PUBLISHED_CATALOG = [
    'luxclin-essencial-mensal-v2' => ['essencial', 'monthly', 12700, false],
    'luxclin-essencial-anual-v2' => ['essencial', 'annual', 127200, false],
    'luxclin-profissional-mensal-v2' => ['profissional', 'monthly', 17700, false],
    'luxclin-profissional-anual-v2' => ['profissional', 'annual', 177600, false],
    'luxclin-essencial-mensal-fundadora-v2' => ['essencial', 'monthly', 6350, true],
    'luxclin-essencial-anual-fundadora-v2' => ['essencial', 'annual', 63600, true],
    'luxclin-profissional-mensal-fundadora-v2' => ['profissional', 'monthly', 8850, true],
    'luxclin-profissional-anual-fundadora-v2' => ['profissional', 'annual', 88800, true],
    'luxclin-premium-mensal-v1' => ['premium', 'monthly', 49700, false],
    'luxclin-premium-anual-v1' => ['premium', 'annual', 496800, false],
];

function publishCatalogMigration(): Migration
{
    return require database_path('migrations/2026_10_26_000001_publish_premium_and_anchor_prices.php');
}

function retiredCatalogInDatabase(): void
{
    foreach (RETIRED_CATALOG as [$externalId, $plan, $interval, $amountCents, $founder]) {
        BillingPrice::factory()->create([
            'external_id' => $externalId,
            'plan' => $plan,
            'interval' => $interval,
            'amount_cents' => $amountCents,
            'founder' => $founder,
            'gateway_product_id' => 'prod_'.substr(md5($externalId), 0, 24),
        ]);
    }
}

function catalogState(): array
{
    return BillingPrice::query()->orderBy('external_id')->get()
        ->mapWithKeys(fn (BillingPrice $price): array => [$price->external_id => [
            $price->plan->value,
            $price->interval->value,
            $price->amount_cents,
            $price->founder,
            $price->active,
        ]])
        ->all();
}

function activeExternalIds(): array
{
    return BillingPrice::query()->where('active', true)->orderBy('external_id')->pluck('external_id')->all();
}

function publishedExternalIds(): array
{
    $ids = array_keys(PUBLISHED_CATALOG);
    sort($ids);

    return $ids;
}

function subscriberOfRetiredPrice(): ClinicSubscription
{
    $retired = BillingPrice::query()->where('external_id', 'luxclin-profissional-mensal-v1')->sole();
    $subscription = ClinicSubscription::factory()->gateway()->create([
        'clinic_id' => Clinic::factory()->create()->id,
        'billing_price_id' => $retired->id,
        'amount_cents' => $retired->amount_cents,
    ]);
    BillingPayment::factory()->create(['clinic_subscription_id' => $subscription->id, 'billing_price_id' => $retired->id, 'amount_cents' => 24700]);

    return $subscription;
}

it('publica sobre o catálogo anterior os dez preços novos ativos e aposenta os oito antigos, sem tocar em assinatura nem pagamento', function (): void {
    retiredCatalogInDatabase();
    subscriberOfRetiredPrice();
    $subscriptions = DB::table('clinic_subscriptions')->orderBy('id')->get()->all();
    $payments = DB::table('billing_payments')->orderBy('id')->get()->all();

    publishCatalogMigration()->up();

    $state = catalogState();

    expect(array_intersect_key($state, PUBLISHED_CATALOG))->toEqual(array_map(fn (array $price): array => [...$price, true], PUBLISHED_CATALOG))
        ->and(array_intersect_key($state, array_flip(array_column(RETIRED_CATALOG, 0))))->each->toMatchArray([4 => false])
        ->and($state)->toHaveCount(18)
        ->and(activeExternalIds())->toBe(publishedExternalIds())
        ->and(DB::table('clinic_subscriptions')->orderBy('id')->get()->all())->toEqual($subscriptions)
        ->and(DB::table('billing_payments')->orderBy('id')->get()->all())->toEqual($payments);
});

it('não faz nada no banco sem o catálogo anterior, vazio ou já semeado com o atual', function (bool $seeded): void {
    if ($seeded) {
        $this->seed(BillingPriceSeeder::class);
        BillingPrice::query()->where('external_id', 'luxclin-premium-anual-v1')->update(['active' => false]);
    }
    $before = catalogState();

    publishCatalogMigration()->up();

    expect(catalogState())->toBe($before);
})->with([
    'banco vazio' => [false],
    'banco semeado, com um preço desativado à mão' => [true],
]);

it('chega ao mesmo catálogo ao rodar de novo', function (): void {
    retiredCatalogInDatabase();
    publishCatalogMigration()->up();
    $once = catalogState();

    publishCatalogMigration()->up();

    expect(catalogState())->toBe($once);
});

it('desfaz devolvendo o catálogo anterior, mantém inativo o preço novo já usado e volta a publicar os dez ao subir de novo', function (): void {
    retiredCatalogInDatabase();
    publishCatalogMigration()->up();
    $premium = BillingPrice::query()->where('external_id', 'luxclin-premium-mensal-v1')->sole();
    $essencial = BillingPrice::query()->where('external_id', 'luxclin-essencial-mensal-v2')->sole();
    ClinicSubscription::factory()->gateway()->create(['billing_price_id' => $premium->id, 'plan' => PlanCode::Premium, 'amount_cents' => 49700]);
    BillingCheckout::factory()->forPrice($essencial)->create();

    publishCatalogMigration()->down();

    expect(activeExternalIds())->toBe(collect(RETIRED_CATALOG)->pluck(0)->sort()->values()->all())
        ->and(BillingPrice::query()->where('active', false)->orderBy('external_id')->pluck('external_id')->all())
        ->toBe(['luxclin-essencial-mensal-v2', 'luxclin-premium-mensal-v1']);

    publishCatalogMigration()->up();

    expect(activeExternalIds())->toBe(publishedExternalIds())
        ->and(BillingPrice::query()->where('external_id', 'luxclin-premium-mensal-v1')->sole()->id)->toBe($premium->id);
});
