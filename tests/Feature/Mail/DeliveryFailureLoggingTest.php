<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\User;
use App\Notifications\ClinicOnboardingNotification;
use App\Notifications\InviteUserNotification;
use App\Notifications\PasswordChangedNotification;
use App\Notifications\PasswordResetNotification;
use App\Services\Clinic\OnboardingInvitationIssuer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Notification as BaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Laravel\Passport\Passport;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\LogRecord;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Tests\Support\FailingMailTransport;

uses(RefreshDatabase::class);

const SEGREDO_DO_LINK = 'tokenSecretoQueViajaNoLink1234567890';

dataset('e-mails com token no link', [
    'convite de colaborador' => fn (): BaseNotification => new InviteUserNotification(SEGREDO_DO_LINK, 'owner@clinica.com', 'Ana Admin'),
    'convite de onboarding' => fn (): BaseNotification => new ClinicOnboardingNotification(SEGREDO_DO_LINK, 'Clínica Bem Estar', 'owner@clinica.com'),
    'redefinição de senha' => fn (): BaseNotification => new PasswordResetNotification(SEGREDO_DO_LINK, 'owner@clinica.com'),
]);

beforeEach(function (): void {
    // O remetente vem do ambiente; fixá-lo mantém o teste preso à falha de
    // entrega sob teste, e não a uma configuração local de e-mail.
    config([
        'mail.from.address' => 'noreply@luxclin.test',
        'mail.from.name' => 'Luxclin',
    ]);
});

/**
 * Troca o transporte padrão por um que recusa toda entrega com o motivo dado.
 */
function refuseDelivery(string $reason): void
{
    app('mail.manager')->extend(
        'failing',
        fn (array $config): TransportInterface => new FailingMailTransport($config['reason'])
    );

    config([
        'mail.default' => 'failing',
        'mail.mailers.failing' => ['transport' => 'failing', 'reason' => $reason],
        'app.frontend_url' => 'https://app.luxclin.com.br',
    ]);

    app('mail.manager')->forgetMailers();
}

/**
 * Passa a escrever o log num handler em memória, para inspecionar o que
 * chegaria de fato ao arquivo de log.
 */
function captureLog(): TestHandler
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

/**
 * @return list<LogRecord>
 */
function errorRecords(TestHandler $handler): array
{
    return array_values(array_filter(
        $handler->getRecords(),
        fn (LogRecord $record): bool => $record->level === Level::Error,
    ));
}

/**
 * Linha que o log receberia, já com o contexto e a exceção serializados.
 */
function loggedLines(TestHandler $handler): string
{
    $lines = implode("\n", array_map(
        fn (LogRecord $record): string => (string) $record->formatted,
        $handler->getRecords(),
    ));

    // O contexto vai como JSON, onde a contrabarra do namespace aparece
    // escapada; desfazer isso deixa a asserção legível.
    return str_replace('\\\\', '\\', $lines);
}

/**
 * Dispara a notificação pelo caminho de produção e engole a exceção que o
 * driver `sync` relança depois de marcar o job como falho.
 */
function notifyIgnoringFailure(User $user, BaseNotification $notification): void
{
    try {
        $user->notify($notification);
    } catch (Throwable) {
        // A entrega falha de propósito; o que está sob teste é o rastro deixado.
    }
}

function notifiableOwner(string $email = 'owner@clinica.com'): User
{
    $clinic = Clinic::factory()->create(['name' => 'Clínica Bem Estar']);
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    return User::factory()->create(['clinic_id' => $clinic->id, 'email' => $email]);
}

// ─── A falha de entrega deixa rastro ──────────────────────────────────────────

it('registra a falha de entrega do e-mail transacional', function (): void {
    $handler = captureLog();
    refuseDelivery('API key is invalid');

    notifyIgnoringFailure(notifiableOwner(), new InviteUserNotification('tok', 'owner@clinica.com', 'Ana Admin'));

    expect(errorRecords($handler))->toHaveCount(1);
});

it('não registra falha quando a entrega do e-mail é bem-sucedida', function (): void {
    $handler = captureLog();

    notifiableOwner()->notify(new InviteUserNotification('tok', 'owner@clinica.com', 'Ana Admin'));

    expect(errorRecords($handler))->toBeEmpty();
});

it('registra a falha em nível de erro, para não ser filtrada pelo nível de log de produção', function (): void {
    $handler = captureLog();
    refuseDelivery('API key is invalid');

    notifyIgnoringFailure(notifiableOwner(), new InviteUserNotification('tok', 'owner@clinica.com', 'Ana Admin'));

    expect($handler->getRecords())->toHaveCount(1)
        ->and($handler->getRecords()[0]->level)->toBe(Level::Error);
});

// ─── O log diz qual e-mail falhou, para quem e por quê ────────────────────────

it('identifica no log qual e-mail transacional falhou', function (BaseNotification $notification, string $expected): void {
    $handler = captureLog();
    refuseDelivery('API key is invalid');

    notifyIgnoringFailure(notifiableOwner(), $notification);

    expect(loggedLines($handler))->toContain($expected);
})->with([
    'convite de colaborador' => [
        fn (): BaseNotification => new InviteUserNotification('tok', 'owner@clinica.com', 'Ana Admin'),
        InviteUserNotification::class,
    ],
    'convite de onboarding' => [
        fn (): BaseNotification => new ClinicOnboardingNotification('tok', 'Clínica Bem Estar', 'owner@clinica.com'),
        ClinicOnboardingNotification::class,
    ],
    'redefinição de senha' => [
        fn (): BaseNotification => new PasswordResetNotification('tok', 'owner@clinica.com'),
        PasswordResetNotification::class,
    ],
    'aviso de senha alterada' => [
        fn (): BaseNotification => new PasswordChangedNotification('owner@clinica.com'),
        PasswordChangedNotification::class,
    ],
]);

it('identifica no log o destinatário que ficou sem o e-mail', function (BaseNotification $notification): void {
    $handler = captureLog();
    refuseDelivery('API key is invalid');

    notifyIgnoringFailure(notifiableOwner('destinatario@clinica.com'), $notification);

    expect(loggedLines($handler))->toContain('destinatario@clinica.com');
})->with([
    'convite de colaborador' => fn (): BaseNotification => new InviteUserNotification('tok', 'destinatario@clinica.com', 'Ana Admin'),
    'convite de onboarding' => fn (): BaseNotification => new ClinicOnboardingNotification('tok', 'Clínica Bem Estar', 'destinatario@clinica.com'),
    'redefinição de senha' => fn (): BaseNotification => new PasswordResetNotification('tok', 'destinatario@clinica.com'),
    'aviso de senha alterada' => fn (): BaseNotification => new PasswordChangedNotification('destinatario@clinica.com'),
]);

it('registra no log o motivo que o provedor devolveu', function (string $reason): void {
    $handler = captureLog();
    refuseDelivery($reason);

    notifyIgnoringFailure(notifiableOwner(), new InviteUserNotification('tok', 'owner@clinica.com', 'Ana Admin'));

    expect(loggedLines($handler))->toContain($reason);
})->with([
    'chave de API inválida' => 'API key is invalid',
    'domínio não verificado' => 'The luxclin.app.br domain is not verified',
    'destinatário recusado' => 'Recipient address rejected: unknown user',
]);

it('identifica no log a clínica cujo convite de onboarding não saiu', function (): void {
    $handler = captureLog();
    refuseDelivery('API key is invalid');

    notifyIgnoringFailure(
        notifiableOwner(),
        new ClinicOnboardingNotification('tok', 'Clínica Bem Estar', 'owner@clinica.com'),
    );

    expect(loggedLines($handler))->toContain('Clínica Bem Estar');
});

// ─── O segredo do convite não vaza para o log ─────────────────────────────────

it('não escreve no log da falha o token que o e-mail carregava', function (BaseNotification $notification): void {
    $handler = captureLog();
    refuseDelivery('API key is invalid');

    notifyIgnoringFailure(notifiableOwner(), $notification);

    expect(loggedLines($handler))->not->toContain(SEGREDO_DO_LINK);
})->with('e-mails com token no link');

it('mantém o token no link do e-mail, de modo que a ausência dele no log seja de fato uma omissão', function (BaseNotification $notification): void {
    expect($notification->toMail()->actionUrl)->toContain(SEGREDO_DO_LINK);
})->with('e-mails com token no link');

// ─── O destinatário registrado é o do convite realmente emitido ───────────────

it('registra o e-mail do owner convidado quando a emissão do convite de onboarding falha', function (): void {
    $clinic = Clinic::factory()->create(['name' => 'Clínica Aurora']);
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);
    $owner = User::factory()->create(['clinic_id' => $clinic->id, 'email' => 'dono@aurora.com']);

    $handler = captureLog();
    refuseDelivery('The aurora.com domain is not verified');

    try {
        app(OnboardingInvitationIssuer::class)->issueFor($clinic, $owner);
    } catch (Throwable) {
        // Falha de entrega provocada; o rastro é o que interessa.
    }

    expect(loggedLines($handler))->toContain('dono@aurora.com')
        ->and(loggedLines($handler))->toContain('Clínica Aurora');
});

// ─── A requisição que originou o convite sobrevive ao provedor fora do ar ─────

it('responde ao convite de colaborador mesmo com o provedor de e-mail recusando entregas', function (): void {
    config(['queue.default' => 'database']);
    refuseDelivery('API key is invalid');

    $clinic = Clinic::factory()->create();
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);
    $admin = User::factory()->create(['clinic_id' => $clinic->id, 'is_active' => true]);
    $admin->assignRole('admin');

    Passport::actingAs($admin);

    $this->postJson('/api/v1/users', [
        'name' => 'Novo Colaborador',
        'email' => 'novo@luxclin.app.br',
        'role' => 'receptionist',
    ])->assertCreated();

    expect(DB::table('jobs')->count())->toBe(1);
});

it('deixa o envio recusado como job falho, sem apagá-lo silenciosamente', function (): void {
    config(['queue.default' => 'database']);
    refuseDelivery('API key is invalid');

    $clinic = Clinic::factory()->create();
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);
    $admin = User::factory()->create(['clinic_id' => $clinic->id, 'is_active' => true]);
    $admin->assignRole('admin');

    Passport::actingAs($admin);

    $this->postJson('/api/v1/users', [
        'name' => 'Novo Colaborador',
        'email' => 'novo@luxclin.app.br',
        'role' => 'receptionist',
    ])->assertCreated();

    $handler = captureLog();

    $this->artisan('queue:work', ['--once' => true, '--tries' => 1]);

    expect(DB::table('failed_jobs')->count())->toBe(1)
        ->and(loggedLines($handler))->toContain(InviteUserNotification::class)
        ->and(loggedLines($handler))->toContain('novo@luxclin.app.br');
});
