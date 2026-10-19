<?php

declare(strict_types=1);

namespace App\Services\Billing\AbacatePay;

use App\DTOs\Billing\GatewayCheckout;
use App\DTOs\Billing\GatewayCustomerData;
use App\DTOs\Billing\GatewayProduct;
use App\DTOs\Billing\GatewayProductData;
use App\DTOs\Billing\GatewaySubscription;
use App\DTOs\Billing\GatewaySubscriptionCheckout;
use App\DTOs\Billing\OneTimeCheckoutData;
use App\DTOs\Billing\PaidSubscriptionCheckouts;
use App\DTOs\Billing\SubscriptionCheckoutData;
use App\Exceptions\PaymentGatewayUnavailableException;
use App\Services\Billing\Contracts\PaymentGatewayInterface;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Validation\Rule;

class HttpAbacatePayClient implements PaymentGatewayInterface
{
    private const PRODUCT_GET = '/products/get';

    private const PRODUCT_CREATE = '/products/create';

    private const CUSTOMER_CREATE = '/customers/create';

    private const SUBSCRIPTION_CHECKOUT_CREATE = '/subscriptions/create';

    private const SUBSCRIPTION_CHECKOUT_DELETE = '/subscriptions/checkouts/delete';

    private const SUBSCRIPTION_CHECKOUT_GET = '/subscriptions/checkouts/get';

    private const SUBSCRIPTION_CHECKOUT_LIST = '/subscriptions/checkouts/list';

    private const SUBSCRIPTION_LIST = '/subscriptions/list';

    private const SUBSCRIPTION_GET = '/subscriptions/get';

    private const SUBSCRIPTION_CANCEL = '/subscriptions/cancel';

    private const SUBSCRIPTION_CHANGE_PLAN = '/subscriptions/change-plan';

    private const CHECKOUT_CREATE = '/checkouts/create';

    private const CHECKOUT_GET = '/checkouts/get';

    private const CURRENCY = 'BRL';

    private const CARD = 'CARD';

    private const PIX = 'PIX';

    private const ONE_TIME = 'ONE_TIME';

    private const GATEWAY_TIMEZONE = 'America/Sao_Paulo';

    private const PRODUCT_NOT_FOUND = 'Product not found';

    private const SUBSCRIPTION_NOT_FOUND = 'Subscription not found';

    private const CHECKOUT_STATE_RULES = [
        'status' => ['required', 'string'],
        'amount' => ['required', 'integer:strict'],
        'paidAmount' => ['present', 'nullable', 'integer:strict'],
        'customerId' => ['required', 'string'],
        'items' => ['required', 'array', 'list'],
        'items.*.id' => ['required', 'string'],
        'receiptUrl' => ['nullable', 'string'],
    ];

    public function __construct(
        private readonly AbacatePayTransport $transport,
        private readonly AbacatePayMapper $mapper,
    ) {}

    public function findProduct(string $externalId): ?GatewayProduct
    {
        $response = $this->transport->send(fn (PendingRequest $request): Response => $request->get(self::PRODUCT_GET, ['externalId' => $externalId]), self::PRODUCT_GET);

        if ($this->transport->missing($response, self::PRODUCT_NOT_FOUND)) {
            return null;
        }

        return $this->mapper->product(self::PRODUCT_GET, $this->transport->data($response, self::PRODUCT_GET), $externalId);
    }

    // Produto sem ciclo é avulso (a diferença do upgrade): o gateway não aceita ciclo nulo, só a ausência dele.
    public function createProduct(GatewayProductData $product): GatewayProduct
    {
        $payload = [
            'externalId' => $product->externalId,
            'name' => $product->name,
            'price' => $product->amountCents,
            'currency' => self::CURRENCY,
        ];

        if ($product->interval !== null) {
            $payload['cycle'] = $this->mapper->cycle($product->interval);
        }

        $response = $this->transport->send(fn (PendingRequest $request): Response => $request->post(self::PRODUCT_CREATE, $payload), self::PRODUCT_CREATE);
        $created = $this->mapper->product(self::PRODUCT_CREATE, $this->transport->data($response, self::PRODUCT_CREATE), $product->externalId);

        if ($created->amountCents !== $product->amountCents || $created->interval !== $product->interval) {
            throw PaymentGatewayUnavailableException::malformedBody(self::PRODUCT_CREATE);
        }

        return $created;
    }

    public function customerId(GatewayCustomerData $customer): string
    {
        $response = $this->transport->send(fn (PendingRequest $request): Response => $request->post(self::CUSTOMER_CREATE, [
            'email' => $customer->email,
            'taxId' => $customer->taxId,
            'name' => $customer->name,
        ]), self::CUSTOMER_CREATE);

        $data = $this->transport->data($response, self::CUSTOMER_CREATE);
        $this->transport->ensureShape(self::CUSTOMER_CREATE, $data, ['id' => ['required', 'string']]);

        return $data['id'];
    }

    public function createSubscriptionCheckout(SubscriptionCheckoutData $checkout): GatewayCheckout
    {
        $response = $this->transport->send(fn (PendingRequest $request): Response => $request->post(self::SUBSCRIPTION_CHECKOUT_CREATE, [
            'items' => [['id' => $checkout->productId, 'quantity' => 1]],
            'customerId' => $checkout->customerId,
            'returnUrl' => $checkout->returnUrl,
            'completionUrl' => $checkout->returnUrl,
            'methods' => [self::CARD],
            'card' => ['maxInstallments' => 1],
            'retryPolicy' => [
                'maxRetry' => $checkout->retryAttempts,
                'retryEvery' => $checkout->retryEveryDays,
            ],
            'metadata' => $checkout->metadata,
        ]), self::SUBSCRIPTION_CHECKOUT_CREATE);

        $data = $this->transport->data($response, self::SUBSCRIPTION_CHECKOUT_CREATE);
        $this->transport->ensureShape(self::SUBSCRIPTION_CHECKOUT_CREATE, $data, [
            'id' => ['required', 'string'],
            'url' => ['required', 'string', 'url:https'],
            'status' => ['required', Rule::in([AbacatePayMapper::PENDING])],
            'amount' => ['required', 'integer:strict', Rule::in([$checkout->amountCents])],
            'customerId' => ['required', Rule::in([$checkout->customerId])],
        ]);

        return new GatewayCheckout($data['id'], $data['url']);
    }

    public function deleteSubscriptionCheckout(string $checkoutId): void
    {
        $response = $this->transport->send(
            fn (PendingRequest $request): Response => $request->withQueryParameters(['id' => $checkoutId])->post(self::SUBSCRIPTION_CHECKOUT_DELETE),
            self::SUBSCRIPTION_CHECKOUT_DELETE,
        );

        $this->transport->data($response, self::SUBSCRIPTION_CHECKOUT_DELETE);
    }

    public function subscriptionCheckout(string $checkoutId): GatewaySubscriptionCheckout
    {
        $response = $this->transport->send(fn (PendingRequest $request): Response => $request->get(self::SUBSCRIPTION_CHECKOUT_GET, ['id' => $checkoutId]), self::SUBSCRIPTION_CHECKOUT_GET);

        $data = $this->transport->data($response, self::SUBSCRIPTION_CHECKOUT_GET);
        $this->transport->ensureShape(self::SUBSCRIPTION_CHECKOUT_GET, $data, [
            'id' => ['required', Rule::in([$checkoutId])],
            ...self::CHECKOUT_STATE_RULES,
        ]);

        return $this->mapper->checkoutState($data);
    }

    public function subscriptionsOfCheckout(string $checkoutId): array
    {
        $response = $this->transport->send(fn (PendingRequest $request): Response => $request->get(self::SUBSCRIPTION_LIST, ['checkoutId' => $checkoutId]), self::SUBSCRIPTION_LIST);

        $this->transport->ensureNoMorePages($response, self::SUBSCRIPTION_LIST);

        $subscriptions = [];

        foreach ($this->transport->items($response, self::SUBSCRIPTION_LIST) as $data) {
            $subscription = $this->mapper->subscription(self::SUBSCRIPTION_LIST, $data, ['required', 'string']);

            if ($subscription->checkoutId === $checkoutId) {
                $subscriptions[] = $subscription;
            }
        }

        return $subscriptions;
    }

    // O formato da lista com as cobranças de renovação ainda não foi visto: a leitura só exige o id e o
    // status, e filtra de novo cliente e data, caso o gateway ignore os filtros. Sem data legível, não há
    // como saber se a cobrança é do período, e ela volta à parte.
    public function paidSubscriptionCheckouts(string $customerId, CarbonInterface $since): PaidSubscriptionCheckouts
    {
        $response = $this->transport->send(fn (PendingRequest $request): Response => $request->get(self::SUBSCRIPTION_CHECKOUT_LIST, [
            'customerId' => $customerId,
            'status' => AbacatePayMapper::PAID,
            'startDate' => $since->copy()->setTimezone(self::GATEWAY_TIMEZONE)->toDateString(),
        ]), self::SUBSCRIPTION_CHECKOUT_LIST);

        $this->transport->ensureNoMorePages($response, self::SUBSCRIPTION_CHECKOUT_LIST);

        $ids = [];
        $undatedIds = [];

        foreach ($this->transport->items($response, self::SUBSCRIPTION_CHECKOUT_LIST) as $data) {
            $this->transport->ensureShape(self::SUBSCRIPTION_CHECKOUT_LIST, $data, [
                'id' => ['required', 'string'],
                'status' => ['required', 'string'],
                'customerId' => ['nullable', 'string'],
            ]);

            if ($data['status'] !== AbacatePayMapper::PAID || ($data['customerId'] ?? null) !== $customerId) {
                continue;
            }

            $createdAt = $this->mapper->readableDate($data['createdAt'] ?? null);

            if ($createdAt === null) {
                $undatedIds[] = $data['id'];
            } elseif ($createdAt->greaterThanOrEqualTo($since)) {
                $ids[] = $data['id'];
            }
        }

        return new PaidSubscriptionCheckouts($ids, $undatedIds);
    }

    public function subscription(string $subscriptionId): ?GatewaySubscription
    {
        $response = $this->transport->send(fn (PendingRequest $request): Response => $request->get(self::SUBSCRIPTION_GET, ['id' => $subscriptionId]), self::SUBSCRIPTION_GET);

        if ($this->transport->missing($response, self::SUBSCRIPTION_NOT_FOUND)) {
            return null;
        }

        $data = $this->transport->data($response, self::SUBSCRIPTION_GET);
        $this->transport->ensureShape(self::SUBSCRIPTION_GET, $data, ['id' => ['required', Rule::in([$subscriptionId])]]);

        return $this->mapper->subscription(self::SUBSCRIPTION_GET, $data, ['present', 'nullable', 'string']);
    }

    public function cancelSubscription(string $subscriptionId): void
    {
        $response = $this->transport->send(
            fn (PendingRequest $request): Response => $request->post(self::SUBSCRIPTION_CANCEL, ['id' => $subscriptionId]),
            self::SUBSCRIPTION_CANCEL,
        );

        $this->transport->body($response, self::SUBSCRIPTION_CANCEL);
    }

    public function createOneTimeCheckout(OneTimeCheckoutData $checkout): GatewayCheckout
    {
        $response = $this->transport->send(fn (PendingRequest $request): Response => $request->post(self::CHECKOUT_CREATE, [
            'items' => [['id' => $checkout->productId, 'quantity' => 1]],
            'customerId' => $checkout->customerId,
            'returnUrl' => $checkout->returnUrl,
            'completionUrl' => $checkout->returnUrl,
            'methods' => [self::CARD, self::PIX],
            'card' => ['maxInstallments' => 1],
            'metadata' => $checkout->metadata,
        ]), self::CHECKOUT_CREATE);

        $data = $this->transport->data($response, self::CHECKOUT_CREATE);
        $this->transport->ensureShape(self::CHECKOUT_CREATE, $data, [
            'id' => ['required', 'string'],
            'url' => ['required', 'string', 'url:https'],
            'status' => ['required', Rule::in([AbacatePayMapper::PENDING])],
            'frequency' => ['required', Rule::in([self::ONE_TIME])],
            'amount' => ['required', 'integer:strict', Rule::in([$checkout->amountCents])],
            'customerId' => ['required', Rule::in([$checkout->customerId])],
        ]);

        return new GatewayCheckout($data['id'], $data['url']);
    }

    public function oneTimeCheckout(string $checkoutId): GatewaySubscriptionCheckout
    {
        $response = $this->transport->send(fn (PendingRequest $request): Response => $request->get(self::CHECKOUT_GET, ['id' => $checkoutId]), self::CHECKOUT_GET);

        $data = $this->transport->data($response, self::CHECKOUT_GET);
        $this->transport->ensureShape(self::CHECKOUT_GET, $data, [
            'id' => ['required', Rule::in([$checkoutId])],
            'frequency' => ['required', Rule::in([self::ONE_TIME])],
            ...self::CHECKOUT_STATE_RULES,
        ]);

        return $this->mapper->checkoutState($data);
    }

    // A resposta não traz devMode: o ambiente já foi conferido na assinatura que ela altera.
    public function changeSubscriptionPlan(string $subscriptionId, string $productId): string
    {
        $response = $this->transport->send(fn (PendingRequest $request): Response => $request->post(self::SUBSCRIPTION_CHANGE_PLAN, [
            'id' => $subscriptionId,
            'productId' => $productId,
            'quantity' => 1,
        ]), self::SUBSCRIPTION_CHANGE_PLAN);

        $data = $this->transport->body($response, self::SUBSCRIPTION_CHANGE_PLAN);
        $this->transport->ensureShape(self::SUBSCRIPTION_CHANGE_PLAN, $data, [
            'id' => ['required', 'string'],
            'subscriptionId' => ['required', Rule::in([$subscriptionId])],
            'productId' => ['required', Rule::in([$productId])],
        ]);

        return $data['id'];
    }
}
