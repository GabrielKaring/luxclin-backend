<?php

declare(strict_types=1);

use App\Jobs\AnalyzeClientImportChunk;
use App\Jobs\ImportClientsChunk;
use App\Models\ClientImport;
use App\Models\ClientImportRow;
use App\Models\Clinic;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use League\Flysystem\UnableToDeleteFile;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\ClientImportCsv;
use Tests\Support\ClientImportWorker;
use Tests\Support\TruncatesDatabase;

uses(TruncatesDatabase::class);

function clientImportRaceRow(User $requester, string $status): array
{
    return [
        'id' => (string) Str::uuid(),
        'clinic_id' => $requester->clinic_id,
        'requested_by' => $requester->id,
        'status' => $status,
        'disk' => 'clinical',
        'header' => '[]',
        'mapping' => '{}',
        'total_rows' => 1,
        'processed_rows' => 0,
        'expires_at' => now()->addDay(),
        'created_at' => now(),
        'updated_at' => now(),
    ];
}

function clientImportRivalCommitsBeforeInsert(User $rival): void
{
    $done = false;

    DB::connection()->beforeExecuting(function (string $query) use (&$done, $rival): void {
        if ($done || ! str_starts_with($query, 'insert into "client_imports"')) {
            return;
        }

        $done = true;

        DB::connection('concurrent')->table('client_imports')->insert(clientImportRaceRow($rival, 'analyzing'));
    });
}

function clientImportRivalPatientCommitsBeforeInsertOf(string $cpf, array $rival): void
{
    $done = false;

    DB::connection()->beforeExecuting(function (string $query, array $bindings) use (&$done, $cpf, $rival): void {
        if ($done || ! str_starts_with($query, 'insert into "users"') || ! in_array($cpf, $bindings, true)) {
            return;
        }

        $done = true;

        DB::connection('concurrent')->table('users')->insert([
            ...User::factory()->make()->getAttributes(),
            'id' => (string) Str::uuid(),
            'birth_date' => '1990-01-01',
            'phone' => '(48) 99999-0000',
            'gender' => 'female',
            'created_at' => now(),
            'updated_at' => now(),
            ...$rival,
        ]);
    });
}

function clientImportConcurrencyRow(ClientImport $import, int $line): ClientImportRow
{
    return ClientImportRow::query()->withoutGlobalScope('tenant')->where('client_import_id', $import->id)->where('line', $line)->sole();
}

function clientImportDiskRefusingDelete(): void
{
    $name = config('clinical.disk');
    $fake = Storage::disk($name);

    $disk = new class($fake->getDriver(), $fake->getAdapter(), $fake->getConfig()) extends FilesystemAdapter
    {
        // Falha como o disco clínico real, que tem `throw` ligado: lança em toda remoção, sem distinguir caminho.
        public function delete($paths)
        {
            throw UnableToDeleteFile::atLocation((string) current((array) $paths), 'disco indisponível');
        }
    };

    Storage::set($name, $disk);
}

beforeEach(function (): void {
    config(['database.connections.concurrent' => config('database.connections.pgsql')]);

    Storage::fake(config('clinical.disk'));
    Queue::fake();

    $this->clinic = Clinic::factory()->create();
    $this->otherClinic = Clinic::factory()->create();
    $this->owner = ClientImportCsv::member($this->clinic, 'owner');
    $this->admin = ClientImportCsv::member($this->clinic, 'admin');
    $this->foreignAdmin = ClientImportCsv::member($this->otherClinic, 'admin');
});

it('o banco barra o segundo pedido ativo da mesma clínica e aceita o encerrado e o de outra clínica', function (string $secondStatus): void {
    DB::table('client_imports')->insert(clientImportRaceRow($this->owner, 'analyzing'));

    expect(fn () => DB::table('client_imports')->insert(clientImportRaceRow($this->admin, $secondStatus)))
        ->toThrow(UniqueConstraintViolationException::class);

    DB::table('client_imports')->insert(clientImportRaceRow($this->admin, 'analyzed'));
    DB::table('client_imports')->insert(clientImportRaceRow($this->foreignAdmin, 'importing'));

    expect(DB::table('client_imports')->count())->toBe(3);
})->with(['analyzing', 'importing']);

it('responde 409 ao pedido que perde a corrida para o de um colega, sem deixar pedido nem arquivo seu', function (): void {
    clientImportRivalCommitsBeforeInsert($this->owner);
    Passport::actingAs($this->admin);

    $this->post('/api/v1/clients/imports', ['file' => ClientImportCsv::upload([ClientImportCsv::row(1)])], ['Accept' => 'application/json'])
        ->assertConflict()
        ->assertJsonPath('code', 'RESOURCE_CONFLICT')
        ->assertJsonPath('message', 'Já existe uma importação de pacientes em andamento nesta clínica. Aguarde terminar.');

    expect(DB::table('client_imports')->pluck('requested_by')->all())->toBe([$this->owner->id])
        ->and(Storage::disk(config('clinical.disk'))->allFiles())->toBe([]);

    Queue::assertNothingPushed();
});

it('mantém o 409 do contrato ao pedido que perde a corrida quando o disco falha ao remover o arquivo dele', function (): void {
    clientImportDiskRefusingDelete();
    clientImportRivalCommitsBeforeInsert($this->owner);
    Passport::actingAs($this->admin);

    $this->post('/api/v1/clients/imports', ['file' => ClientImportCsv::upload([ClientImportCsv::row(1)])], ['Accept' => 'application/json'])
        ->assertConflict()
        ->assertJsonPath('code', 'RESOURCE_CONFLICT')
        ->assertJsonPath('message', 'Já existe uma importação de pacientes em andamento nesta clínica. Aguarde terminar.');

    expect(DB::table('client_imports')->pluck('requested_by')->all())->toBe([$this->owner->id]);

    Queue::assertNothingPushed();
});

it('conclui o lote quando o paciente com o mesmo CPF é gravado por outra conexão no meio dele, marcando a linha como Já cadastrado sem paciente em dobro', function (): void {
    Passport::actingAs($this->admin);
    $id = $this->post('/api/v1/clients/imports', ['file' => ClientImportCsv::upload([ClientImportCsv::row(1), ClientImportCsv::row(2), ClientImportCsv::row(3)])], ['Accept' => 'application/json'])
        ->assertStatus(202)
        ->json('data.id');
    ClientImportWorker::drain(AnalyzeClientImportChunk::class);
    $import = ClientImport::query()->withoutGlobalScope('tenant')->findOrFail($id);

    clientImportRivalPatientCommitsBeforeInsertOf(ClientImportCsv::cpf(2), ['clinic_id' => $this->clinic->id, 'cpf' => ClientImportCsv::cpf(2)]);
    Passport::actingAs($this->admin);
    $this->postJson("/api/v1/clients/imports/{$id}/confirm")->assertStatus(202);
    ClientImportWorker::drain(ImportClientsChunk::class);

    expect($import->fresh()->status->value)->toBe('completed')
        ->and($import->fresh()->result)->toBe(['imported' => 2, 'duplicated' => 1, 'rejected' => 0])
        ->and(clientImportConcurrencyRow($import, 3)->errors)->toBe([['column' => null, 'header' => null, 'field' => null, 'value' => null, 'message' => 'Já cadastrado']])
        ->and(User::query()->withoutGlobalScopes()->where('cpf', ClientImportCsv::cpf(2))->count())->toBe(1)
        ->and(User::query()->withoutGlobalScopes()->whereIn('cpf', [ClientImportCsv::cpf(1), ClientImportCsv::cpf(3)])->pluck('clinic_id')->unique()->all())->toBe([$this->clinic->id]);
});

it('grava sem e-mail e com aviso a paciente cujo e-mail outra conexão grava no meio do lote', function (): void {
    Passport::actingAs($this->admin);
    $id = $this->post('/api/v1/clients/imports', ['file' => ClientImportCsv::upload([ClientImportCsv::row(1), ClientImportCsv::row(2, ['email' => 'maria@exemplo.com'])])], ['Accept' => 'application/json'])
        ->assertStatus(202)
        ->json('data.id');
    ClientImportWorker::drain(AnalyzeClientImportChunk::class);
    $import = ClientImport::query()->withoutGlobalScope('tenant')->findOrFail($id);

    clientImportRivalPatientCommitsBeforeInsertOf(ClientImportCsv::cpf(2), ['clinic_id' => $this->otherClinic->id, 'cpf' => ClientImportCsv::cpf(900), 'email' => 'maria@exemplo.com']);
    Passport::actingAs($this->admin);
    $this->postJson("/api/v1/clients/imports/{$id}/confirm")->assertStatus(202);
    ClientImportWorker::drain(ImportClientsChunk::class);

    $row = clientImportConcurrencyRow($import, 3);

    expect($import->fresh()->result)->toBe(['imported' => 2, 'duplicated' => 0, 'rejected' => 0])
        ->and($row->status->value)->toBe('imported')
        ->and(User::query()->withoutGlobalScopes()->findOrFail($row->client_id)->email)->toBeNull()
        ->and($row->warnings)->toHaveCount(1)
        ->and($row->warnings[0]['message'])->toBe('E-mail: e-mail não importado: endereço já em uso');
});

it('conclui o pedido e registra a conclusão quando o disco falha ao apagar o arquivo enviado no desfecho', function (): void {
    Passport::actingAs($this->admin);
    $id = $this->post('/api/v1/clients/imports', ['file' => ClientImportCsv::upload([ClientImportCsv::row(1)])], ['Accept' => 'application/json'])
        ->assertStatus(202)
        ->json('data.id');
    ClientImportWorker::drain(AnalyzeClientImportChunk::class);
    Passport::actingAs($this->admin);
    $this->postJson("/api/v1/clients/imports/{$id}/confirm")->assertStatus(202);
    clientImportDiskRefusingDelete();

    ClientImportWorker::drain(ImportClientsChunk::class);

    expect(ClientImport::query()->withoutGlobalScope('tenant')->findOrFail($id)->status->value)->toBe('completed')
        ->and(Activity::query()->where('log_name', 'client-imports')->where('description', 'client_import.completed')->where('properties->import_id', $id)->count())->toBe(1)
        ->and(Storage::disk(config('clinical.disk'))->exists("clinics/{$this->clinic->id}/imports/clients/{$id}/source.csv"))->toBeTrue();
});
