<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\User;
use App\Services\Observability\PiiScrubber;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\InsertPatientRecord;

uses(RefreshDatabase::class);

const MULTILINE_NOTE_LINES = ['Paciente relata reação na face', 'Alergia a lidocaina', 'Evitar anestésico tópico'];

const MULTILINE_EMAIL_LINES = ['nota da paciente', 'segunda linha secreta'];

const FAILED_JOB_WITH_MULTILINE_DETAIL = <<<'TXT'
Illuminate\Database\QueryException: SQLSTATE[23502]: Not null violation: 7 ERROR:  null value in column "name" of relation "users" violates not-null constraint
DETAIL:  Failing row contains (Mariana Teixeira, Paciente relata reação na face
Alergia a lidocaina
Evitar anestésico tópico, null). in /var/www/html/vendor/laravel/framework/src/Illuminate/Database/Connection.php:838

Next PDOException: SQLSTATE[23505]: Unique violation: 7 ERROR:  duplicate key value violates unique constraint "users_email_unique"
DETAIL:  Key (email)=(nota da paciente
segunda linha secreta) already exists. in /var/www/html/vendor/laravel/framework/src/Illuminate/Database/Connection.php:584
Stack trace:
#0 {main}
TXT;

function expectNoneOf(string $text, array $lines): void
{
    foreach ($lines as $line) {
        expect($text)->not->toContain($line);
    }
}

function failPatientInsertOnQueue(?string $name, array $attributes): void
{
    config(['queue.default' => 'database']);

    $clinic = Clinic::factory()->create();
    User::factory()->create(['clinic_id' => $clinic->id, 'cpf' => '123.456.789-09']);

    dispatch(new InsertPatientRecord((string) $clinic->id, $name, $attributes));

    test()->artisan('queue:work', ['--once' => true, '--tries' => 1]);
}

it('não grava no failed_jobs nenhuma linha de um texto multilinha que o Postgres imprime no DETAIL de uma violação de not null', function (): void {
    failPatientInsertOnQueue(null, ['notes' => implode("\n", MULTILINE_NOTE_LINES)]);

    $exception = DB::table('failed_jobs')->sole()->exception;

    expectNoneOf($exception, MULTILINE_NOTE_LINES);

    expect($exception)
        ->toContain('SQLSTATE[23502]')
        ->toContain('column "name" of relation "users"');
});

it('filtra no texto de log e Sentry todas as linhas de um valor multilinha que o Postgres imprime no DETAIL da chave duplicada, mantendo SQLSTATE e constraint', function (): void {
    $email = implode("\n", MULTILINE_EMAIL_LINES);

    DB::table('users')->insert(['id' => (string) Str::uuid(), 'name' => 'Primeira', 'email' => $email]);

    try {
        DB::transaction(fn (): bool => DB::table('users')->insert(['id' => (string) Str::uuid(), 'name' => 'Segunda', 'email' => $email]));

        $this->fail('esperava uma QueryException por violação de unicidade de e-mail.');
    } catch (QueryException $exception) {
        $scrubbed = PiiScrubber::text($exception->getMessage());

        expectNoneOf($scrubbed, MULTILINE_EMAIL_LINES);

        expect($scrubbed)
            ->toContain('SQLSTATE[23505]')
            ->toContain('users_email_unique');
    }
});

it('filtra pelo failed-jobs:scrub-pii todas as linhas do valor multilinha de um DETAIL gravado antes do filtro, nas duas exceções encadeadas', function (): void {
    $uuid = (string) Str::uuid();

    DB::table('failed_jobs')->insert([
        'uuid' => $uuid,
        'connection' => 'redis',
        'queue' => 'default',
        'payload' => json_encode(['uuid' => $uuid]),
        'exception' => FAILED_JOB_WITH_MULTILINE_DETAIL,
        'failed_at' => now(),
    ]);

    expect(Artisan::call('failed-jobs:scrub-pii'))->toBe(0);

    $exception = DB::table('failed_jobs')->sole()->exception;

    expectNoneOf($exception, [...MULTILINE_NOTE_LINES, ...MULTILINE_EMAIL_LINES, 'Mariana Teixeira']);

    expect($exception)
        ->toContain('SQLSTATE[23502]')
        ->toContain('SQLSTATE[23505]')
        ->toContain('users_email_unique');
});

it('não grava no failed_jobs o argumento string de um frame do trace quando o PHP inclui os argumentos', function (): void {
    $previous = [
        'zend.exception_ignore_args' => ini_set('zend.exception_ignore_args', '0'),
        'zend.exception_string_param_max_len' => ini_set('zend.exception_string_param_max_len', '15'),
    ];

    try {
        failPatientInsertOnQueue('Mariana Teixeira', ['cpf' => '123.456.789-09']);
    } finally {
        foreach ($previous as $directive => $value) {
            ini_set($directive, (string) $value);
        }
    }

    $exception = DB::table('failed_jobs')->sole()->exception;

    expect($exception)
        ->not->toContain('Mariana Teix')
        ->toContain('SQLSTATE[23505]')
        ->toContain('users_clinic_id_cpf_unique')
        ->toContain(InsertPatientRecord::class.'->handle()');
});
