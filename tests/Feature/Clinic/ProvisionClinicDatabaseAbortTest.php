<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\ClinicSubscription;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\PendingCommand;

uses(DatabaseTruncation::class);

const ABORT_CNPJ = '11222333000181';

const ABORT_OWNER_EMAIL = 'ana@clinica.com';

beforeEach(function (): void {
    Notification::fake();
});

afterEach(function (): void {
    $this->truncateTablesForAllConnections();
});

function provisionAgainstCommittedDatabase(): PendingCommand
{
    return test()->artisan('clinic:provision', [
        'name' => 'Clínica Bem Estar',
        'document' => ABORT_CNPJ,
        'owner-name' => 'Ana Dona',
        'owner-email' => ABORT_OWNER_EMAIL,
        '--plan' => 'profissional',
        '--indefinite' => true,
    ]);
}

function databaseAbortsOnce(string $statementPrefix, string $sqlstate, string $message): void
{
    // O erro vem do próprio PostgreSQL (RAISE com o SQLSTATE), não da disputa entre duas conexões. Ele chega
    // ao serviço como em produção só porque o teste não roda dentro de transação: sob o RefreshDatabase o
    // Laravel trocaria o 40P01 e o 40001 por DeadlockException e deixaria a transação externa abortada.
    $aborted = false;

    DB::connection()->beforeExecuting(function (string $query) use (&$aborted, $statementPrefix, $sqlstate, $message): void {
        if ($aborted || ! str_starts_with($query, $statementPrefix)) {
            return;
        }

        $aborted = true;

        DB::statement(sprintf('do $$ begin raise exception %s using errcode = %s; end $$', DB::getPdo()->quote($message), DB::getPdo()->quote($sqlstate)));
    });
}

it('pede para tentar de novo, sem deixar nada criado, quando o banco aborta a criação da clínica por concorrência', function (string $sqlstate, string $message): void {
    databaseAbortsOnce('insert into "users"', $sqlstate, $message);

    provisionAgainstCommittedDatabase()
        ->expectsOutputToContain('Nada foi criado: tente de novo')
        ->assertFailed();

    expect(Clinic::query()->withTrashed()->count())->toBe(0)
        ->and(User::query()->where('email', ABORT_OWNER_EMAIL)->exists())->toBeFalse()
        ->and(ClinicSubscription::query()->count())->toBe(0);
    Notification::assertNothingSent();
})->with([
    'deadlock' => ['40P01', 'deadlock detected'],
    'falha de serialização' => ['40001', 'could not serialize access due to concurrent update'],
]);

it('deixa propagar o deadlock na emissão do convite, quando a clínica já está gravada, em vez de pedir para tentar de novo', function (): void {
    databaseAbortsOnce('insert into "invitation_tokens"', '40P01', 'deadlock detected');

    expect(fn () => provisionAgainstCommittedDatabase()->run())
        ->toThrow(fn (QueryException $e) => expect($e->getCode())->toBe('40P01'));

    expect(Clinic::query()->where('document', ABORT_CNPJ)->exists())->toBeTrue()
        ->and(User::query()->where('email', ABORT_OWNER_EMAIL)->exists())->toBeTrue();
});
