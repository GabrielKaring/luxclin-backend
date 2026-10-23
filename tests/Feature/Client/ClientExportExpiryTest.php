<?php

declare(strict_types=1);

use App\Enums\ClientExportStatus;
use App\Models\ClientExport;
use App\Models\Clinic;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Passport\Passport;
use League\Flysystem\UnableToDeleteFile;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

const CLIENT_EXPORT_EXPIRY_NOW = '2030-03-10 12:20:00';

function clientExportExpiryOwner(Clinic $clinic): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $user = User::factory()->create(['clinic_id' => $clinic->id, 'is_active' => true]);
    $user->assignRole('owner');

    return $user;
}

function clientExportExpiryPath(ClientExport $export): string
{
    return "clinics/{$export->clinic_id}/exports/clients/{$export->id}.csv";
}

function clientExportExpiryWithFile(User $requester, ClientExportStatus $status, int $expiresInMinutes, bool $pathRecorded = true): ClientExport
{
    $export = ClientExport::factory()->create([
        'clinic_id' => $requester->clinic_id,
        'requested_by' => $requester->id,
        'status' => $status,
        'expires_at' => now()->addMinutes($expiresInMinutes),
    ]);

    Storage::disk(config('clinical.disk'))->put(clientExportExpiryPath($export), "Nome completo\r\n");

    if ($pathRecorded) {
        $export->update(['path' => clientExportExpiryPath($export)]);
    }

    return $export->refresh();
}

function clientExportExpiryRefusingDisk(): FilesystemAdapter
{
    $name = config('clinical.disk');
    $fake = Storage::disk($name);

    $disk = new class($fake->getDriver(), $fake->getAdapter(), $fake->getConfig()) extends FilesystemAdapter
    {
        // Falha como o disco clínico real, que tem `throw` ligado: lança na remoção de um caminho recusado. Não reproduz a falha parcial de um lote.
        public array $refused = [];

        public function delete($paths)
        {
            foreach ((array) $paths as $path) {
                if (in_array($path, $this->refused, true)) {
                    throw UnableToDeleteFile::atLocation($path, 'disco indisponível');
                }
            }

            return parent::delete($paths);
        }
    };

    Storage::set($name, $disk);

    return $disk;
}

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse(CLIENT_EXPORT_EXPIRY_NOW, 'UTC'));
    Storage::fake(config('clinical.disk'));

    $this->clinic = Clinic::factory()->create();
    $this->otherClinic = Clinic::factory()->create();
    $this->owner = clientExportExpiryOwner($this->clinic);
    $this->foreignOwner = clientExportExpiryOwner($this->otherClinic);
});

it('expira de uma vez os pedidos vencidos de todas as clínicas, em qualquer status, apagando o arquivo e o caminho, mesmo com usuário autenticado no contexto', function (): void {
    $disk = Storage::disk(config('clinical.disk'));
    $ready = clientExportExpiryWithFile($this->owner, ClientExportStatus::Ready, -1);
    $foreignReady = clientExportExpiryWithFile($this->foreignOwner, ClientExportStatus::Ready, -60);
    $interrupted = clientExportExpiryWithFile($this->foreignOwner, ClientExportStatus::Processing, -1, pathRecorded: false);
    $pending = ClientExport::factory()->create(['clinic_id' => $this->clinic->id, 'requested_by' => $this->owner->id, 'expires_at' => now()]);
    $failed = ClientExport::factory()->create([
        'clinic_id' => $this->otherClinic->id,
        'requested_by' => $this->foreignOwner->id,
        'status' => ClientExportStatus::Failed,
        'expires_at' => now()->subDay(),
    ]);
    $valid = clientExportExpiryWithFile($this->owner, ClientExportStatus::Ready, 1);
    Passport::actingAs($this->owner);

    $this->artisan('clients:expire-exports')
        ->expectsOutputToContain('5 exportação')
        ->assertSuccessful();

    foreach ([$ready, $foreignReady, $interrupted, $pending, $failed] as $export) {
        expect(ClientExport::query()->withoutGlobalScopes()->findOrFail($export->id))
            ->status->toBe(ClientExportStatus::Expired)
            ->path->toBeNull();
        $disk->assertMissing(clientExportExpiryPath($export));
    }

    expect($valid->fresh())
        ->status->toBe(ClientExportStatus::Ready)
        ->path->toBe(clientExportExpiryPath($valid));
    $disk->assertExists(clientExportExpiryPath($valid));
});

it('expira o pedido cujo arquivo já sumiu do disco e, na execução seguinte, não encontra nada e informa zero', function (): void {
    $export = clientExportExpiryWithFile($this->owner, ClientExportStatus::Ready, -1);
    Storage::disk(config('clinical.disk'))->delete(clientExportExpiryPath($export));

    $this->artisan('clients:expire-exports')->expectsOutputToContain('1 exportação')->assertSuccessful();
    $updatedAt = $export->fresh()->updated_at;

    $this->travel(1)->hours();
    $this->artisan('clients:expire-exports')->expectsOutputToContain('0 exportação')->assertSuccessful();

    expect($export->fresh())
        ->status->toBe(ClientExportStatus::Expired)
        ->updated_at->toEqual($updatedAt);
});

it('mantém o pedido cujo arquivo o disco recusa, expira os outros, termina com falha e expira o recusado na execução seguinte', function (): void {
    $dueInIdOrder = collect([
        clientExportExpiryWithFile($this->owner, ClientExportStatus::Ready, -3),
        clientExportExpiryWithFile($this->owner, ClientExportStatus::Ready, -2),
        clientExportExpiryWithFile($this->foreignOwner, ClientExportStatus::Ready, -1),
    ])->sortBy('id')->values();
    $refused = $dueInIdOrder->first();
    $others = $dueInIdOrder->slice(1);
    $disk = clientExportExpiryRefusingDisk();
    $disk->refused = [clientExportExpiryPath($refused)];

    $this->artisan('clients:expire-exports')
        ->expectsOutputToContain('2 exportação')
        ->assertFailed();

    expect($refused->fresh())
        ->status->toBe(ClientExportStatus::Ready)
        ->path->toBe(clientExportExpiryPath($refused));
    $disk->assertExists(clientExportExpiryPath($refused));

    foreach ($others as $export) {
        expect($export->fresh()->status)->toBe(ClientExportStatus::Expired);
        $disk->assertMissing(clientExportExpiryPath($export));
    }

    $disk->refused = [];
    $this->artisan('clients:expire-exports')
        ->expectsOutputToContain('1 exportação')
        ->assertSuccessful();

    expect($refused->fresh()->status)->toBe(ClientExportStatus::Expired);
    $disk->assertMissing(clientExportExpiryPath($refused));
});
