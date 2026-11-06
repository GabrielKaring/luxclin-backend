<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

const FAILED_JOB_PATIENT_VALUES = ['Mariana Teixeira', '123.456.789-09', 'mariana.teixeira@pacientes.com.br'];

const FAILED_JOB_WITH_SQL = <<<'TXT'
Illuminate\Database\UniqueConstraintViolationException: SQLSTATE[23505]: Unique violation: 7 ERROR:  duplicate key value violates unique constraint "users_clinic_id_cpf_unique"
DETAIL:  Key (clinic_id, cpf)=(7, 123.456.789-09) already exists. (Connection: pgsql, SQL: insert into "users" ("name", "cpf", "email") values (Mariana Teixeira, 123.456.789-09, mariana.teixeira@pacientes.com.br)) in /var/www/html/vendor/laravel/framework/src/Illuminate/Database/Connection.php:838
TXT;

const FAILED_JOB_WITH_DETAIL = <<<'TXT'
PDOException: SQLSTATE[23505]: Unique violation: 7 ERROR:  duplicate key value violates unique constraint "users_email_unique"
DETAIL:  Key (email)=(mariana.teixeira@pacientes.com.br) already exists. in /var/www/html/vendor/laravel/framework/src/Illuminate/Database/Connection.php:584
Stack trace:
#0 {main}
TXT;

const FAILED_JOB_CLEAN = <<<'TXT'
RuntimeException: fila indisponível in /var/www/html/app/Jobs/SendAppointmentReminder.php:41
Stack trace:
#0 {main}
TXT;

/**
 * @return array<string, string>
 */
function seedFailedJobs(): array
{
    $rows = ['sql' => FAILED_JOB_WITH_SQL, 'detail' => FAILED_JOB_WITH_DETAIL, 'clean' => FAILED_JOB_CLEAN];
    $uuids = [];

    foreach ($rows as $key => $exception) {
        $uuids[$key] = (string) Str::uuid();

        DB::table('failed_jobs')->insert([
            'uuid' => $uuids[$key],
            'connection' => 'redis',
            'queue' => 'default',
            'payload' => json_encode(['uuid' => $uuids[$key], 'data' => ['command' => 'O:8:"Paciente":1:{s:5:"email";s:33:"mariana.teixeira@pacientes.com.br";}']]),
            'exception' => $exception,
            'failed_at' => now(),
        ]);
    }

    return $uuids;
}

/**
 * @return array<string, object>
 */
function failedJobsByUuid(): array
{
    return DB::table('failed_jobs')->get()->keyBy('uuid')->all();
}

function scrubFailedJobs(array $options = []): string
{
    expect(Artisan::call('failed-jobs:scrub-pii', $options))->toBe(0);

    return Artisan::output();
}

it('filtra a exceção das linhas antigas do failed_jobs sem tocar no payload, na linha limpa nem na contagem, e a segunda rodada não muda nada', function (): void {
    $uuids = seedFailedJobs();
    $before = failedJobsByUuid();

    $output = scrubFailedJobs();
    $after = failedJobsByUuid();

    expect($output)->toMatch('/\b2\b/')
        ->and($after)->toHaveCount(3)
        ->and($after[$uuids['clean']]->exception)->toBe(FAILED_JOB_CLEAN);

    foreach ($uuids as $uuid) {
        expect($after[$uuid]->payload)->toBe($before[$uuid]->payload);
    }

    foreach (['sql' => 'users_clinic_id_cpf_unique', 'detail' => 'users_email_unique'] as $key => $constraint) {
        expect($after[$uuids[$key]]->exception)
            ->toContain('SQLSTATE[23505]')
            ->toContain($constraint)
            ->not->toContain('DETAIL:  Key');

        foreach (FAILED_JOB_PATIENT_VALUES as $value) {
            expect($after[$uuids[$key]]->exception)->not->toContain($value);
        }
    }

    $secondOutput = scrubFailedJobs();

    foreach (FAILED_JOB_PATIENT_VALUES as $value) {
        expect($output)->not->toContain($value);
    }

    expect($secondOutput)->toMatch('/\b0\b/')
        ->and(failedJobsByUuid())->toEqual($after);
});

it('no dry-run só conta as linhas que mudariam, sem gravar nada nem imprimir o conteúdo delas', function (): void {
    seedFailedJobs();
    $before = failedJobsByUuid();

    $output = scrubFailedJobs(['--dry-run' => true]);

    expect($output)->toMatch('/\b2\b/')
        ->not->toContain('SQLSTATE')
        ->and(failedJobsByUuid())->toEqual($before);

    foreach (FAILED_JOB_PATIENT_VALUES as $value) {
        expect($output)->not->toContain($value);
    }
});
