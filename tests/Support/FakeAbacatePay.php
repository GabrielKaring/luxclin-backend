<?php

declare(strict_types=1);

namespace Tests\Support;

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

// Limites em relação ao gateway real: não modela o cache de leitura de 60 s; o status HTTP da recusa de
// externalId repetido não foi registrado em Dev Mode (aqui 400, com o corpo real); a exclusão do checkout
// não muda nada que o dublê devolva depois (no real ela é lógica e o GET por id segue PENDING); o valor do
// checkout é o preço do produto pedido, sem cupom nem taxa.
final class FakeAbacatePay
{
    public const BASE_URL = 'https://api.abacatepay.test/v2';

    public const API_KEY = 'segredo-abacatepay-do-teste';

    private const FIXTURES = __DIR__.'/abacatepay/';

    private array $products = [];

    private int $checkoutSequence = 0;

    private ?int $failingStatus = null;

    private bool $otherEnvironment = false;

    private ?array $productLookupFailure = null;

    public static function install(): self
    {
        config([
            'services.abacatepay.url' => self::BASE_URL,
            'services.abacatepay.key' => self::API_KEY,
            'services.abacatepay.dev_mode' => true,
            'app.frontend_url' => 'https://app.luxclin.test',
        ]);

        $fake = new self;

        Http::preventStrayRequests();
        Http::fake([self::BASE_URL.'/*' => fn (Request $request): PromiseInterface => $fake->respond($request)]);

        return $fake;
    }

    public function withProduct(string $externalId, int $price, string $cycle): string
    {
        $id = 'prod_'.substr(md5($externalId), 0, 24);

        $this->products[$externalId] = [
            ...self::fixture('product.json')['data'],
            'id' => $id,
            'externalId' => $externalId,
            'price' => $price,
            'cycle' => $cycle,
        ];

        return $id;
    }

    public function failWith(int $status): void
    {
        $this->failingStatus = $status;
    }

    public function failProductLookupWith(string $error): void
    {
        $this->productLookupFailure = ['success' => false, 'data' => null, 'error' => $error];
    }

    public function answerFromOtherEnvironment(): void
    {
        $this->otherEnvironment = true;
    }

    public static function calls(): array
    {
        return Http::recorded()
            ->map(fn (array $pair): array => [$pair[0]->method(), self::path($pair[0]), self::payload($pair[0])])
            ->values()
            ->all();
    }

    public static function callPaths(): array
    {
        return array_map(fn (array $call): string => "{$call[0]} {$call[1]}", self::calls());
    }

    private function respond(Request $request): PromiseInterface
    {
        if (! $request->hasHeader('Authorization', 'Bearer '.self::API_KEY)) {
            return Http::response(['success' => false, 'data' => null, 'error' => 'Unauthorized'], 401);
        }

        if ($this->failingStatus !== null) {
            return Http::response(['success' => false, 'data' => null, 'error' => 'Internal server error'], $this->failingStatus);
        }

        $data = self::payload($request);

        return match (self::path($request)) {
            '/products/get' => $this->findProduct((string) ($data['externalId'] ?? '')),
            '/products/create' => $this->createProduct($data),
            '/customers/create' => $this->ok([
                ...self::fixture('customer.json')['data'],
                'id' => 'cust_'.substr(md5((string) $data['taxId']), 0, 24),
                'email' => $data['email'],
                'taxId' => $data['taxId'],
                'name' => $data['name'],
            ]),
            '/subscriptions/create' => $this->createCheckout($data),
            '/subscriptions/checkouts/delete' => $this->ok([
                ...self::fixture('subscription-checkout-deleted.json')['data'],
                'id' => $data['id'] ?? null,
            ]),
        };
    }

    private function findProduct(string $externalId): PromiseInterface
    {
        if ($this->productLookupFailure !== null) {
            return Http::response($this->productLookupFailure, 400);
        }

        if (! isset($this->products[$externalId])) {
            return Http::response(['success' => false, 'data' => null, 'error' => 'Product not found'], 400);
        }

        return $this->ok($this->products[$externalId]);
    }

    private function createProduct(array $data): PromiseInterface
    {
        if (isset($this->products[$data['externalId']])) {
            return Http::response(self::fixture('product-duplicated.json'), 400);
        }

        $this->withProduct($data['externalId'], $data['price'], $data['cycle']);

        return $this->ok($this->products[$data['externalId']]);
    }

    private function createCheckout(array $data): PromiseInterface
    {
        $product = collect($this->products)->firstWhere('id', $data['items'][0]['id'] ?? null);

        if ($product === null) {
            return Http::response(['success' => false, 'data' => null, 'error' => 'No products found'], 400);
        }

        $id = sprintf('bill_teste%019d', ++$this->checkoutSequence);

        return $this->ok([
            ...self::fixture('subscription-checkout.json')['data'],
            'id' => $id,
            'url' => "https://app.abacatepay.com/pay/{$id}",
            'amount' => $product['price'],
            'items' => $data['items'],
            'customerId' => $data['customerId'],
            'returnUrl' => $data['returnUrl'],
            'completionUrl' => $data['completionUrl'],
            'metadata' => $data['metadata'],
        ]);
    }

    private function ok(array $data): PromiseInterface
    {
        return Http::response([
            'success' => true,
            'data' => [...$data, 'devMode' => ! $this->otherEnvironment],
            'error' => null,
        ]);
    }

    private static function payload(Request $request): array
    {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return [...$query, ...$request->data()];
    }

    private static function path(Request $request): string
    {
        return substr((string) parse_url($request->url(), PHP_URL_PATH), strlen('/v2'));
    }

    private static function fixture(string $name): array
    {
        return json_decode((string) file_get_contents(self::FIXTURES.$name), true, flags: JSON_THROW_ON_ERROR);
    }
}
