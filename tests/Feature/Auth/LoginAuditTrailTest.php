<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\User;
use App\Repositories\Contracts\LoginAuditLogRepositoryInterface;
use App\Support\Email;
use Illuminate\Contracts\Notifications\Dispatcher as NotificationDispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\FailingLoginAuditLogRepository;
use Tests\Support\PassportProxyClient;

uses(RefreshDatabase::class);

const TRAIL_EMAIL = 'vitima@luxclin.app.br';

const TRAIL_PASSWORD = 'SenhaCerta@2026';

const TRAIL_WRONG_PASSWORD = 'SenhaErrada@2026';

/** Erros que travam a conta nestes testes; o valor real vem da configuração. */
const TRAIL_LOCK_THRESHOLD = 3;

function trailAttempt(string $email = TRAIL_EMAIL, string $password = TRAIL_WRONG_PASSWORD): TestResponse
{
    app('auth')->forgetGuards();

    return test()->postJson('/api/v1/auth/login', ['email' => $email, 'password' => $password]);
}

function trailFailures(int $times, string $email = TRAIL_EMAIL): void
{
    for ($i = 0; $i < $times; $i++) {
        trailAttempt($email);
    }
}

/**
 * Entradas da trilha do login. O log dos models continua gravando no mesmo lugar,
 * então o nome do log é o que separa uma coisa da outra.
 *
 * @return Collection<int, Activity>
 */
function trailEntries(?string $description = null): Collection
{
    return Activity::query()
        ->where('log_name', 'auth')
        ->when($description !== null, fn ($query) => $query->where('description', $description))
        ->orderBy('id')
        ->get();
}

/** Faz todo despacho de notificação falhar, como uma fila indisponível faria. */
function trailRefuseNotifications(): void
{
    app()->instance(NotificationDispatcher::class, new class implements NotificationDispatcher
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
}

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create();
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
    PassportProxyClient::configure();
    Notification::fake();

    $this->user = User::factory()->create([
        'clinic_id' => $this->clinic->id,
        'email' => TRAIL_EMAIL,
        'password' => TRAIL_PASSWORD,
        'is_active' => true,
    ]);
});

// ─── A tentativa recusada vira entrada da trilha ──────────────────────────────

it('registra na trilha a tentativa recusada por senha errada', function (): void {
    trailAttempt();

    expect(trailEntries('login.failed'))->toHaveCount(1);
});

it('registra uma entrada por tentativa recusada', function (): void {
    trailFailures(3);

    expect(trailEntries('login.failed'))->toHaveCount(3);
});

it('registra também a tentativa contra e-mail que não existe no banco', function (): void {
    trailAttempt('ninguem@luxclin.app.br');

    expect(trailEntries('login.failed'))->toHaveCount(1);
});

it('não registra entrada de recusa no login bem-sucedido', function (): void {
    trailAttempt(TRAIL_EMAIL, TRAIL_PASSWORD)->assertOk();

    expect(trailEntries())->toBeEmpty();
});

// ─── A abertura da espera vira entrada da trilha ──────────────────────────────

it('registra a abertura da espera ao chegar ao limiar de erros', function (): void {
    trailFailures(5);

    expect(trailEntries('login.wait_opened'))->toHaveCount(1);
});

it('guarda na entrada da espera o intervalo aplicado', function (): void {
    trailFailures(5);

    expect(trailEntries('login.wait_opened')->sole()->properties['backoff_seconds'])->toBe(60);
});

it('guarda na entrada o intervalo dobrado da segunda espera', function (): void {
    test()->freezeTime();

    trailFailures(5);
    test()->travel(60)->seconds();
    trailFailures(5);

    expect(trailEntries('login.wait_opened')->pluck('properties.backoff_seconds')->all())->toBe([60, 120]);
});

it('não registra abertura de espera antes de o limiar de erros ser alcançado', function (): void {
    trailFailures(4);

    expect(trailEntries('login.wait_opened'))->toBeEmpty();
});

// ─── O travamento vira entrada da trilha, ligada ao dono da conta ─────────────

it('registra o travamento da conta na trilha', function (): void {
    config([
        'auth.login_throttle.lock_enabled' => true,
        'auth.login_throttle.lock_after_attempts' => TRAIL_LOCK_THRESHOLD,
        'auth.login_throttle.max_attempts' => 100,
    ]);

    trailFailures(TRAIL_LOCK_THRESHOLD);

    expect(trailEntries('login.locked'))->toHaveCount(1);
});

it('liga a entrada do travamento ao usuário travado', function (): void {
    config([
        'auth.login_throttle.lock_enabled' => true,
        'auth.login_throttle.lock_after_attempts' => TRAIL_LOCK_THRESHOLD,
        'auth.login_throttle.max_attempts' => 100,
    ]);

    trailFailures(TRAIL_LOCK_THRESHOLD);

    $entry = trailEntries('login.locked')->sole();

    expect($entry->subject_type)->toBe($this->user->getMorphClass())
        ->and($entry->subject_id)->toBe($this->user->getKey());
});

it('não registra travamento quando a camada está desligada', function (): void {
    config(['auth.login_throttle.lock_enabled' => false]);

    trailFailures(TRAIL_LOCK_THRESHOLD * 3);

    expect(trailEntries('login.locked'))->toBeEmpty();
});

it('não registra travamento quando o aviso ao dono não pôde ser despachado', function (): void {
    config([
        'auth.login_throttle.lock_enabled' => true,
        'auth.login_throttle.lock_after_attempts' => TRAIL_LOCK_THRESHOLD,
        'auth.login_throttle.max_attempts' => 100,
    ]);
    trailRefuseNotifications();

    trailFailures(TRAIL_LOCK_THRESHOLD);

    expect(trailEntries('login.locked'))->toBeEmpty()
        ->and(trailEntries('login.failed'))->not->toBeEmpty();
});

// ─── A trilha identifica a conta sem guardar o endereço ───────────────────────

it('não guarda o e-mail em claro em nenhuma entrada da trilha', function (): void {
    config([
        'auth.login_throttle.lock_enabled' => true,
        'auth.login_throttle.lock_after_attempts' => TRAIL_LOCK_THRESHOLD,
        'auth.login_throttle.max_attempts' => TRAIL_LOCK_THRESHOLD,
    ]);

    trailFailures(TRAIL_LOCK_THRESHOLD);

    $descriptions = trailEntries()->pluck('description')->unique()->values()->all();

    expect($descriptions)->toContain('login.failed', 'login.wait_opened', 'login.locked');

    trailEntries()->each(function (Activity $entry): void {
        expect(mb_strtolower((string) $entry->properties->toJson()))
            ->not->toContain('vitima')
            ->not->toContain(TRAIL_EMAIL);
    });
});

it('chaveia a entrada da trilha pelo resumo do e-mail apresentado', function (): void {
    trailAttempt();

    expect(trailEntries('login.failed')->sole()->properties['email_fingerprint'])
        ->toBe(Email::fingerprint(TRAIL_EMAIL));
});

it('usa resumos diferentes para contas diferentes', function (): void {
    trailAttempt();
    trailAttempt('outra@luxclin.app.br');

    expect(trailEntries('login.failed')->pluck('properties.email_fingerprint')->unique())
        ->toHaveCount(2);
});

it('usa o mesmo resumo para o e-mail escrito com outra caixa', function (): void {
    trailAttempt('Vitima@Luxclin.app.br');
    trailAttempt('VITIMA@LUXCLIN.APP.BR');
    trailAttempt('vItImA@luxclin.app.br');

    expect(trailEntries('login.failed')->pluck('properties.email_fingerprint')->unique()->all())
        ->toBe([Email::fingerprint(TRAIL_EMAIL)]);
});

it('guarda a origem da tentativa recusada', function (): void {
    test()->withServerVariables(['REMOTE_ADDR' => '203.0.113.10']);

    trailAttempt();

    expect(trailEntries('login.failed')->sole()->properties['ip'])->toBe('203.0.113.10');
});

// ─── A trilha não é pré-requisito da proteção ─────────────────────────────────

it('mantém a recusa por credencial quando a trilha falha', function (): void {
    app()->instance(LoginAuditLogRepositoryInterface::class, new FailingLoginAuditLogRepository);

    trailAttempt()
        ->assertUnauthorized()
        ->assertJsonPath('code', 'INVALID_CREDENTIALS');
});

it('abre a espera no limiar mesmo quando a trilha falha', function (): void {
    app()->instance(LoginAuditLogRepositoryInterface::class, new FailingLoginAuditLogRepository);

    trailFailures(5);

    trailAttempt()
        ->assertStatus(429)
        ->assertJsonPath('code', 'TOO_MANY_REQUESTS');
});

it('trava a conta mesmo quando a trilha falha', function (): void {
    config([
        'auth.login_throttle.lock_enabled' => true,
        'auth.login_throttle.lock_after_attempts' => TRAIL_LOCK_THRESHOLD,
        'auth.login_throttle.max_attempts' => 100,
    ]);
    app()->instance(LoginAuditLogRepositoryInterface::class, new FailingLoginAuditLogRepository);

    trailFailures(TRAIL_LOCK_THRESHOLD - 1);

    trailAttempt()
        ->assertUnauthorized()
        ->assertJsonPath('code', 'ACCOUNT_LOCKED');

    expect(User::findOrFail($this->user->id)->login_locked_at)->not->toBeNull();
});

it('deixa o login bem-sucedido passar quando a trilha falha', function (): void {
    app()->instance(LoginAuditLogRepositoryInterface::class, new FailingLoginAuditLogRepository);

    trailFailures(2);

    trailAttempt(TRAIL_EMAIL, TRAIL_PASSWORD)
        ->assertOk()
        ->assertJsonStructure(['data' => ['access_token']]);
});
