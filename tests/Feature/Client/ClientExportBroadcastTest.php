<?php

declare(strict_types=1);

use App\Enums\ClientExportStatus;
use App\Models\ClientExport;
use App\Models\Clinic;
use App\Models\User;
use App\Repositories\Contracts\ClientExportAuditRepositoryInterface;
use App\Services\Client\ClientExportService;
use Illuminate\Broadcasting\BroadcastException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\FailingClientExportCompletionAudit;
use Tests\Support\RecordingBroadcaster;

uses(RefreshDatabase::class);

function clientExportBroadcastMember(Clinic $clinic, string $role, array $attributes = []): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $user = User::factory()->create(['is_active' => true, ...$attributes, 'clinic_id' => $clinic->id]);
    $user->assignRole($role);

    return $user;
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
    $this->service = app(ClientExportService::class);
});

it('avisa cada pedido pronto uma única vez, só no canal privado de quem pediu, com apenas o id e o status', function (): void {
    clientExportBroadcastMember($this->clinic, 'client', [
        'name' => 'Maria Souza',
        'cpf' => '52998224725',
        'email' => 'maria@example.com',
    ]);
    $admin = clientExportBroadcastMember($this->clinic, 'admin');
    $otherOwner = clientExportBroadcastMember($this->otherClinic, 'owner');

    $mine = $this->service->request($admin);
    $theirs = $this->service->request($otherOwner);

    expect($this->broadcaster->published)->toBe([
        [
            'channels' => ["private-users.{$admin->id}"],
            'event' => 'clients.export.finished',
            'payload' => ['id' => $mine->id, 'status' => 'ready'],
        ],
        [
            'channels' => ["private-users.{$otherOwner->id}"],
            'event' => 'clients.export.finished',
            'payload' => ['id' => $theirs->id, 'status' => 'ready'],
        ],
    ]);
});

it('avisa o pedido que falhou com o status failed, sem um aviso de pronto antes', function (): void {
    $this->app->bind(ClientExportAuditRepositoryInterface::class, FailingClientExportCompletionAudit::class);
    $owner = clientExportBroadcastMember($this->clinic, 'owner');

    expect(fn () => $this->service->request($owner))->toThrow(RuntimeException::class);

    expect($this->broadcaster->published)->toBe([[
        'channels' => ["private-users.{$owner->id}"],
        'event' => 'clients.export.finished',
        'payload' => ['id' => ClientExport::query()->sole()->id, 'status' => 'failed'],
    ]]);
});

it('mantém o pedido pronto com o arquivo no disco e reporta a falha quando o servidor de WebSocket está fora do ar', function (): void {
    Exceptions::fake();
    config([
        'broadcasting.default' => 'reverb',
        'broadcasting.connections.reverb.key' => 'app-key',
        'broadcasting.connections.reverb.secret' => 'app-secret',
        'broadcasting.connections.reverb.app_id' => 'luxclin',
        'broadcasting.connections.reverb.options' => ['host' => '127.0.0.1', 'port' => 1, 'scheme' => 'http', 'useTLS' => false],
    ]);
    Broadcast::purge('reverb');
    $owner = clientExportBroadcastMember($this->clinic, 'owner');

    $export = $this->service->request($owner)->fresh();

    expect($export->status)->toBe(ClientExportStatus::Ready)
        ->and(Storage::disk(config('clinical.disk'))->exists($export->path))->toBeTrue();

    Exceptions::assertReported(BroadcastException::class);
});
