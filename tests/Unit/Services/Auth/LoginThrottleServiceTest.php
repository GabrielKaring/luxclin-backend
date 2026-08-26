<?php

declare(strict_types=1);

use App\Repositories\Contracts\LoginAuditLogRepositoryInterface;
use App\Services\Auth\LoginThrottleService;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Tests\Support\InMemoryLoginAuditLogRepository;

/** Erros suficientes para completar o limiar e abrir uma nova espera. */
function failUntilWait(LoginThrottleService $service, string $email): void
{
    for ($i = 0; $i < 5; $i++) {
        $service->recordFailure($email);
    }
}

/** Abre uma espera, devolve quanto ela dura e avança o relógio até o fim dela. */
function nextWaitSeconds(LoginThrottleService $service, string $email): int
{
    failUntilWait($service, $email);

    $seconds = $service->remainingWaitSeconds($email);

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

it('não abre espera antes de completar cinco erros na conta', function (): void {
    for ($i = 0; $i < 4; $i++) {
        $this->throttle->recordFailure('conta@luxclin.com');
    }

    expect($this->throttle->remainingWaitSeconds('conta@luxclin.com'))->toBe(0);
});

it('deixa passar a tentativa enquanto não há espera aberta', function (): void {
    for ($i = 0; $i < 4; $i++) {
        $this->throttle->recordFailure('conta@luxclin.com');
    }

    expect(fn () => $this->throttle->ensureNotWaiting('conta@luxclin.com'))->not->toThrow(ThrottleRequestsException::class);
});

it('abre espera de 60 segundos ao completar cinco erros', function (): void {
    failUntilWait($this->throttle, 'conta@luxclin.com');

    expect($this->throttle->remainingWaitSeconds('conta@luxclin.com'))->toBe(60);
});

it('recusa a tentativa seguinte enquanto a espera durar', function (): void {
    failUntilWait($this->throttle, 'conta@luxclin.com');

    expect(fn () => $this->throttle->ensureNotWaiting('conta@luxclin.com'))->toThrow(ThrottleRequestsException::class);
});

it('anuncia no Retry-After da recusa os segundos que ainda faltam', function (): void {
    failUntilWait($this->throttle, 'conta@luxclin.com');

    test()->travel(20)->seconds();

    try {
        $this->throttle->ensureNotWaiting('conta@luxclin.com');
    } catch (ThrottleRequestsException $e) {
        expect($e->getHeaders()['Retry-After'])->toBe('40');

        return;
    }

    $this->fail('A espera aberta deveria ter recusado a tentativa.');
});

// ─── Passagem do tempo ────────────────────────────────────────────────────────

it('encurta a espera restante conforme o tempo passa', function (): void {
    failUntilWait($this->throttle, 'conta@luxclin.com');

    test()->travel(45)->seconds();

    expect($this->throttle->remainingWaitSeconds('conta@luxclin.com'))->toBe(15);
});

it('libera a conta assim que a espera termina', function (): void {
    failUntilWait($this->throttle, 'conta@luxclin.com');

    test()->travel(60)->seconds();

    expect($this->throttle->remainingWaitSeconds('conta@luxclin.com'))->toBe(0);
    expect(fn () => $this->throttle->ensureNotWaiting('conta@luxclin.com'))->not->toThrow(ThrottleRequestsException::class);
});

it('devolve a cota cheia de tentativas depois da espera cumprida', function (): void {
    failUntilWait($this->throttle, 'conta@luxclin.com');
    test()->travel(60)->seconds();

    for ($i = 0; $i < 4; $i++) {
        $this->throttle->recordFailure('conta@luxclin.com');
    }

    expect($this->throttle->remainingWaitSeconds('conta@luxclin.com'))->toBe(0);
});

// ─── Esperas repetidas dobram o intervalo ─────────────────────────────────────

it('dobra o intervalo a cada nova espera da mesma conta', function (): void {
    $intervalos = [
        nextWaitSeconds($this->throttle, 'conta@luxclin.com'),
        nextWaitSeconds($this->throttle, 'conta@luxclin.com'),
        nextWaitSeconds($this->throttle, 'conta@luxclin.com'),
    ];

    expect($intervalos)->toBe([60, 120, 240]);
});

it('não deixa o intervalo passar do teto de 900 segundos', function (): void {
    $intervalos = [];

    for ($i = 0; $i < 5; $i++) {
        $intervalos[] = nextWaitSeconds($this->throttle, 'conta@luxclin.com');
    }

    expect($intervalos)->toBe([60, 120, 240, 480, 900]);
});

it('recomeça do intervalo inicial numa conta que nunca esperou', function (): void {
    nextWaitSeconds($this->throttle, 'conta@luxclin.com');
    nextWaitSeconds($this->throttle, 'conta@luxclin.com');

    failUntilWait($this->throttle, 'estreante@luxclin.com');

    expect($this->throttle->remainingWaitSeconds('estreante@luxclin.com'))->toBe(60);
});

// ─── Sucesso zera o acumulado ─────────────────────────────────────────────────

it('zera a contagem de erros da conta ao limpar', function (): void {
    for ($i = 0; $i < 4; $i++) {
        $this->throttle->recordFailure('conta@luxclin.com');
    }

    $this->throttle->clear('conta@luxclin.com');

    for ($i = 0; $i < 4; $i++) {
        $this->throttle->recordFailure('conta@luxclin.com');
    }

    expect($this->throttle->remainingWaitSeconds('conta@luxclin.com'))->toBe(0);
});

it('encerra a espera em curso ao limpar a conta', function (): void {
    failUntilWait($this->throttle, 'conta@luxclin.com');

    $this->throttle->clear('conta@luxclin.com');

    expect($this->throttle->remainingWaitSeconds('conta@luxclin.com'))->toBe(0);
});

it('esquece as esperas anteriores da conta ao limpar', function (): void {
    nextWaitSeconds($this->throttle, 'conta@luxclin.com');
    nextWaitSeconds($this->throttle, 'conta@luxclin.com');

    $this->throttle->clear('conta@luxclin.com');
    failUntilWait($this->throttle, 'conta@luxclin.com');

    expect($this->throttle->remainingWaitSeconds('conta@luxclin.com'))->toBe(60);
});

it('não mexe na espera de outra conta ao limpar', function (): void {
    failUntilWait($this->throttle, 'conta@luxclin.com');

    $this->throttle->clear('outra@luxclin.com');

    expect($this->throttle->remainingWaitSeconds('conta@luxclin.com'))->toBe(60);
});

// ─── Isolamento entre contas ──────────────────────────────────────────────────

it('não conta na conta alheia os erros de uma conta', function (): void {
    failUntilWait($this->throttle, 'conta@luxclin.com');

    expect($this->throttle->remainingWaitSeconds('outra@luxclin.com'))->toBe(0);
    expect(fn () => $this->throttle->ensureNotWaiting('outra@luxclin.com'))->not->toThrow(ThrottleRequestsException::class);
});

// ─── E-mail normalizado ───────────────────────────────────────────────────────

it('soma na mesma conta os erros escritos com caixa e espaços diferentes', function (): void {
    foreach ([
        'Conta@Luxclin.com',
        '  conta@luxclin.com  ',
        'CONTA@LUXCLIN.COM',
        'conta@luxclin.com',
        ' ConTa@LuxClin.Com',
    ] as $variacao) {
        $this->throttle->recordFailure($variacao);
    }

    expect($this->throttle->remainingWaitSeconds('conta@luxclin.com'))->toBe(60);
});

it('reconhece a espera da conta quando o e-mail é reapresentado com outra caixa', function (): void {
    failUntilWait($this->throttle, 'conta@luxclin.com');

    expect(fn () => $this->throttle->ensureNotWaiting('  CONTA@luxclin.com '))->toThrow(ThrottleRequestsException::class);
});

it('limpa a conta mesmo quando o e-mail vem com outra caixa', function (): void {
    failUntilWait($this->throttle, 'conta@luxclin.com');

    $this->throttle->clear(' Conta@LUXCLIN.com ');

    expect($this->throttle->remainingWaitSeconds('conta@luxclin.com'))->toBe(0);
});

// ─── Limiares vindos da configuração ──────────────────────────────────────────

it('respeita o limiar de erros configurado', function (): void {
    config(['auth.login_throttle.max_attempts' => 3]);

    for ($i = 0; $i < 2; $i++) {
        $this->throttle->recordFailure('conta@luxclin.com');
    }
    expect($this->throttle->remainingWaitSeconds('conta@luxclin.com'))->toBe(0);

    $this->throttle->recordFailure('conta@luxclin.com');

    expect($this->throttle->remainingWaitSeconds('conta@luxclin.com'))->toBeGreaterThan(0);
});

it('respeita o intervalo inicial configurado', function (): void {
    config(['auth.login_throttle.initial_backoff_seconds' => 30]);

    failUntilWait($this->throttle, 'conta@luxclin.com');

    expect($this->throttle->remainingWaitSeconds('conta@luxclin.com'))->toBe(30);
});

it('respeita o teto de espera configurado', function (): void {
    config(['auth.login_throttle.max_backoff_seconds' => 100]);

    $intervalos = [
        nextWaitSeconds($this->throttle, 'conta@luxclin.com'),
        nextWaitSeconds($this->throttle, 'conta@luxclin.com'),
    ];

    expect($intervalos)->toBe([60, 100]);
});

// ─── Janela dos erros ─────────────────────────────────────────────────────────

it('esquece os erros que ficaram para trás da janela de contagem', function (): void {
    for ($i = 0; $i < 4; $i++) {
        $this->throttle->recordFailure('conta@luxclin.com');
    }

    test()->travel(901)->seconds();

    for ($i = 0; $i < 4; $i++) {
        $this->throttle->recordFailure('conta@luxclin.com');
    }

    expect($this->throttle->remainingWaitSeconds('conta@luxclin.com'))->toBe(0);
});
