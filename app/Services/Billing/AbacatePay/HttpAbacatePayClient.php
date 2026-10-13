<?php

declare(strict_types=1);

namespace App\Services\Billing\AbacatePay;

use App\DTOs\Billing\GatewayCheckout;
use App\DTOs\Billing\GatewayCustomerData;
use App\DTOs\Billing\GatewayProduct;
use App\DTOs\Billing\GatewayProductData;
use App\DTOs\Billing\GatewaySubscription;
use App\DTOs\Billing\GatewaySubscriptionCheckout;
use App\DTOs\Billing\SubscriptionCheckoutData;
use App\Enums\BillingInterval;
use App\Enums\PaymentMethod;
use App\Exceptions\PaymentGatewayUnavailableException;
use App\Services\Billing\Contracts\PaymentGatewayInterface;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class HttpAbacatePayClient implements PaymentGatewayInterface
{
    private const PRODUCT_GET = '/products/get';

    private const PRODUCT_CREATE = '/products/create';

    private const CUSTOMER_CREATE = '/customers/create';

    private const SUBSCRIPTION_CHECKOUT_CREATE = '/subscriptions/create';

    private const SUBSCRIPTION_CHECKOUT_DELETE = '/subscriptions/checkouts/delete';

    private const SUBSCRIPTION_CHECKOUT_GET = '/subscriptions/checkouts/get';

    private const SUBSCRIPTION_LIST = '/subscriptions/list';

    private const SUBSCRIPTION_CANCEL = '/subscriptions/cancel';

    private const CURRENCY = 'BRL';

    private const CARD = 'CARD';

    private const PENDING = 'PENDING';

    private const PAID = 'PAID';

    private const ACTIVE = 'ACTIVE';

    private const PRODUCT_NOT_FOUND = 'Product not found';

    public function findProduct(string $externalId): ?GatewayProduct
    {
        $response = $this->send(fn (PendingRequest $request): Response => $request->get(self::PRODUCT_GET, ['externalId' => $externalId]), self::PRODUCT_GET);

        if ($this->productMissing($response)) {
            return null;
        }

        return $this->product(self::PRODUCT_GET, $this->data($response, self::PRODUCT_GET), $externalId);
    }

    public function createProduct(GatewayProductData $product): GatewayProduct
    {
        $response = $this->send(fn (PendingRequest $request): Response => $request->post(self::PRODUCT_CREATE, [
            'externalId' => $product->externalId,
            'name' => $product->name,
            'price' => $product->amountCents,
            'currency' => self::CURRENCY,
            'cycle' => $this->cycle($product->interval),
        ]), self::PRODUCT_CREATE);

        return $this->product(self::PRODUCT_CREATE, $this->data($response, self::PRODUCT_CREATE), $product->externalId);
    }

    public function customerId(GatewayCustomerData $customer): string
    {
        $response = $this->send(fn (PendingRequest $request): Response => $request->post(self::CUSTOMER_CREATE, [
            'email' => $customer->email,
            'taxId' => $customer->taxId,
            'name' => $customer->name,
        ]), self::CUSTOMER_CREATE);

        $data = $this->data($response, self::CUSTOMER_CREATE);
        $this->ensureShape(self::CUSTOMER_CREATE, $data, ['id' => ['required', 'string']]);

        return $data['id'];
    }

    public function createSubscriptionCheckout(SubscriptionCheckoutData $checkout): GatewayCheckout
    {
        $response = $this->send(fn (PendingRequest $request): Response => $request->post(self::SUBSCRIPTION_CHECKOUT_CREATE, [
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

        $data = $this->data($response, self::SUBSCRIPTION_CHECKOUT_CREATE);
        $this->ensureShape(self::SUBSCRIPTION_CHECKOUT_CREATE, $data, [
            'id' => ['required', 'string'],
            'url' => ['required', 'string', 'url:https'],
            'status' => ['required', Rule::in([self::PENDING])],
            'amount' => ['required', 'integer:strict', Rule::in([$checkout->amountCents])],
            'customerId' => ['required', Rule::in([$checkout->customerId])],
        ]);

        return new GatewayCheckout($data['id'], $data['url']);
    }

    public function deleteSubscriptionCheckout(string $checkoutId): void
    {
        $response = $this->send(
            fn (PendingRequest $request): Response => $request->withQueryParameters(['id' => $checkoutId])->post(self::SUBSCRIPTION_CHECKOUT_DELETE),
            self::SUBSCRIPTION_CHECKOUT_DELETE,
        );

        $this->data($response, self::SUBSCRIPTION_CHECKOUT_DELETE);
    }

    public function subscriptionCheckout(string $checkoutId): GatewaySubscriptionCheckout
    {
        $response = $this->send(fn (PendingRequest $request): Response => $request->get(self::SUBSCRIPTION_CHECKOUT_GET, ['id' => $checkoutId]), self::SUBSCRIPTION_CHECKOUT_GET);

        $data = $this->data($response, self::SUBSCRIPTION_CHECKOUT_GET);
        $this->ensureShape(self::SUBSCRIPTION_CHECKOUT_GET, $data, [
            'id' => ['required', Rule::in([$checkoutId])],
            'status' => ['required', 'string'],
            'amount' => ['required', 'integer:strict'],
            'paidAmount' => ['present', 'nullable', 'integer:strict'],
            'customerId' => ['required', 'string'],
            'items' => ['required', 'array', 'list'],
            'items.*.id' => ['required', 'string'],
            'receiptUrl' => ['nullable', 'string'],
        ]);

        return new GatewaySubscriptionCheckout(
            $data['id'],
            $data['status'] === self::PAID,
            $data['status'] === self::PENDING,
            $data['amount'],
            $data['paidAmount'],
            $data['customerId'],
            array_column($data['items'], 'id'),
            $data['receiptUrl'] ?? null,
        );
    }

    public function subscriptionsOfCheckout(string $checkoutId): array
    {
        $response = $this->send(fn (PendingRequest $request): Response => $request->get(self::SUBSCRIPTION_LIST, ['checkoutId' => $checkoutId]), self::SUBSCRIPTION_LIST);

        if ($response->successful() && $response->json('pagination.hasMore') === true) {
            throw PaymentGatewayUnavailableException::unexpectedPage(self::SUBSCRIPTION_LIST);
        }

        $subscriptions = [];

        foreach ($this->items($response, self::SUBSCRIPTION_LIST) as $data) {
            $this->ensureShape(self::SUBSCRIPTION_LIST, $data, [
                'id' => ['required', 'string'],
                'checkoutId' => ['required', 'string'],
                'customerId' => ['required', 'string'],
                'amount' => ['required', 'integer:strict'],
                'status' => ['required', 'string'],
                'method' => ['nullable', 'string'],
                'createdAt' => ['required', 'date'],
            ]);

            if ($data['checkoutId'] !== $checkoutId) {
                continue;
            }

            $subscriptions[] = new GatewaySubscription(
                $data['id'],
                $data['checkoutId'],
                $data['customerId'],
                $data['amount'],
                $data['status'] === self::ACTIVE,
                PaymentMethod::tryFrom(strtolower((string) ($data['method'] ?? ''))),
                CarbonImmutable::parse($data['createdAt'])->utc(),
            );
        }

        return $subscriptions;
    }

    public function cancelSubscription(string $subscriptionId): void
    {
        $response = $this->send(
            fn (PendingRequest $request): Response => $request->post(self::SUBSCRIPTION_CANCEL, ['id' => $subscriptionId]),
            self::SUBSCRIPTION_CANCEL,
        );

        $this->body($response, self::SUBSCRIPTION_CANCEL);
    }

    private function send(callable $call, string $route): Response
    {
        $key = (string) config('services.abacatepay.key');

        if ($key === '') {
            throw PaymentGatewayUnavailableException::notConfigured($route);
        }

        $timeout = (int) config('services.abacatepay.timeout');

        try {
            return $call(Http::baseUrl((string) config('services.abacatepay.url'))
                ->withToken($key)
                ->acceptJson()
                ->asJson()
                ->withoutRedirecting()
                ->connectTimeout($timeout)
                ->timeout($timeout));
        } catch (ConnectionException) {
            throw PaymentGatewayUnavailableException::unreachable($route);
        }
    }

    private function data(Response $response, string $route): array
    {
        $data = $this->body($response, $route);
        $this->ensureEnvironment($data, $route);

        return $data;
    }

    private function items(Response $response, string $route): array
    {
        $items = $this->body($response, $route);

        if (! array_is_list($items)) {
            throw PaymentGatewayUnavailableException::malformedBody($route);
        }

        foreach ($items as $item) {
            if (! is_array($item)) {
                throw PaymentGatewayUnavailableException::malformedBody($route);
            }

            $this->ensureEnvironment($item, $route);
        }

        return $items;
    }

    private function body(Response $response, string $route): array
    {
        $body = $response->json();
        $error = is_array($body) ? ($body['error'] ?? null) : null;

        if (! $response->successful() || ! is_array($body) || ($body['success'] ?? null) !== true) {
            throw PaymentGatewayUnavailableException::respondedWith($response->status(), $route, $error);
        }

        if (! is_array($body['data'] ?? null)) {
            throw PaymentGatewayUnavailableException::malformedBody($route);
        }

        return $body['data'];
    }

    private function ensureEnvironment(array $data, string $route): void
    {
        if (($data['devMode'] ?? null) !== (bool) config('services.abacatepay.dev_mode')) {
            throw PaymentGatewayUnavailableException::wrongEnvironment($route);
        }
    }

    private function productMissing(Response $response): bool
    {
        if ($response->notFound()) {
            return true;
        }

        return $response->badRequest()
            && $response->json('success') === false
            && $response->json('error') === self::PRODUCT_NOT_FOUND;
    }

    private function product(string $route, array $data, string $externalId): GatewayProduct
    {
        $this->ensureShape($route, $data, [
            'id' => ['required', 'string'],
            'externalId' => ['required', Rule::in([$externalId])],
            'price' => ['required', 'integer:strict'],
            'cycle' => ['present', 'nullable', 'string'],
        ]);

        return new GatewayProduct($data['id'], $data['price'], $this->interval($data['cycle']));
    }

    private function ensureShape(string $route, array $data, array $rules): void
    {
        if (Validator::make($data, $rules)->fails()) {
            throw PaymentGatewayUnavailableException::malformedBody($route);
        }
    }

    private function cycle(BillingInterval $interval): string
    {
        return match ($interval) {
            BillingInterval::Monthly => 'MONTHLY',
            BillingInterval::Annual => 'ANNUALLY',
        };
    }

    private function interval(?string $cycle): ?BillingInterval
    {
        foreach (BillingInterval::cases() as $interval) {
            if ($this->cycle($interval) === $cycle) {
                return $interval;
            }
        }

        return null;
    }
}
