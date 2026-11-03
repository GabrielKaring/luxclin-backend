<?php

declare(strict_types=1);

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
use Tests\Support\ClientImportCsv;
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
