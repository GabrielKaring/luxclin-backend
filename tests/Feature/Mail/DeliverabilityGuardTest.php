<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\UndeliverableAddress;
use App\Models\User;
use App\Notifications\PasswordChangedNotification;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Notification as BaseNotification;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\LogRecord;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create();
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
});

function guardedUser(string $email): User
{
    return User::factory()->create(['clinic_id' => test()->clinic->id, 'email' => $email]);
}

/** @return list<string> */
function queuedRecipients(): array
{
    $recipients = [];

    Queue::assertPushed(
        SendQueuedNotifications::class,
        function (SendQueuedNotifications $job) use (&$recipients): bool {
            foreach ($job->notifiables as $notifiable) {
                $recipients[] = $notifiable->email;
            }

            return true;
        },
    );

    return $recipients;
}

function captureGuardLog(): TestHandler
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

it('enfileira o e-mail apenas para os endereços que ainda recebem', function (): void {
    UndeliverableAddress::factory()->create(['address' => 'morta@clinica.com']);
    UndeliverableAddress::factory()->transient()->create(['address' => 'cheia@clinica.com']);
    UndeliverableAddress::factory()->expired()->create(['address' => 'liberada@clinica.com']);

    Queue::fake();

    foreach (['morta@clinica.com', 'cheia@clinica.com', 'liberada@clinica.com', 'ativa@clinica.com'] as $email) {
        guardedUser($email)->notify(new PasswordChangedNotification($email));
    }

    expect(queuedRecipients())->toBe(['liberada@clinica.com', 'ativa@clinica.com']);
});

it('recusa também o envio imediato para endereço bloqueado', function (): void {
    UndeliverableAddress::factory()->create(['address' => 'morta@clinica.com']);

    Notification::fake();

    $bloqueado = guardedUser('morta@clinica.com');
    $ativo = guardedUser('ativa@clinica.com');

    $bloqueado->notifyNow(new PasswordChangedNotification('morta@clinica.com'));
    $ativo->notifyNow(new PasswordChangedNotification('ativa@clinica.com'));

    Notification::assertNothingSentTo($bloqueado);
    Notification::assertSentTo($ativo, PasswordChangedNotification::class);
});

it('deixa passar a notificação que não usa o canal de e-mail, mesmo com o endereço bloqueado', function (): void {
    UndeliverableAddress::factory()->create(['address' => 'morta@clinica.com']);

    Notification::fake();

    $bloqueado = guardedUser('morta@clinica.com');
    $semEmail = new class extends BaseNotification
    {
        /** @return list<string> */
        public function via(): array
        {
            return ['database'];
        }
    };

    $bloqueado->notify($semEmail);

    Notification::assertSentTo($bloqueado, $semEmail::class);
});

it('registra o motivo da recusa e encontra o endereço gravado em outra caixa', function (): void {
    $registro = UndeliverableAddress::factory()->transient()->create(['address' => 'DEVOLVIDA@Clinica.com']);
    $handler = captureGuardLog();

    Queue::fake();

    guardedUser('devolvida@clinica.com')->notify(new PasswordChangedNotification('devolvida@clinica.com'));

    Queue::assertNothingPushed();

    $recusa = collect($handler->getRecords())
        ->first(fn (LogRecord $record): bool => $record->level === Level::Warning);

    expect($recusa)->not->toBeNull()
        ->and($recusa->context)->toBe([
            'notification' => PasswordChangedNotification::class,
            'recipient' => 'devolvida@clinica.com',
            'classification' => 'transient',
            'blocked_until' => $registro->blocked_until->toIso8601String(),
        ]);
});

it('recusa no banco uma classificação fora das que o sistema sabe tratar', function (): void {
    expect(fn (): bool => DB::table('undeliverable_addresses')->insert([
        'id' => Str::uuid()->toString(),
        'address' => 'lixo@clinica.com',
        'classification' => 'nao-existe',
        'blocked_until' => null,
        'reported_at' => now(),
    ]))->toThrow(QueryException::class);
});
