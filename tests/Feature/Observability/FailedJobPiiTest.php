<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\Support\InsertDuplicatedPatient;

uses(RefreshDatabase::class);

const DUPLICATED_PATIENT = [
    'name' => 'Mariana Teixeira Duplicada',
    'cpf' => '123.456.789-09',
    'phone' => '(11) 98765-4321',
    'email' => 'mariana.teixeira@pacientes.com.br',
    'notes' => 'Alergia a lidocaína relatada na anamnese',
];

function failDuplicatedPatientInsertOnQueue(): string
{
    config(['queue.default' => 'database']);

    $clinic = Clinic::factory()->create();
    User::factory()->create([
        'clinic_id' => $clinic->id,
        'cpf' => DUPLICATED_PATIENT['cpf'],
        'email' => 'outra.paciente@pacientes.com.br',
    ]);

    dispatch(new InsertDuplicatedPatient((string) $clinic->id, DUPLICATED_PATIENT));

    $uuid = json_decode((string) DB::table('jobs')->value('payload'), true)['uuid'];

    test()->artisan('queue:work', ['--once' => true, '--tries' => 1]);

    return $uuid;
}

function expectNoPatientValues(string $text): void
{
    foreach (DUPLICATED_PATIENT as $value) {
        expect($text)->not->toContain($value);
    }

    expect($text)->not->toContain('DETAIL:  Key')
        ->not->toContain('DETAIL: Key');
}

it('grava no failed_jobs a classe, o SQLSTATE, a constraint e o trace de um insert de paciente que viola o cpf único, sem nenhum valor do paciente', function (): void {
    $uuid = failDuplicatedPatientInsertOnQueue();

    $failed = DB::table('failed_jobs')->sole();

    expectNoPatientValues($failed->exception);

    expect($failed->exception)
        ->toContain(UniqueConstraintViolationException::class)
        ->toContain('SQLSTATE[23505]')
        ->toContain('users_clinic_id_cpf_unique')
        ->toContain(InsertDuplicatedPatient::class.'->handle()')
        ->and($failed->uuid)->toBe($uuid)
        ->and($failed->connection)->toBe('database')
        ->and(json_decode($failed->payload, true)['uuid'])->toBe($uuid);
});

it('não deixa valor do paciente no log filtrado da falha do job, mantendo classe, SQLSTATE e constraint', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'log');
    config([
        'logging.default' => 'json',
        'logging.channels.json.handler_with.stream' => $path,
    ]);
    Log::forgetChannel('json');

    failDuplicatedPatientInsertOnQueue();

    $written = str_replace('\\\\', '\\', (string) file_get_contents($path));
    unlink($path);

    expectNoPatientValues($written);

    expect($written)
        ->toContain(UniqueConstraintViolationException::class)
        ->toContain('SQLSTATE[23505]')
        ->toContain('users_clinic_id_cpf_unique');
});
