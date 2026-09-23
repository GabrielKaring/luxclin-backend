<?php

declare(strict_types=1);

use App\Enums\BounceClassification;
use App\Enums\InvitationContext;
use App\Models\Clinic;
use App\Models\UndeliverableAddress;
use App\Models\User;
use App\Notifications\LoginLockedNotification;
use App\Notifications\PasswordResetNotification;
use App\Repositories\Contracts\InvitationTokenRepositoryInterface;
use App\Repositories\Contracts\UndeliverableAddressRepositoryInterface;
use Illuminate\Contracts\Notifications\Dispatcher as NotificationDispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\LogRecord;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Tests\Support\FailingMailTransport;
use Tests\Support\PassportProxyClient;

uses(RefreshDatabase::class);

const LOCK_LOGIN_URL = '/api/v1/auth/login';

const LOCK_LOGIN_PASSWORD = 'Password123';

const LOCK_LOGIN_WRONG_PASSWORD = 'SenhaErrada123';

const LOCK_LOGIN_EMAIL = 'vitima@luxclin.app.br';

/** Número de erros que trava a conta nestes testes; o valor real vem da configuração. */
const LOCK_LOGIN_THRESHOLD = 3;

function lockingUser(string $email, array $attributes = []): User
{
    return User::factory()->create(array_merge([
        'clinic_id' => test()->clinic->id,
        'email' => $email,
        'password' => LOCK_LOGIN_PASSWORD,
        'is_active' => true,
    ], $attributes));
}

function lockingAttempt(
    string $email = LOCK_LOGIN_EMAIL,
    string $password = LOCK_LOGIN_WRONG_PASSWORD,
): TestResponse {
    return test()->postJson(LOCK_LOGIN_URL, ['email' => $email, 'password' => $password]);
}

function lockingAttempts(int $times, string $email = LOCK_LOGIN_EMAIL): void
{
    for ($i = 0; $i < $times; $i++) {
        lockingAttempt($email);
    }
}

/** Leva a conta ao travamento pelo caminho de produção: erros de senha até o limiar. */
function lockAccount(string $email = LOCK_LOGIN_EMAIL): void
{
    lockingAttempts(LOCK_LOGIN_THRESHOLD, $email);
}

function lockingRows(User $user, InvitationContext $context): Collection
{
    return DB::table('invitation_tokens')
        ->where('user_id', $user->id)
        ->where('context', $context->value)
        ->get();
}

/**
 * Tokens em claro dos avisos enviados: o banco guarda só o resumo, então o valor
 * precisa ser lido de onde o dono da conta o leria.
 *
 * @return list<string>
 */
function lockingSentTokens(User $user): array
{
    $tokens = [];

    Notification::assertSentTo(
        $user,
        LoginLockedNotification::class,
        function (LoginLockedNotification $notification) use (&$tokens): bool {
            parse_str(
                (string) parse_url((string) $notification->toMail()->actionUrl, PHP_URL_QUERY),
                $query,
            );
            $tokens[] = (string) ($query['token'] ?? '');

            return true;
        },
    );

    return $tokens;
}

function lockedAt(User $user): ?Carbon
{
    return User::findOrFail($user->id)->login_locked_at;
}

/** Devolve o envio de notificação ao caminho real, desfazendo o `Notification::fake()`. */
function deliverNotificationsForReal(): void
{
    Notification::swap(new ChannelManager(app()));
}

/** Troca o transporte de e-mail por um que recusa toda entrega. */
function refuseLockMailDelivery(): void
{
    app('mail.manager')->extend(
        'failing',
        fn (array $config): TransportInterface => new FailingMailTransport('API key is invalid')
    );

    config([
        'mail.default' => 'failing',
        'mail.mailers.failing' => ['transport' => 'failing'],
        'mail.from.address' => 'noreply@luxclin.test',
        'mail.from.name' => 'Luxclin',
        'app.frontend_url' => 'https://app.luxclin.com.br',
    ]);

    app('mail.manager')->forgetMailers();
}

/**
 * Troca o despacho de notificações por um que recusa toda entrega, guardando os tokens
 * dos avisos de travamento que chegaram a ser montados antes da recusa.
 *
 * @return Collection<int, string> preenchida a cada aviso recusado
 */
function refuseLockNoticeDispatch(): Collection
{
    $tokens = new Collection;

    app()->instance(NotificationDispatcher::class, new class($tokens) implements NotificationDispatcher
    {
        public function __construct(private readonly Collection $tokens) {}

        public function send($notifiables, $notification)
        {
            $this->capture($notification);

            throw new RuntimeException('fila indisponível');
        }

        public function sendNow($notifiables, $notification, ?array $channels = null)
        {
            $this->capture($notification);

            throw new RuntimeException('fila indisponível');
        }

        private function capture(object $notification): void
        {
            if (! $notification instanceof LoginLockedNotification) {
                return;
            }

            parse_str(
                (string) parse_url((string) $notification->toMail()->actionUrl, PHP_URL_QUERY),
                $query,
            );

            $this->tokens->push((string) ($query['token'] ?? ''));
        }
    });

    return $tokens;
}

/** Passa a escrever o log num handler em memória, para inspecionar o que chegaria ao arquivo. */
function captureLockLog(): TestHandler
{
    config([
        'logging.default' => 'capture',
        'logging.channels.capture' => ['driver' => 'monolog', 'handler' => TestHandler::class],
    ]);

    Log::forgetChannel('capture');

    /** @var TestHandler $handler */
    $handler = Log::channel('capture')->getLogger()->getHandlers()[0];

    return $handler;
}

/** Devolve o despacho ao dublê de notificações instalado no `beforeEach`. */
function restoreLockNoticeDispatch(): void
{
    app()->instance(NotificationDispatcher::class, Notification::getFacadeRoot());
}

/**
 * Faz o endereço aparecer livre na primeira consulta e bloqueado a partir da
 * segunda, simulando o webhook do provedor registrando o bloqueio entre a
 * consulta do topo de `lock()` e o despacho do aviso dentro de `notify()`.
 */
function blockAddressStartingOnSecondQuery(string $email): void
{
    app()->instance(
        UndeliverableAddressRepositoryInterface::class,
        new class($email) implements UndeliverableAddressRepositoryInterface
        {
            private int $calls = 0;

            public function __construct(private readonly string $email) {}

            public function blocking(string $address): ?UndeliverableAddress
            {
                if ($address !== $this->email) {
                    return null;
                }

                $this->calls++;

                return $this->calls === 1 ? null : UndeliverableAddress::factory()->make(['address' => $this->email]);
            }

            public function find(string $address, bool $lock = false): ?UndeliverableAddress
            {
                throw new LogicException('não usado neste teste');
            }

            public function record(string $address, BounceClassification $classification, ?Carbon $blockedUntil): UndeliverableAddress
            {
                throw new LogicException('não usado neste teste');
            }
        },
    );
}

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create();

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    PassportProxyClient::configure();
    Notification::fake();

    // A camada nasce desligada; cada cenário de travamento a liga explicitamente. O limiar
    // é encolhido e a espera afastada para que o que está sob teste seja o travamento.
    config([
        'auth.login_throttle.lock_enabled' => true,
        'auth.login_throttle.lock_after_attempts' => LOCK_LOGIN_THRESHOLD,
        'auth.login_throttle.max_attempts' => 100,
    ]);

    $this->user = lockingUser(LOCK_LOGIN_EMAIL);
});

// ─── Travamento ao acumular erros na janela ───────────────────────────────────

it('não trava a conta antes de os erros chegarem ao limiar', function (): void {
    lockingAttempts(LOCK_LOGIN_THRESHOLD - 1);

    expect(lockedAt($this->user))->toBeNull();
});

it('mantém a recusa genérica nos erros anteriores ao limiar', function (): void {
    lockingAttempts(LOCK_LOGIN_THRESHOLD - 2);

    lockingAttempt()
        ->assertUnauthorized()
        ->assertJsonPath('code', 'INVALID_CREDENTIALS');
});

it('trava a conta no erro que atinge o limiar da janela', function (): void {
    lockingAttempts(LOCK_LOGIN_THRESHOLD - 1);

    lockingAttempt()->assertUnauthorized();

    expect(lockedAt($this->user))->not->toBeNull();
});

it('recusa a senha correta depois de a conta ter travado', function (): void {
    lockAccount();

    lockingAttempt(LOCK_LOGIN_EMAIL, LOCK_LOGIN_PASSWORD)
        ->assertUnauthorized()
        ->assertJsonPath('code', 'ACCOUNT_LOCKED');
});

it('não emite tokens de sessão para a conta travada', function (): void {
    lockAccount();

    lockingAttempt(LOCK_LOGIN_EMAIL, LOCK_LOGIN_PASSWORD)
        ->assertUnauthorized()
        ->assertJsonMissingPath('data');
});

it('conta na mesma conta os erros escritos com caixa diferente no e-mail', function (): void {
    lockingAttempt('Vitima@Luxclin.app.br');
    lockingAttempt('VITIMA@LUXCLIN.APP.BR');
    lockingAttempt('vItImA@luxclin.app.br');

    expect(lockedAt($this->user))->not->toBeNull();
});

it('não trava outra conta ao travar a primeira', function (): void {
    $outro = lockingUser('outra@luxclin.app.br');

    lockAccount();

    lockingAttempt('outra@luxclin.app.br', LOCK_LOGIN_PASSWORD)
        ->assertOk()
        ->assertJsonStructure(['data' => ['access_token', 'refresh_token']]);

    expect(lockedAt($outro))->toBeNull();
});

// ─── O aviso ao dono da conta ─────────────────────────────────────────────────

it('avisa o dono da conta por e-mail quando a conta trava', function (): void {
    lockAccount();

    Notification::assertSentTo($this->user, LoginLockedNotification::class);
});

it('manda no aviso o link da tela de definição de nova senha', function (): void {
    config(['app.frontend_url' => 'https://app.luxclin.test']);

    lockAccount();

    $token = lockingSentTokens($this->user)[0];
    $url = null;

    Notification::assertSentTo(
        $this->user,
        LoginLockedNotification::class,
        function (LoginLockedNotification $notification) use (&$url): bool {
            $url = (string) $notification->toMail()->actionUrl;

            return true;
        },
    );

    expect($url)->toBe(LoginLockedNotification::urlFor($token));

    $parts = parse_url((string) $url);
    parse_str((string) ($parts['query'] ?? ''), $query);

    expect("{$parts['scheme']}://{$parts['host']}")->toBe('https://app.luxclin.test')
        ->and($parts['path'])->toBe('/reset-password')
        ->and($query['token'] ?? null)->toBe($token);
});

it('grava o token do aviso no contexto do travamento', function (): void {
    lockAccount();

    $token = lockingSentTokens($this->user)[0];
    $row = lockingRows($this->user, InvitationContext::LOGIN_LOCK)->sole();

    expect($token)->not->toBeEmpty()
        ->and($row->token_hash)->toBe(hash('sha256', $token))
        ->and($row->used_at)->toBeNull();
});

it('não guarda o token do travamento em claro', function (): void {
    lockAccount();

    $token = lockingSentTokens($this->user)[0];

    expect(DB::table('invitation_tokens')->where('token_hash', $token)->count())->toBe(0);
});

it('dá ao link do travamento a validade configurada para o contexto', function (): void {
    Carbon::setTestNow('2026-08-20 09:00:00');
    config(['auth.login_lock_link_expire_minutes' => 60]);

    lockAccount();

    expect(lockingRows($this->user, InvitationContext::LOGIN_LOCK)->sole()->expires_at)
        ->toBe('2026-08-20 10:00:00');
});

// ─── O travamento é um estado identificável na resposta ───────────────────────

it('responde à conta travada com corpo próprio e status 401', function (): void {
    lockAccount();

    $response = lockingAttempt(LOCK_LOGIN_EMAIL, LOCK_LOGIN_PASSWORD)->assertStatus(401);

    expect($response->json())->toMatchArray([
        'error' => true,
        'code' => 'ACCOUNT_LOCKED',
    ])->and($response->json('message'))->toBeString()->not->toBeEmpty();
});

it('distingue a conta travada da recusa por credencial inválida', function (): void {
    lockingUser('outra@luxclin.app.br');

    lockAccount();

    $travada = lockingAttempt(LOCK_LOGIN_EMAIL, LOCK_LOGIN_PASSWORD);
    $credencial = lockingAttempt('outra@luxclin.app.br');

    expect($travada->json('code'))->toBe('ACCOUNT_LOCKED')
        ->and($credencial->json('code'))->toBe('INVALID_CREDENTIALS')
        ->and($travada->json('message'))->not->toBe($credencial->json('message'));
});

it('responde travamento, e não espera, na tentativa que cruza os dois limiares', function (): void {
    config(['auth.login_throttle.max_attempts' => LOCK_LOGIN_THRESHOLD]);

    lockingAttempts(LOCK_LOGIN_THRESHOLD - 1);

    lockingAttempt()
        ->assertStatus(401)
        ->assertJsonPath('code', 'ACCOUNT_LOCKED');
});

it('continua anunciando o travamento, e não a espera, nas tentativas seguintes', function (): void {
    config(['auth.login_throttle.max_attempts' => LOCK_LOGIN_THRESHOLD]);

    lockAccount();

    lockingAttempt(LOCK_LOGIN_EMAIL, LOCK_LOGIN_PASSWORD)
        ->assertStatus(401)
        ->assertJsonPath('code', 'ACCOUNT_LOCKED');
});

// ─── Camada desligada ─────────────────────────────────────────────────────────

it('mantém a espera aberta aos cinco erros com o travamento desligado', function (): void {
    config([
        'auth.login_throttle.lock_enabled' => false,
        'auth.login_throttle.max_attempts' => 5,
    ]);

    lockingAttempts(5);

    lockingAttempt()
        ->assertStatus(429)
        ->assertJsonPath('code', 'TOO_MANY_REQUESTS');
});

it('não trava conta alguma com o travamento desligado, por mais erros que se acumulem', function (): void {
    config(['auth.login_throttle.lock_enabled' => false]);

    lockingAttempts(LOCK_LOGIN_THRESHOLD * 3);

    expect(lockedAt($this->user))->toBeNull();
});

it('não avisa o dono da conta com o travamento desligado', function (): void {
    config(['auth.login_throttle.lock_enabled' => false]);

    lockingAttempts(LOCK_LOGIN_THRESHOLD * 3);

    Notification::assertNothingSent();
});

it('mantém a recusa genérica com o travamento desligado', function (): void {
    config(['auth.login_throttle.lock_enabled' => false]);

    lockingAttempts(LOCK_LOGIN_THRESHOLD * 2);

    lockingAttempt()
        ->assertUnauthorized()
        ->assertJsonPath('code', 'INVALID_CREDENTIALS');
});

it('deixa o dono entrar com a senha correta com o travamento desligado', function (): void {
    config(['auth.login_throttle.lock_enabled' => false]);

    lockingAttempts(LOCK_LOGIN_THRESHOLD * 2);

    lockingAttempt(LOCK_LOGIN_EMAIL, LOCK_LOGIN_PASSWORD)
        ->assertOk()
        ->assertJsonStructure(['data' => ['access_token']]);
});

// ─── O travamento não mora em cache ───────────────────────────────────────────

it('mantém a conta travada depois de o cache ser limpo', function (): void {
    lockAccount();

    $this->artisan('cache:clear')->assertSuccessful();

    lockingAttempt(LOCK_LOGIN_EMAIL, LOCK_LOGIN_PASSWORD)
        ->assertUnauthorized()
        ->assertJsonPath('code', 'ACCOUNT_LOCKED');
});

it('mantém o instante do travamento gravado depois de o cache ser limpo', function (): void {
    lockAccount();
    $antes = lockedAt($this->user);

    Cache::flush();

    expect(lockedAt($this->user)?->equalTo($antes))->toBeTrue();
});

it('deixa a espera pendente evaporar quando o cache é limpo', function (): void {
    config([
        'auth.login_throttle.lock_enabled' => false,
        'auth.login_throttle.max_attempts' => 5,
    ]);

    lockingAttempts(5);
    lockingAttempt()->assertStatus(429);

    Cache::flush();

    lockingAttempt()
        ->assertUnauthorized()
        ->assertJsonPath('code', 'INVALID_CREDENTIALS');
});

// ─── Quem não deve travar ─────────────────────────────────────────────────────

it('não trava e-mail que não existe no banco', function (): void {
    lockingAttempts(LOCK_LOGIN_THRESHOLD * 2, 'ninguem@luxclin.app.br');

    expect(DB::table('invitation_tokens')->count())->toBe(0);

    Notification::assertNothingSent();
});

it('mantém a recusa genérica ao e-mail inexistente que acumula erros', function (): void {
    lockingAttempts(LOCK_LOGIN_THRESHOLD * 2, 'ninguem@luxclin.app.br');

    lockingAttempt('ninguem@luxclin.app.br')
        ->assertUnauthorized()
        ->assertJsonPath('code', 'INVALID_CREDENTIALS');
});

it('não trava a conta desativada pelo admin', function (): void {
    $inativo = lockingUser('inativa@luxclin.app.br', ['is_active' => false]);

    lockingAttempts(LOCK_LOGIN_THRESHOLD * 2, 'inativa@luxclin.app.br');

    expect(lockedAt($inativo))->toBeNull();

    Notification::assertNothingSent();
});

it('recusa a conta desativada como credencial inválida, sem anunciar travamento', function (): void {
    lockingUser('inativa@luxclin.app.br', ['is_active' => false]);

    lockingAttempts(LOCK_LOGIN_THRESHOLD * 2, 'inativa@luxclin.app.br');

    lockingAttempt('inativa@luxclin.app.br', LOCK_LOGIN_PASSWORD)
        ->assertUnauthorized()
        ->assertJsonPath('code', 'INVALID_CREDENTIALS');
});

it('não trava a conta cujo e-mail o provedor devolveu, e registra o motivo', function (): void {
    $handler = captureLockLog();
    UndeliverableAddress::factory()->create(['address' => LOCK_LOGIN_EMAIL]);

    lockAccount();

    expect(lockedAt($this->user))->toBeNull()
        ->and(lockingRows($this->user, InvitationContext::LOGIN_LOCK))->toHaveCount(0);

    Notification::assertNothingSent();

    lockingAttempt(LOCK_LOGIN_EMAIL, LOCK_LOGIN_PASSWORD)
        ->assertOk()
        ->assertJsonStructure(['data' => ['access_token', 'refresh_token']]);

    $recusa = collect($handler->getRecords())
        ->first(fn (LogRecord $record): bool => $record->level === Level::Warning);

    expect($recusa)->not->toBeNull()
        ->and($recusa->context)->toBe([
            'user_id' => $this->user->id,
            'classification' => 'permanent',
            'blocked_until' => null,
        ]);
});

// ─── Os contextos de link não se atropelam ────────────────────────────────────

it('preserva o link pendente de redefinição de senha ao travar a conta', function (): void {
    app(InvitationTokenRepositoryInterface::class)->store(
        $this->user->id,
        InvitationContext::PASSWORD_RESET,
        'token-de-redefinicao',
        now()->addMinutes(15),
    );

    lockAccount();

    expect(lockingRows($this->user, InvitationContext::PASSWORD_RESET)->pluck('token_hash')->all())
        ->toBe([hash('sha256', 'token-de-redefinicao')])
        ->and(lockingRows($this->user, InvitationContext::LOGIN_LOCK))->toHaveCount(1);
});

it('preserva o link do travamento quando o dono pede redefinição de senha', function (): void {
    lockAccount();
    $token = lockingSentTokens($this->user)[0];

    $this->postJson('/api/v1/auth/forgot-password', ['email' => LOCK_LOGIN_EMAIL])->assertOk();

    expect(lockingRows($this->user, InvitationContext::LOGIN_LOCK)->pluck('token_hash')->all())
        ->toBe([hash('sha256', $token)]);

    Notification::assertSentTo($this->user, PasswordResetNotification::class);
});

// ─── Aviso que não sai desfaz o travamento ────────────────────────────────────

it('não trava a conta quando o despacho do aviso falha', function (): void {
    $this->app->instance(NotificationDispatcher::class, new class implements NotificationDispatcher
    {
        public function send($notifiables, $notification)
        {
            throw new RuntimeException('fila indisponível');
        }

        public function sendNow($notifiables, $notification, ?array $channels = null)
        {
            throw new RuntimeException('fila indisponível');
        }
    });

    lockAccount();

    expect(lockedAt($this->user))->toBeNull();
});

it('volta à recusa genérica quando o despacho do aviso falha', function (): void {
    $this->app->instance(NotificationDispatcher::class, new class implements NotificationDispatcher
    {
        public function send($notifiables, $notification)
        {
            throw new RuntimeException('fila indisponível');
        }

        public function sendNow($notifiables, $notification, ?array $channels = null)
        {
            throw new RuntimeException('fila indisponível');
        }
    });

    lockingAttempts(LOCK_LOGIN_THRESHOLD - 1);

    lockingAttempt()
        ->assertUnauthorized()
        ->assertJsonPath('code', 'INVALID_CREDENTIALS');
});

it('não trava a conta quando o provedor de e-mail recusa a entrega', function (): void {
    deliverNotificationsForReal();
    refuseLockMailDelivery();

    lockAccount();

    expect(lockedAt($this->user))->toBeNull();
});

it('deixa o dono entrar com a senha correta quando o aviso do travamento não saiu', function (): void {
    deliverNotificationsForReal();
    refuseLockMailDelivery();

    lockAccount();

    lockingAttempt(LOCK_LOGIN_EMAIL, LOCK_LOGIN_PASSWORD)
        ->assertOk()
        ->assertJsonStructure(['data' => ['access_token']]);
});

// ─── Tentativas contra conta já travada ───────────────────────────────────────

it('não envia novo aviso em tentativa contra conta já travada', function (): void {
    lockAccount();

    lockingAttempts(LOCK_LOGIN_THRESHOLD * 2);

    Notification::assertSentToTimes($this->user, LoginLockedNotification::class, 1);
});

it('não invalida o link já enviado em tentativa contra conta já travada', function (): void {
    lockAccount();
    $token = lockingSentTokens($this->user)[0];

    lockingAttempts(LOCK_LOGIN_THRESHOLD * 2);

    $rows = lockingRows($this->user, InvitationContext::LOGIN_LOCK);

    expect($rows)->toHaveCount(1)
        ->and($rows->sole()->token_hash)->toBe(hash('sha256', $token))
        ->and($rows->sole()->used_at)->toBeNull();
});

it('não move o instante do travamento em tentativas seguintes', function (): void {
    Carbon::setTestNow('2026-08-20 09:00:00');

    lockAccount();
    $primeiro = lockedAt($this->user);

    Carbon::setTestNow('2026-08-20 09:30:00');
    lockingAttempts(LOCK_LOGIN_THRESHOLD);

    expect(lockedAt($this->user)?->equalTo($primeiro))->toBeTrue();
});

// ─── O link do aviso que não saiu não fica de pé ──────────────────────────────

it('descarta o convite do travamento quando o despacho do aviso falha', function (): void {
    refuseLockNoticeDispatch();

    lockAccount();

    expect(lockingRows($this->user, InvitationContext::LOGIN_LOCK))->toBeEmpty();
});

it('recusa na redefinição de senha o link do travamento que ninguém recebeu', function (): void {
    $tokens = refuseLockNoticeDispatch();

    lockAccount();

    expect($tokens)->not->toBeEmpty();

    $this->postJson('/api/v1/auth/reset-password', [
        'token' => $tokens->first(),
        'password' => 'SenhaNova@2026',
        'password_confirmation' => 'SenhaNova@2026',
    ])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonPath('details.token.0', 'Link inválido ou expirado. Solicite uma nova redefinição de senha.');
});

it('preserva o link pendente de redefinição de senha quando o despacho do aviso falha', function (): void {
    app(InvitationTokenRepositoryInterface::class)->store(
        $this->user->id,
        InvitationContext::PASSWORD_RESET,
        'token-de-redefinicao',
        now()->addMinutes(15),
    );
    refuseLockNoticeDispatch();

    lockAccount();

    expect(lockingRows($this->user, InvitationContext::PASSWORD_RESET)->pluck('token_hash')->all())
        ->toBe([hash('sha256', 'token-de-redefinicao')]);
});

it('preserva o convite pendente de onboarding quando o despacho do aviso falha', function (): void {
    app(InvitationTokenRepositoryInterface::class)->store(
        $this->user->id,
        InvitationContext::CLINIC_ONBOARDING,
        'token-de-onboarding',
        now()->addMinutes(60),
    );
    refuseLockNoticeDispatch();

    lockAccount();

    expect(lockingRows($this->user, InvitationContext::CLINIC_ONBOARDING)->pluck('token_hash')->all())
        ->toBe([hash('sha256', 'token-de-onboarding')]);
});

it('preserva o registro do link de travamento já usado quando o despacho do aviso falha', function (): void {
    DB::table('invitation_tokens')->insert([
        'id' => (string) Str::uuid(),
        'user_id' => $this->user->id,
        'context' => InvitationContext::LOGIN_LOCK->value,
        'token_hash' => hash('sha256', 'token-ja-usado'),
        'expires_at' => now()->addMinutes(60),
        'used_at' => now()->subMinutes(5),
        'created_at' => now()->subMinutes(10),
        'updated_at' => now()->subMinutes(5),
    ]);
    refuseLockNoticeDispatch();

    lockAccount();

    expect(lockingRows($this->user, InvitationContext::LOGIN_LOCK)->pluck('token_hash')->all())
        ->toBe([hash('sha256', 'token-ja-usado')]);
});

it('emite link novo e válido quando o despacho volta a funcionar depois de uma falha', function (): void {
    refuseLockNoticeDispatch();
    lockAccount();

    restoreLockNoticeDispatch();
    lockAccount();

    $token = lockingSentTokens($this->user)[0];
    $rows = lockingRows($this->user, InvitationContext::LOGIN_LOCK);

    expect(lockedAt($this->user))->not->toBeNull()
        ->and($rows)->toHaveCount(1)
        ->and($rows->sole()->token_hash)->toBe(hash('sha256', $token));
});

it('registra a causa original da falha do despacho do aviso', function (): void {
    Log::spy();
    refuseLockNoticeDispatch();

    lockAccount();

    Log::shouldHaveReceived('error')
        ->withArgs(fn (string $message, array $context): bool => ($context['user_id'] ?? null) === $this->user->id
            && ($context['exception'] ?? null) instanceof RuntimeException)
        ->atLeast()->once();
});

// ─── O bloqueio chega entre a consulta do topo e o despacho do aviso ──────────

it('não deixa a conta travada, com convite de pé ou entrada de auditoria quando o endereço é bloqueado na janela do travamento', function (): void {
    blockAddressStartingOnSecondQuery(LOCK_LOGIN_EMAIL);

    lockAccount();

    expect(lockedAt($this->user))->toBeNull()
        ->and(lockingRows($this->user, InvitationContext::LOGIN_LOCK))->toHaveCount(0)
        ->and(Activity::query()->where('log_name', 'auth')->where('description', 'login.locked')->count())->toBe(0);
});

it('preserva o contador de espera quando o endereço é bloqueado na janela do travamento', function (): void {
    config([
        'auth.login_throttle.lock_after_attempts' => 2,
        'auth.login_throttle.max_attempts' => 5,
    ]);
    blockAddressStartingOnSecondQuery(LOCK_LOGIN_EMAIL);

    lockingAttempts(2);

    expect(lockedAt($this->user))->toBeNull();

    lockingAttempts(3);

    lockingAttempt()
        ->assertStatus(429)
        ->assertJsonPath('code', 'TOO_MANY_REQUESTS');
});

it('trava a conta normalmente quando o único registro do endereço já está com o prazo vencido', function (): void {
    UndeliverableAddress::factory()->expired()->create(['address' => LOCK_LOGIN_EMAIL]);

    lockAccount();

    expect(lockedAt($this->user))->not->toBeNull();

    Notification::assertSentTo($this->user, LoginLockedNotification::class);
});
