<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\InsertDuplicatedPatient;

uses(RefreshDatabase::class);

function failDuplicatedCpfOnQueue(): void
{
    config(['queue.default' => 'database']);

    $clinic = Clinic::factory()->create();
    User::factory()->create(['clinic_id' => $clinic->id, 'cpf' => '123.456.789-09']);

    dispatch(new InsertDuplicatedPatient((string) $clinic->id, [
        'name' => 'Paciente Repetida',
        'cpf' => '123.456.789-09',
        'email' => 'paciente.repetida@exemplo.com',
    ]));
    test()->artisan('queue:work', ['--once' => true, '--tries' => 1]);
}

it('grava no failed_jobs a cadeia inteira da exceção, cada uma com a sua origem, que o failed-jobs:scrub-pii seguinte não reescreve', function (): void {
    failDuplicatedCpfOnQueue();

    $exception = DB::table('failed_jobs')->sole()->exception;

    expect($exception)
        ->toMatch('/^PDOException: SQLSTATE\[23505\].* in \/\S+\/Connection\.php:\d+\nStack trace:\n#0 /s')
        ->toMatch('/\n\nNext '.preg_quote(UniqueConstraintViolationException::class, '/').': SQLSTATE\[23505\].* in \/\S+\/Connection\.php:\d+\nStack trace:\n#0 /s')
        ->and(Artisan::call('failed-jobs:scrub-pii'))->toBe(0)
        ->and(DB::table('failed_jobs')->sole()->exception)->toBe($exception);
});

it('recusa o queue:prune-failed com driver de jobs falhos que não permite prune, em vez de relatar linhas apagadas', function (): void {
    config(['queue.failed.driver' => 'null']);
    app()->forgetInstance('queue.failer');

    expect(fn (): int => Artisan::call('queue:prune-failed', ['--hours' => 24]))->toThrow(LogicException::class);
});

it('devolve à fila pelo queue:retry o job que falhou no registro filtrado e o tira do failed_jobs', function (): void {
    failDuplicatedCpfOnQueue();

    $uuid = DB::table('failed_jobs')->sole()->uuid;

    $this->artisan('queue:retry', ['id' => ['all']])->assertSuccessful();

    expect(DB::table('failed_jobs')->count())->toBe(0)
        ->and(json_decode((string) DB::table('jobs')->sole()->payload, true)['uuid'])->toBe($uuid);
});

it('apaga pelo queue:prune-failed só as linhas do failed_jobs mais velhas que o prazo', function (): void {
    $rows = ['velha' => now()->subHours(48), 'recente' => now()->subHour()];
    $uuids = [];

    foreach ($rows as $key => $failedAt) {
        $uuids[$key] = (string) Str::uuid();

        DB::table('failed_jobs')->insert([
            'uuid' => $uuids[$key],
            'connection' => 'database',
            'queue' => 'default',
            'payload' => json_encode(['uuid' => $uuids[$key]]),
            'exception' => 'RuntimeException: fila indisponível',
            'failed_at' => $failedAt,
        ]);
    }

    $this->artisan('queue:prune-failed', ['--hours' => 24])->assertSuccessful();

    expect(DB::table('failed_jobs')->pluck('uuid')->all())->toBe([$uuids['recente']]);
});
