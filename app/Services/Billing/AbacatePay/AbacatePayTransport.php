<?php

declare(strict_types=1);

namespace App\Services\Billing\AbacatePay;

use App\Exceptions\PaymentGatewayUnavailableException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;

class AbacatePayTransport
{
    public function send(callable $call, string $route): Response
    {
        $key = (string) config('services.abacatepay.key');

        if ($key === '') {
            throw PaymentGatewayUnavailableException::notConfigured($route);
        }

        $timeout = (int) config('services.abacatepay.timeout');

        try {
            return $call($this->request($key, $timeout));
        } catch (ConnectionException) {
            throw PaymentGatewayUnavailableException::unreachable($route);
        }
    }

    public function data(Response $response, string $route): array
    {
        $data = $this->body($response, $route);
        $this->ensureEnvironment($data, $route);

        return $data;
    }

    public function items(Response $response, string $route): array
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

    public function body(Response $response, string $route): array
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

    public function missing(Response $response, string $error): bool
    {
        if ($response->notFound()) {
            return true;
        }

        return $response->badRequest()
            && $response->json('success') === false
            && $response->json('error') === $error;
    }

    public function ensureNoMorePages(Response $response, string $route): void
    {
        if ($response->successful() && $response->json('pagination.hasMore') === true) {
            throw PaymentGatewayUnavailableException::unexpectedPage($route);
        }
    }

    public function ensureShape(string $route, array $data, array $rules): void
    {
        if (Validator::make($data, $rules)->fails()) {
            throw PaymentGatewayUnavailableException::malformedBody($route);
        }
    }

    private function request(string $key, int $timeout): PendingRequest
    {
        return Http::baseUrl((string) config('services.abacatepay.url'))
            ->withToken($key)
            ->acceptJson()
            ->asJson()
            ->withoutRedirecting()
            ->connectTimeout($timeout)
            ->timeout($timeout);
    }

    private function ensureEnvironment(array $data, string $route): void
    {
        if (($data['devMode'] ?? null) !== (bool) config('services.abacatepay.dev_mode')) {
            throw PaymentGatewayUnavailableException::wrongEnvironment($route);
        }
    }
}
