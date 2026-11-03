<?php

declare(strict_types=1);

use App\Jobs\AnalyzeClientImportChunk;
use App\Jobs\ImportClientsChunk;
use App\Models\ClientImport;
use App\Models\Clinic;
use App\Models\User;
use Illuminate\Broadcasting\BroadcastException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Passport\Passport;
use Tests\Support\ClientImportCsv;
use Tests\Support\ClientImportWorker;
use Tests\Support\RecordingBroadcaster;

uses(RefreshDatabase::class);

const CLIENT_IMPORT_BROADCAST_URL = '/api/v1/clients/imports';

const CLIENT_IMPORT_BROADCAST_EVENT = 'clients.import.updated';

function clientImportBroadcastUpload(User $actor, int $rows): string
{
    Passport::actingAs($actor);

    return test()->post(CLIENT_IMPORT_BROADCAST_URL, ['file' => ClientImportCsv::uploadOf($rows)], ['Accept' => 'application/json'])
        ->assertStatus(202)
        ->json('data.id');
}

function clientImportBroadcastConfirmed(RecordingBroadcaster $broadcaster, User $actor, int $rows): string
{
    $id = clientImportBroadcastUpload($actor, $rows);
    Queue::fake();
    $broadcaster->published = [];
    Passport::actingAs($actor);

    test()->postJson(CLIENT_IMPORT_BROADCAST_URL."/{$id}/confirm")->assertStatus(202);

    return $id;
}

/**
 * @return list<array{channels: list<string>, event: string, payload: array<string, mixed>}>
 */
function clientImportBroadcastsOf(RecordingBroadcaster $broadcaster, string $importId): array
{
    return array_values(array_filter($broadcaster->published, fn (array $sent): bool => $sent['payload']['id'] === $importId));
}

beforeEach(function (): void {
    Storage::fake(config('clinical.disk'));

    $this->broadcaster = new RecordingBroadcaster;
    Broadcast::extend('recording', fn (): RecordingBroadcaster => $this->broadcaster);
    config([
        'broadcasting.connections.recording' => ['driver' => 'recording'],
        'broadcasting.default' => 'recording',
    ]);

    $this->clinic = Clinic::factory()->create();
    $this->otherClinic = Clinic::factory()->create();
    $this->admin = ClientImportCsv::member($this->clinic, 'admin');
    $this->foreignAdmin = ClientImportCsv::member($this->otherClinic, 'admin');
});

it('avisa o progresso a cada lote, com processed crescente até a análise pronta, só no canal privado de quem pediu', function (): void {
    $mine = clientImportBroadcastUpload($this->admin, 501);
    $theirs = clientImportBroadcastUpload($this->foreignAdmin, 1);

    $sent = clientImportBroadcastsOf($this->broadcaster, $mine);
    $processed = array_column(array_column($sent, 'payload'), 'processed');

    expect(count($sent) + count(clientImportBroadcastsOf($this->broadcaster, $theirs)))->toBe(count($this->broadcaster->published))
        ->and(array_unique(array_column($sent, 'event')))->toBe([CLIENT_IMPORT_BROADCAST_EVENT])
        ->and(array_unique(array_merge(...array_column($sent, 'channels'))))->toBe(["private-users.{$this->admin->id}"])
        ->and($sent)->toContain([
            'channels' => ["private-users.{$this->admin->id}"],
            'event' => CLIENT_IMPORT_BROADCAST_EVENT,
            'payload' => ['id' => $mine, 'status' => 'analyzing', 'processed' => 500, 'total' => 501],
        ])
        ->and(end($sent)['payload'])->toBe(['id' => $mine, 'status' => 'analyzed', 'processed' => 501, 'total' => 501])
        ->and($processed)->toBe(array_values(collect($processed)->sort()->all()))
        ->and(array_unique(array_merge(...array_column(clientImportBroadcastsOf($this->broadcaster, $theirs), 'channels'))))
        ->toBe(["private-users.{$this->foreignAdmin->id}"]);
});

it('avisa a nova análise e a análise que falhou como mudança de status', function (): void {
    Queue::fake();
    $import = ClientImport::factory()->create([
        'clinic_id' => $this->clinic->id,
        'requested_by' => $this->admin->id,
        'total_rows' => 3,
        'processed_rows' => 3,
    ]);
    Passport::actingAs($this->admin);

    $this->postJson(CLIENT_IMPORT_BROADCAST_URL."/{$import->id}/preview")->assertStatus(202);

    app('auth')->forgetGuards();
    Queue::pushed(AnalyzeClientImportChunk::class)->sole()->failed(new RuntimeException('tentativas esgotadas'));

    expect(array_column($this->broadcaster->published, 'payload'))->toBe([
        ['id' => $import->id, 'status' => 'analyzing', 'processed' => 0, 'total' => 3],
        ['id' => $import->id, 'status' => 'analysis_failed', 'processed' => 0, 'total' => 3],
    ]);
});

it('conclui a análise em lotes e reporta a falha quando o servidor de WebSocket está fora do ar', function (): void {
    Exceptions::fake();
    config([
        'broadcasting.default' => 'reverb',
        'broadcasting.connections.reverb.key' => 'app-key',
        'broadcasting.connections.reverb.secret' => 'app-secret',
        'broadcasting.connections.reverb.app_id' => 'luxclin',
        'broadcasting.connections.reverb.options' => ['host' => '127.0.0.1', 'port' => 1, 'scheme' => 'http', 'useTLS' => false],
    ]);
    Broadcast::purge('reverb');

    $id = clientImportBroadcastUpload($this->admin, 501);

    $this->getJson(CLIENT_IMPORT_BROADCAST_URL."/{$id}")
        ->assertOk()
        ->assertJsonPath('data.status', 'analyzed')
        ->assertJsonPath('data.totals', ['rows' => 501, 'valid' => 501, 'duplicated' => 0, 'rejected' => 0]);

    Exceptions::assertReported(BroadcastException::class);
});

it('avisa a importação no confirm, a cada lote de 100 com processed crescente e na conclusão, só no canal privado de quem pediu', function (): void {
    $id = clientImportBroadcastConfirmed($this->broadcaster, $this->admin, 250);

    ClientImportWorker::drain(ImportClientsChunk::class);

    expect($this->broadcaster->published)->toBe(array_map(fn (array $payload): array => [
        'channels' => ["private-users.{$this->admin->id}"],
        'event' => CLIENT_IMPORT_BROADCAST_EVENT,
        'payload' => ['id' => $id, ...$payload, 'total' => 250],
    ], [
        ['status' => 'importing', 'processed' => 0],
        ['status' => 'importing', 'processed' => 100],
        ['status' => 'importing', 'processed' => 200],
        ['status' => 'importing', 'processed' => 250],
        ['status' => 'completed', 'processed' => 250],
    ]));
});

it('avisa a importação que falhou como mudança de status, com o parcial', function (): void {
    $id = clientImportBroadcastConfirmed($this->broadcaster, $this->admin, 150);
    ClientImportWorker::run(ClientImportWorker::nextPending(ImportClientsChunk::class));

    app('auth')->forgetGuards();
    ClientImportWorker::nextPending(ImportClientsChunk::class)->failed(new RuntimeException('tentativas esgotadas'));

    expect(array_column($this->broadcaster->published, 'payload'))->toBe([
        ['id' => $id, 'status' => 'importing', 'processed' => 0, 'total' => 150],
        ['id' => $id, 'status' => 'importing', 'processed' => 100, 'total' => 150],
        ['id' => $id, 'status' => 'import_failed', 'processed' => 100, 'total' => 150],
    ])
        ->and(array_unique(array_merge(...array_column($this->broadcaster->published, 'channels'))))->toBe(["private-users.{$this->admin->id}"]);
});
