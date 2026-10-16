<?php

declare(strict_types=1);

use App\Models\BillingPrice;
use Database\Seeders\BillingPriceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeAbacatePay;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->gateway = FakeAbacatePay::install();
    $this->seed(BillingPriceSeeder::class);
});

function catalogProductOf(string $externalId): ?string
{
    return BillingPrice::query()->where('external_id', $externalId)->value('gateway_product_id');
}

it('cria no gateway os produtos que faltam, vincula o que já existe lá com o mesmo preço e ciclo, e não chama o gateway de novo na reexecução', function (): void {
    $existing = $this->gateway->withProduct('luxclin-profissional-mensal-v1', 24700, 'MONTHLY');

    $this->artisan('billing:catalog-sync')->assertSuccessful();

    $created = array_values(array_filter(FakeAbacatePay::calls(), fn (array $call): bool => $call[1] === '/products/create'));

    expect(catalogProductOf('luxclin-profissional-mensal-v1'))->toBe($existing)
        ->and(BillingPrice::query()->whereNull('gateway_product_id')->count())->toBe(0)
        ->and(array_column(array_column($created, 2), 'externalId'))->not->toContain('luxclin-profissional-mensal-v1')
        ->and($created)->toHaveCount(7)
        ->and(collect($created)->firstWhere(fn (array $call): bool => $call[2]['externalId'] === 'luxclin-essencial-anual-fundadora-v1')[2])
        ->toMatchArray(['price' => 73500, 'cycle' => 'ANNUALLY', 'currency' => 'BRL']);

    $callsBefore = count(FakeAbacatePay::calls());

    $this->artisan('billing:catalog-sync')->assertSuccessful();

    expect(FakeAbacatePay::calls())->toHaveCount($callsBefore);
});

it('deixa o preço sem produto e termina com falha quando não consegue vinculá-lo', function (Closure $arrange): void {
    $arrange($this->gateway);

    $this->artisan('billing:catalog-sync')->assertFailed();

    expect(catalogProductOf('luxclin-profissional-mensal-v1'))->toBeNull();
})->with([
    'produto com o mesmo externalId e outro preço' => [fn (FakeAbacatePay $gateway) => $gateway->withProduct('luxclin-profissional-mensal-v1', 19900, 'MONTHLY')],
    'produto com o mesmo externalId e outro ciclo' => [fn (FakeAbacatePay $gateway) => $gateway->withProduct('luxclin-profissional-mensal-v1', 24700, 'ANNUALLY')],
    'gateway fora do ar' => [fn (FakeAbacatePay $gateway) => $gateway->failWith(500)],
    'consulta do produto recusada por outro motivo' => [fn (FakeAbacatePay $gateway) => $gateway->failProductLookupWith('Invalid externalId')],
]);
