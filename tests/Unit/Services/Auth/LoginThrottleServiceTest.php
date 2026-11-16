<?php

declare(strict_types=1);

use App\Repositories\Contracts\LoginAuditLogRepositoryInterface;
use App\Services\Auth\LoginThrottleService;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Tests\Support\InMemoryLoginAuditLogRepository;

const THROTTLE_IP = '203.0.113.10';

const THROTTLE_OTHER_IP = '198.51.100.7';

/** Erros suficientes para completar o limiar e abrir uma nova espera. */
function failUntilWait(LoginThrottleService $service, string $email, string $ip = THROTTLE_IP): void
{
    for ($i = 0; $i < 5; $i++) {
        $service->recordFailure($email, $ip);
    }
}

/** Segundos de espera que a recusa anuncia no Retry-After, ou zero quando a tentativa passa. */
function throttleWaitSeconds(LoginThrottleService $service, string $email, string $ip = THROTTLE_IP): int
{
    try {
        $service->ensureNotWaiting($email, $ip);
    } catch (ThrottleRequestsException $e) {
        return (int) $e->getHeaders()['Retry-After'];
    }

    return 0;
}

/** Abre uma espera, devolve quanto ela dura e avança o relógio até o fim dela. */
function nextWaitSeconds(LoginThrottleService $service, string $email): int
{
    failUntilWait($service, $email);

    $seconds = throttleWaitSeconds($service, $email);

    test()->travel($seconds)->seconds();

    return $seconds;
}

beforeEach(function (): void {
    // Sem trait de banco aqui: a trilha real gravaria linhas que nenhum rollback desfaz.
    app()->instance(LoginAuditLogRepositoryInterface::class, new InMemoryLoginAuditLogRepository);

    $this->throttle = app(LoginThrottleService::class);

    test()->freezeTime();
});

// ─── Limiar de erros ──────────────────────────────────────────────────────────

it('não abre espera e deixa passar a tentativa antes de completar cinco erros na conta', function (): void {
    for ($i = 0; $i < 4; $i++) {
        $this->throttle->recordFailure('conta@luxclin.app.br', THROTTLE_IP);
    }

    expect(throttleWaitSeconds($this->throttle, 'conta@luxclin.app.br'))->toBe(0);
    expect(fn () => $this->throttle->ensureNotWaiting('conta@luxclin.app.br', THROTTLE_IP))->not->toThrow(ThrottleRequestsException::class);
});

it('abre espera de 60 segundos ao completar cinco erros e recusa a tentativa seguinte anunciando no Retry-After os segundos que ainda faltam', function (): void {
    failUntilWait($this->throttle, 'conta@luxclin.app.br');

    expect(throttleWaitSeconds($this->throttle, 'conta@luxclin.app.br'))->toBe(60);

    test()->travel(20)->seconds();

    try {
        $this->throttle->ensureNotWaiting('conta@luxclin.app.br', THROTTLE_IP);
    } catch (ThrottleRequestsException $e) {
        expect($e->getHeaders()['Retry-After'])->toBe('40');

        return;
    }

    $this->fail('A espera aberta deveria ter recusado a tentativa.');
});

// ─── Passagem do tempo ────────────────────────────────────────────────────────

it('libera a conta assim que a espera termina', function (): void {
    failUntilWait($this->throttle, 'conta@luxclin.app.br');

    test()->travel(60)->seconds();

    expect(throttleWaitSeconds($this->throttle, 'conta@luxclin.app.br'))->toBe(0);
    expect(fn () => $this->throttle->ensureNotWaiting('conta@luxclin.app.br', THROTTLE_IP))->not->toThrow(ThrottleRequestsException::class);
});

it('devolve a cota cheia de tentativas depois da espera cumprida', function (): void {
    failUntilWait($this->throttle, 'conta@luxclin.app.br');
    test()->travel(60)->seconds();

    for ($i = 0; $i < 4; $i++) {
        $this->throttle->recordFailure('conta@luxclin.app.br', THROTTLE_IP);
    }

    expect(throttleWaitSeconds($this->throttle, 'conta@luxclin.app.br'))->toBe(0);
});

// ─── Esperas repetidas dobram o intervalo ─────────────────────────────────────

it('dobra o intervalo a cada nova espera da mesma conta sem passar do teto de 900 segundos', function (): void {
    $intervalos = [];

    for ($i = 0; $i < 5; $i++) {
        $intervalos[] = nextWaitSeconds($this->throttle, 'conta@luxclin.app.br');
    }

    expect($intervalos)->toBe([60, 120, 240, 480, 900]);
});

it('recomeça do intervalo inicial numa conta que nunca esperou e não conta na conta alheia os erros de outra conta', function (): void {
    nextWaitSeconds($this->throttle, 'conta@luxclin.app.br');
    nextWaitSeconds($this->throttle, 'conta@luxclin.app.br');
    failUntilWait($this->throttle, 'conta@luxclin.app.br');

    expect(throttleWaitSeconds($this->throttle, 'outra@luxclin.app.br'))->toBe(0);
    expect(fn () => $this->throttle->ensureNotWaiting('outra@luxclin.app.br', THROTTLE_IP))->not->toThrow(ThrottleRequestsException::class);

    failUntilWait($this->throttle, 'estreante@luxclin.app.br');

    expect(throttleWaitSeconds($this->throttle, 'estreante@luxclin.app.br'))->toBe(60);
});

// ─── Sucesso zera o acumulado ─────────────────────────────────────────────────

it('zera a contagem de erros da conta ao limpar', function (): void {
    for ($i = 0; $i < 4; $i++) {
        $this->throttle->recordFailure('conta@luxclin.app.br', THROTTLE_IP);
    }

    $this->throttle->clear('conta@luxclin.app.br');

    for ($i = 0; $i < 4; $i++) {
        $this->throttle->recordFailure('conta@luxclin.app.br', THROTTLE_IP);
    }

    expect(throttleWaitSeconds($this->throttle, 'conta@luxclin.app.br'))->toBe(0);
});

it('encerra a espera em curso e esquece as esperas anteriores da conta ao limpar', function (): void {
    nextWaitSeconds($this->throttle, 'conta@luxclin.app.br');
    nextWaitSeconds($this->throttle, 'conta@luxclin.app.br');
    failUntilWait($this->throttle, 'conta@luxclin.app.br');

    $this->throttle->clear('conta@luxclin.app.br');

    expect(throttleWaitSeconds($this->throttle, 'conta@luxclin.app.br'))->toBe(0);

    failUntilWait($this->throttle, 'conta@luxclin.app.br');

    expect(throttleWaitSeconds($this->throttle, 'conta@luxclin.app.br'))->toBe(60);
});

it('não mexe na espera de outra conta ao limpar', function (): void {
    failUntilWait($this->throttle, 'conta@luxclin.app.br');

    $this->throttle->clear('outra@luxclin.app.br');

    expect(throttleWaitSeconds($this->throttle, 'conta@luxclin.app.br'))->toBe(60);
});

// ─── E-mail normalizado ───────────────────────────────────────────────────────

it('soma na mesma conta os erros escritos com caixa e espaços diferentes', function (): void {
    foreach ([
        'Conta@Luxclin.app.br',
        '  conta@luxclin.app.br  ',
        'CONTA@LUXCLIN.APP.BR',
        'conta@luxclin.app.br',
        ' ConTa@LuxClin.app.br',
    ] as $variacao) {
        $this->throttle->recordFailure($variacao, THROTTLE_IP);
    }

    expect(throttleWaitSeconds($this->throttle, 'conta@luxclin.app.br'))->toBe(60);
});

// ─── Limiares vindos da configuração ──────────────────────────────────────────

it('respeita o limiar de erros configurado', function (): void {
    config(['auth.login_throttle.max_attempts' => 3]);

    for ($i = 0; $i < 2; $i++) {
        $this->throttle->recordFailure('conta@luxclin.app.br', THROTTLE_IP);
    }
    expect(throttleWaitSeconds($this->throttle, 'conta@luxclin.app.br'))->toBe(0);

    $this->throttle->recordFailure('conta@luxclin.app.br', THROTTLE_IP);

    expect(throttleWaitSeconds($this->throttle, 'conta@luxclin.app.br'))->toBeGreaterThan(0);
});

it('respeita o intervalo inicial configurado', function (): void {
    config(['auth.login_throttle.initial_backoff_seconds' => 30]);

    failUntilWait($this->throttle, 'conta@luxclin.app.br');

    expect(throttleWaitSeconds($this->throttle, 'conta@luxclin.app.br'))->toBe(30);
});

it('respeita o teto de espera configurado', function (): void {
    config(['auth.login_throttle.max_backoff_seconds' => 100]);

    $intervalos = [
        nextWaitSeconds($this->throttle, 'conta@luxclin.app.br'),
        nextWaitSeconds($this->throttle, 'conta@luxclin.app.br'),
    ];

    expect($intervalos)->toBe([60, 100]);
});

// ─── Janela dos erros ─────────────────────────────────────────────────────────

it('esquece os erros que ficaram para trás da janela de contagem', function (): void {
    for ($i = 0; $i < 4; $i++) {
        $this->throttle->recordFailure('conta@luxclin.app.br', THROTTLE_IP);
    }

    test()->travel(901)->seconds();

    for ($i = 0; $i < 4; $i++) {
        $this->throttle->recordFailure('conta@luxclin.app.br', THROTTLE_IP);
    }

    expect(throttleWaitSeconds($this->throttle, 'conta@luxclin.app.br'))->toBe(0);
});

// ─── Escopo da espera: e-mail e IP ────────────────────────────────────────────

it('abre a espera só para o IP que errou, deixando a mesma conta passar por outro IP', function (): void {
    failUntilWait($this->throttle, 'conta@luxclin.app.br', THROTTLE_IP);

    expect(throttleWaitSeconds($this->throttle, 'conta@luxclin.app.br', THROTTLE_IP))->toBe(60)
        ->and(throttleWaitSeconds($this->throttle, 'conta@luxclin.app.br', THROTTLE_OTHER_IP))->toBe(0);
});

it('abre a espera da conta em qualquer IP ao completar o teto de erros por e-mail configurado', function (): void {
    config(['auth.login_throttle.email_max_attempts' => 8]);

    for ($i = 1; $i <= 7; $i++) {
        $this->throttle->recordFailure('conta@luxclin.app.br', '203.0.113.'.(100 + $i));
    }

    expect(throttleWaitSeconds($this->throttle, 'conta@luxclin.app.br', THROTTLE_OTHER_IP))->toBe(0);

    $this->throttle->recordFailure('conta@luxclin.app.br', '203.0.113.200');

    expect(throttleWaitSeconds($this->throttle, 'conta@luxclin.app.br', THROTTLE_OTHER_IP))->toBeGreaterThan(0);
});
