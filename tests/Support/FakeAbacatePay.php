<?php

declare(strict_types=1);

namespace Tests\Support;

use Carbon\CarbonImmutable;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

// Limites em relação ao gateway real: não modela o cache de leitura de 60 s; o status HTTP da recusa de
// externalId repetido não foi registrado em Dev Mode (aqui 400, com o corpo real); a exclusão do checkout
// não muda nada que o dublê devolva depois (no real ela é lógica e o GET por id segue PENDING); o valor do
// checkout é o preço do produto pedido, sem cupom nem taxa. A leitura do checkout de assinatura e a lista de
// assinaturas respondem na hora o estado montado pelo teste, sem o atraso do cache; a lista vem numa página só,
// salvo quando o teste força `hasMore`, e aí `next` é o id do último item, como no real; o corpo de `subscriptions/cancel` não foi registrado em Dev Mode e aqui devolve a assinatura já cancelada.
// `subscriptions/get` com id que o gateway não conhece responde 404 aqui; o real não foi sondado e pode ser 400.
// `subscriptions/checkouts/list` lê só os checkouts montados pelo teste, numa página só salvo quando o teste força
// `hasMore`, sem `next` utilizável, e o `startDate` compara a
// data de `createdAt` no fuso de São Paulo, inclusiva; o corte do real não foi sondado. A recusa forçada de
// `subscriptions/checkouts/get` usa o 400 "Checkout not found", sem confirmação de que o real responda assim.
// O `createdAt` que a lista mostra pode ser omitido ou trocado pelo teste, mas o `startDate` segue filtrando pela
// data montada no checkout; um item da lista sem data não foi visto no real.
// A cobrança avulsa (`checkouts/create`) fica pendente até o teste pagá-la; o `checkouts/get` de id desconhecido
// responde 404 aqui, sem confirmação do status real. O `subscriptions/change-plan` devolve um `subu_` novo a cada
// pedido, sem conferir se a assinatura existe nem acumular as trocas pendentes como o real faz.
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

    private array $subscriptionCheckouts = [];

    private array $subscriptions = [];

    private bool $moreSubscriptionPages = false;

    private bool $moreSubscriptionCheckoutPages = false;

    private array $refusedSubscriptionCheckouts = [];

    private array $listedCreatedAt = [];

    private array $oneTimeCheckouts = [];

    private int $planChangeSequence = 0;

    private ?int $changePlanFailingStatus = null;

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

    public function withProduct(string $externalId, int $price, ?string $cycle): string
    {
        $id = 'prod_'.substr(md5($externalId), 0, 24);

        $this->products[$externalId] = [
            ...self::fixture($cycle === null ? 'product-onetime.json' : 'product.json')['data'],
            'id' => $id,
            'externalId' => $externalId,
            'price' => $price,
            'cycle' => $cycle,
        ];

        return $id;
    }

    public function withSubscriptionCheckout(string $id, array $overrides = []): void
    {
        $this->subscriptionCheckouts[$id] = [
            ...self::fixture('subscription-checkout-paid.json')['data'],
            'id' => $id,
            'url' => "https://app.abacatepay.com/pay/{$id}",
            ...$overrides,
        ];
    }

    public function withSubscription(string $checkoutId, string $id, array $overrides = []): void
    {
        $this->subscriptions[$id] = [
            ...self::fixture('subscriptions-list.json')['data'][0],
            'id' => $id,
            'checkoutId' => $checkoutId,
            ...$overrides,
        ];
    }

    public function payOneTimeCheckout(string $id, array $overrides = []): void
    {
        $this->oneTimeCheckouts[$id] = [
            ...$this->oneTimeCheckouts[$id],
            'status' => 'PAID',
            'paidAmount' => $this->oneTimeCheckouts[$id]['amount'],
            'receiptUrl' => self::fixture('onetime-checkout-paid.json')['data']['receiptUrl'],
            ...$overrides,
        ];
    }

    public function failChangePlanWith(?int $status): void
    {
        $this->changePlanFailingStatus = $status;
    }

    public function refuseSubscriptionCheckout(string $id): void
    {
        $this->refusedSubscriptionCheckouts[$id] = true;
    }

    public function listCreatedAtAs(string $id, ?string $createdAt): void
    {
        $this->listedCreatedAt[$id] = $createdAt;
    }

    public function subscriptionStatus(string $id): ?string
    {
        return $this->subscriptions[$id]['status'] ?? null;
    }

    public function failWith(int $status): void
    {
        $this->failingStatus = $status;
    }

    public function recover(): void
    {
        $this->failingStatus = null;
        $this->moreSubscriptionPages = false;
    }

    public function listSubscriptionsWithMorePages(): void
    {
        $this->moreSubscriptionPages = true;
    }

    public function listSubscriptionCheckoutsWithMorePages(): void
    {
        $this->moreSubscriptionCheckoutPages = true;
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
            '/subscriptions/checkouts/get' => $this->findSubscriptionCheckout((string) ($data['id'] ?? '')),
            '/subscriptions/checkouts/list' => $this->listSubscriptionCheckouts($data),
            '/subscriptions/get' => $this->findSubscription((string) ($data['id'] ?? '')),
            '/subscriptions/list' => $this->listSubscriptions((string) ($data['checkoutId'] ?? '')),
            '/subscriptions/cancel' => $this->cancelSubscription((string) ($data['id'] ?? '')),
            '/subscriptions/checkouts/delete' => $this->deleteCheckout((string) ($data['id'] ?? '')),
            '/subscriptions/change-plan' => $this->changePlan($data),
            '/checkouts/create' => $this->createOneTimeCheckout($data),
            '/checkouts/get' => $this->findOneTimeCheckout((string) ($data['id'] ?? '')),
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

        $this->withProduct($data['externalId'], $data['price'], $data['cycle'] ?? null);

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

    private function createOneTimeCheckout(array $data): PromiseInterface
    {
        $product = collect($this->products)->firstWhere('id', $data['items'][0]['id'] ?? null);

        if ($product === null) {
            return Http::response(['success' => false, 'data' => null, 'error' => 'No products found'], 400);
        }

        $id = sprintf('bill_avulso%018d', ++$this->checkoutSequence);

        $this->oneTimeCheckouts[$id] = [
            ...self::fixture('onetime-checkout.json')['data'],
            'id' => $id,
            'url' => "https://app.abacatepay.com/pay/{$id}",
            'amount' => $product['price'],
            'items' => [['id' => $product['id'], 'quantity' => 1]],
            'customerId' => $data['customerId'],
            'completionUrl' => $data['completionUrl'] ?? null,
            'metadata' => $data['metadata'] ?? [],
            'createdAt' => CarbonImmutable::now()->toISOString(),
        ];

        return $this->ok($this->oneTimeCheckouts[$id]);
    }

    private function findOneTimeCheckout(string $id): PromiseInterface
    {
        if (! isset($this->oneTimeCheckouts[$id])) {
            return Http::response(['success' => false, 'data' => null, 'error' => 'Checkout not found'], 404);
        }

        return $this->ok($this->oneTimeCheckouts[$id]);
    }

    private function changePlan(array $data): PromiseInterface
    {
        if ($this->changePlanFailingStatus !== null) {
            return Http::response(['success' => false, 'data' => null, 'error' => 'Internal server error'], $this->changePlanFailingStatus);
        }

        $fixture = self::fixture('change-plan.json');
        $amount = collect($this->products)->firstWhere('id', $data['productId'] ?? null)['price'] ?? null;

        return Http::response([
            ...$fixture,
            'data' => [
                ...$fixture['data'],
                'id' => sprintf('subu_teste%019d', ++$this->planChangeSequence),
                'subscriptionId' => $data['id'] ?? null,
                'productId' => $data['productId'] ?? null,
                'items' => [['productId' => $data['productId'] ?? null, 'quantity' => 1, 'newAmount' => $amount]],
                'newAmount' => $amount,
            ],
        ]);
    }

    private function findSubscriptionCheckout(string $id): PromiseInterface
    {
        if (isset($this->refusedSubscriptionCheckouts[$id])) {
            return Http::response(['success' => false, 'data' => null, 'error' => 'Checkout not found'], 400);
        }

        if (! isset($this->subscriptionCheckouts[$id])) {
            return Http::response(['success' => false, 'data' => null, 'error' => 'Checkout not found'], 404);
        }

        return $this->ok($this->subscriptionCheckouts[$id]);
    }

    private function listSubscriptions(string $checkoutId): PromiseInterface
    {
        $items = array_values(array_filter($this->subscriptions, fn (array $subscription): bool => $subscription['checkoutId'] === $checkoutId));

        return Http::response([
            'success' => true,
            'data' => array_map(fn (array $item): array => [...$item, 'devMode' => ! $this->otherEnvironment], $items),
            'error' => null,
            'pagination' => [
                'hasMore' => $this->moreSubscriptionPages,
                'next' => $this->moreSubscriptionPages && $items !== [] ? end($items)['id'] : null,
                'before' => null,
            ],
        ]);
    }

    private function listSubscriptionCheckouts(array $filters): PromiseInterface
    {
        $items = array_values(array_filter($this->subscriptionCheckouts, fn (array $checkout): bool => (! isset($filters['customerId']) || $checkout['customerId'] === $filters['customerId'])
            && (! isset($filters['status']) || $checkout['status'] === $filters['status'])
            && (! isset($filters['startDate']) || CarbonImmutable::parse($checkout['createdAt'])->setTimezone('America/Sao_Paulo')->toDateString() >= $filters['startDate'])));

        return Http::response([
            'success' => true,
            'data' => array_map(fn (array $item): array => $this->asListed([...$item, 'devMode' => ! $this->otherEnvironment]), $items),
            'error' => null,
            'pagination' => ['hasMore' => $this->moreSubscriptionCheckoutPages, 'next' => null, 'before' => null],
        ]);
    }

    private function asListed(array $checkout): array
    {
        if (! array_key_exists($checkout['id'], $this->listedCreatedAt)) {
            return $checkout;
        }

        if ($this->listedCreatedAt[$checkout['id']] === null) {
            unset($checkout['createdAt']);

            return $checkout;
        }

        return [...$checkout, 'createdAt' => $this->listedCreatedAt[$checkout['id']]];
    }

    private function findSubscription(string $id): PromiseInterface
    {
        if (! isset($this->subscriptions[$id])) {
            return Http::response(['success' => false, 'data' => null, 'error' => 'Subscription not found'], 404);
        }

        return $this->ok($this->subscriptions[$id]);
    }

    private function deleteCheckout(string $id): PromiseInterface
    {
        return $this->ok([
            ...self::fixture('subscription-checkout-deleted.json')['data'],
            'id' => $id,
        ]);
    }

    private function cancelSubscription(string $id): PromiseInterface
    {
        if (! isset($this->subscriptions[$id])) {
            return Http::response(['success' => false, 'data' => null, 'error' => 'Subscription not found'], 404);
        }

        $this->subscriptions[$id]['status'] = 'CANCELLED';

        return $this->ok($this->subscriptions[$id]);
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
