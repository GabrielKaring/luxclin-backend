<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

const PROXY_FORGOT_URL = '/api/v1/auth/forgot-password';

const PROXY_ORIGIN_URL = '/_test/request-origin';

/**
 * Endereço reservado para documentação (RFC 5737), portanto jamais legítimo
 * como proxy do BFF: é a origem "de fora" usada para forjar cabeçalhos.
 */
const PROXY_UNTRUSTED_ORIGIN = '203.0.113.5';

/**
 * Um endereço que a aplicação de fato confia, lido da configuração — é o que
 * caracteriza "requisição vinda do BFF" no contrato.
 */
function trustedProxyAddress(): string
{
    $addresses = array_values(array_filter(
        array_map('strval', (array) config('app.trusted_proxies')),
        fn (string $address): bool => filter_var($address, FILTER_VALIDATE_IP) !== false,
    ));

    expect($addresses)->not->toBeEmpty();

    return $addresses[0];
}

/**
 * @param  array<string, string>  $headers
 */
function proxiedForgot(string $remoteAddr, string $email, array $headers = []): TestResponse
{
    return test()
        ->withServerVariables(['REMOTE_ADDR' => $remoteAddr])
        ->withHeaders($headers)
        ->postJson(PROXY_FORGOT_URL, ['email' => $email]);
}

/**
 * Cada solicitação usa um e-mail alvo próprio: o teto por e-mail (10/h) é outro
 * limite, e deixá-lo entrar em cena confundiria a causa do 429 sob teste.
 */
function forgotFromClient(string $remoteAddr, ?string $forwardedFor, int $attempt): TestResponse
{
    $alvo = substr(hash('sha256', $remoteAddr.'|'.($forwardedFor ?? '').'|'.$attempt), 0, 16);

    return proxiedForgot(
        $remoteAddr,
        "alvo-{$alvo}@clinica.com",
        $forwardedFor === null ? [] : ['X-Forwarded-For' => $forwardedFor],
    );
}

function exhaustMinuteQuota(string $remoteAddr, ?string $forwardedFor): void
{
    foreach (range(1, 5) as $attempt) {
        forgotFromClient($remoteAddr, $forwardedFor, $attempt)->assertOk();
    }
}

beforeEach(function (): void {
    Notification::fake();

    Route::middleware('api')->get(PROXY_ORIGIN_URL, fn (Request $request): array => [
        'ip' => $request->ip(),
        'host' => $request->getHost(),
        'root' => $request->root(),
        'signed_photo_url' => URL::temporarySignedRoute(
            'clinical.photos.serve',
            now()->addHour(),
            ['photo' => 1, 'variant' => 'full'],
        ),
    ]);
});

// ─── Cota por minuto contada pelo cliente atrás do proxy confiável ───────────

it('atende cinco solicitações do cliente informado pelo proxy confiável e barra a sexta', function (): void {
    $proxy = trustedProxyAddress();

    exhaustMinuteQuota($proxy, '198.51.100.10');

    $barrada = forgotFromClient($proxy, '198.51.100.10', 6);

    $barrada->assertStatus(429)
        ->assertJsonPath('error', true)
        ->assertJsonPath('code', 'TOO_MANY_REQUESTS');
});

it('não deixa o teto de um cliente alcançar outro cliente atrás do mesmo proxy confiável', function (): void {
    $proxy = trustedProxyAddress();

    exhaustMinuteQuota($proxy, '198.51.100.10');
    forgotFromClient($proxy, '198.51.100.10', 6)->assertStatus(429);

    forgotFromClient($proxy, '198.51.100.11', 1)->assertOk();
});

it('volta a atender o cliente atrás do proxy confiável depois de virado o minuto', function (): void {
    $proxy = trustedProxyAddress();

    exhaustMinuteQuota($proxy, '198.51.100.10');
    forgotFromClient($proxy, '198.51.100.10', 6)->assertStatus(429);

    $this->travel(61)->seconds();

    forgotFromClient($proxy, '198.51.100.10', 7)->assertOk();
});

it('conta o cliente da ponta da cadeia quando o proxy confiável encaminha vários saltos', function (): void {
    $proxy = trustedProxyAddress();

    foreach (range(1, 5) as $attempt) {
        forgotFromClient($proxy, "198.51.100.20, {$proxy}", $attempt)->assertOk();
    }

    forgotFromClient($proxy, "198.51.100.20, {$proxy}", 6)->assertStatus(429);

    forgotFromClient($proxy, "198.51.100.21, {$proxy}", 1)->assertOk();
});

// ─── Origem não confiável não escolhe o próprio balde ────────────────────────

it('ignora o X-Forwarded-For forjado por origem não confiável, somando tudo no mesmo teto', function (): void {
    expect((array) config('app.trusted_proxies'))->not->toContain(PROXY_UNTRUSTED_ORIGIN);

    foreach (range(1, 5) as $attempt) {
        forgotFromClient(PROXY_UNTRUSTED_ORIGIN, "198.51.100.{$attempt}", $attempt)->assertOk();
    }

    forgotFromClient(PROXY_UNTRUSTED_ORIGIN, '198.51.100.200', 6)
        ->assertStatus(429)
        ->assertJsonPath('code', 'TOO_MANY_REQUESTS');
});

it('barra a origem não confiável que já esgotou a cota mesmo quando ela para de mandar o cabeçalho', function (): void {
    expect((array) config('app.trusted_proxies'))->not->toContain(PROXY_UNTRUSTED_ORIGIN);

    exhaustMinuteQuota(PROXY_UNTRUSTED_ORIGIN, '198.51.100.10');

    forgotFromClient(PROXY_UNTRUSTED_ORIGIN, null, 6)->assertStatus(429);
});

it('mantém cotas separadas para origens não confiáveis distintas que forjam o mesmo X-Forwarded-For', function (): void {
    exhaustMinuteQuota(PROXY_UNTRUSTED_ORIGIN, '198.51.100.10');
    forgotFromClient(PROXY_UNTRUSTED_ORIGIN, '198.51.100.10', 6)->assertStatus(429);

    forgotFromClient('203.0.113.6', '198.51.100.10', 1)->assertOk();
});

// ─── Host da requisição fora do alcance de quem chama ────────────────────────

it('mantém o host da requisição quando o proxy confiável encaminha X-Forwarded-Host forjado', function (): void {
    $proxy = trustedProxyAddress();

    $response = test()
        ->withServerVariables(['REMOTE_ADDR' => $proxy])
        ->withHeaders([
            'X-Forwarded-For' => '198.51.100.10',
            'X-Forwarded-Host' => 'evil.com',
        ])
        ->getJson(PROXY_ORIGIN_URL)
        ->assertOk();

    // O proxy está mesmo sendo confiado nesta requisição — sem isso, o host
    // preservado não diria nada sobre o cabeçalho ter sido recusado.
    $root = rtrim((string) config('app.url'), '/');

    expect($response->json('ip'))->toBe('198.51.100.10')
        ->and($response->json('host'))->toBe(parse_url($root, PHP_URL_HOST))
        ->and($response->json('root'))->toBe($root);
});

it('assina a URL da foto clínica na raiz da própria aplicação, ignorando o X-Forwarded-Host forjado', function (): void {
    $proxy = trustedProxyAddress();

    $response = test()
        ->withServerVariables(['REMOTE_ADDR' => $proxy])
        ->withHeaders([
            'X-Forwarded-For' => '198.51.100.10',
            'X-Forwarded-Host' => 'evil.com',
        ])
        ->getJson(PROXY_ORIGIN_URL)
        ->assertOk();

    $url = (string) $response->json('signed_photo_url');

    expect(parse_url($url, PHP_URL_HOST))->toBe('localhost')
        ->and($url)->not->toContain('evil.com');
});

it('mantém o host da requisição quando a origem não confiável forja o X-Forwarded-Host', function (): void {
    $response = test()
        ->withServerVariables(['REMOTE_ADDR' => PROXY_UNTRUSTED_ORIGIN])
        ->withHeaders(['X-Forwarded-Host' => 'evil.com'])
        ->getJson(PROXY_ORIGIN_URL)
        ->assertOk();

    expect($response->json('host'))->toBe('localhost')
        ->and($response->json('ip'))->toBe(PROXY_UNTRUSTED_ORIGIN);
});
