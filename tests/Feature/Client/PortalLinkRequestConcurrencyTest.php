<?php

declare(strict_types=1);

use App\Enums\PortalLinkRequestStatus;
use App\Exceptions\ResourceConflictException;
use App\Models\Clinic;
use App\Models\PortalLinkRequest;
use App\Models\User;
use App\Services\Client\PortalLinkRequestService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\TruncatesDatabase;

uses(TruncatesDatabase::class);

const PORTAL_LINK_RACE_LOCK_NOT_AVAILABLE = '55P03';

function portalLinkRaceRivalApproves(User $actor, string $requestId): string
{
    $original = config('database.default');

    config(['database.default' => 'concurrent']);

    try {
        DB::connection('concurrent')->statement("set lock_timeout = '200ms'");

        $request = PortalLinkRequest::query()->findOrFail($requestId);
        app(PortalLinkRequestService::class)->approve($actor, $request);

        return 'aprovou';
    } catch (ResourceConflictException) {
        return 'conflito';
    } catch (QueryException $e) {
        return (string) ($e->errorInfo[0] ?? $e->getCode());
    } finally {
        config(['database.default' => $original]);
    }
}

function portalLinkRaceRequest(User $record, string $email, string $password): PortalLinkRequest
{
    return PortalLinkRequest::factory()->create([
        'clinic_id' => $record->clinic_id,
        'client_id' => $record->id,
        'name' => 'Maria Informada no Portal',
        'email' => $email,
        'phone' => null,
        'password_hash' => Hash::make($password),
        'status' => PortalLinkRequestStatus::Pending,
        'decided_by' => null,
        'decided_at' => null,
    ]);
}

beforeEach(function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        $this->markTestSkipped('A corrida depende do isolamento READ COMMITTED e das travas do PostgreSQL.');
    }

    config(['database.connections.concurrent' => config('database.connections.pgsql')]);
    Notification::fake();

    $this->clinic = Clinic::factory()->create();
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
    $this->admin = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $this->admin->assignRole('admin');

    $this->record = User::factory()->unverified()->create([
        'clinic_id' => $this->clinic->id,
        'cpf' => '52998224725',
        'email' => null,
        'password' => null,
        'is_active' => true,
    ]);
});

afterEach(function (): void {
    DB::setDefaultConnection('pgsql');

    if (DB::getDriverName() === 'pgsql') {
        while (DB::connection()->transactionLevel() > 0) {
            DB::connection()->rollBack();
        }

        if (array_key_exists('concurrent', DB::getConnections())) {
            while (DB::connection('concurrent')->transactionLevel() > 0) {
                DB::connection('concurrent')->rollBack();
            }

            DB::purge('concurrent');
        }
    }
});

it('aprova só um de dois pedidos da mesma ficha aprovados ao mesmo tempo e recusa o outro com conflito', function (): void {
    $primeiro = portalLinkRaceRequest($this->record, 'primeira@email.com.br', 'PrimeiraSenha@2026');
    $segundo = portalLinkRaceRequest($this->record, 'segunda@email.com.br', 'SegundaSenha@2026');
    $senhas = [$primeiro->id => 'PrimeiraSenha@2026', $segundo->id => 'SegundaSenha@2026'];

    $probe = new stdClass;
    $probe->armed = false;
    $probe->rival = null;

    DB::listen(function (QueryExecuted $query) use ($probe, $segundo): void {
        if (! $probe->armed || $probe->rival !== null || $query->connectionName !== 'pgsql') {
            return;
        }

        if (! str_contains($query->sql, '"users"') || ! in_array($this->record->id, $query->bindings, true)) {
            return;
        }

        $probe->rival = 'em curso';
        $probe->rival = portalLinkRaceRivalApproves($this->admin, $segundo->id);
    });

    Passport::actingAs($this->admin);

    $probe->armed = true;
    $response = $this->postJson("/api/v1/portal-link-requests/{$primeiro->id}/approve");
    $probe->armed = false;

    expect($probe->rival)->not->toBeNull();

    $rival = $probe->rival === PORTAL_LINK_RACE_LOCK_NOT_AVAILABLE
        ? portalLinkRaceRivalApproves($this->admin, $segundo->id)
        : $probe->rival;

    $main = match ($response->getStatusCode()) {
        200 => 'aprovou',
        409 => $response->json('code') === 'RESOURCE_CONFLICT' ? 'conflito' : 'outro 409',
        default => (string) $response->getStatusCode(),
    };

    $aprovados = DB::table('portal_link_requests')->where('client_id', $this->record->id)->where('status', 'approved')->pluck('id')->all();
    $ficha = User::query()->findOrFail($this->record->id);
    $aprovado = PortalLinkRequest::query()->find($aprovados[0] ?? null);

    expect([$main, $rival])->toEqualCanonicalizing(['aprovou', 'conflito'])
        ->and($aprovados)->toHaveCount(1)
        ->and($ficha->email)->toBe($aprovado?->email)
        ->and(Hash::check($senhas[$aprovado?->id] ?? '', (string) $ficha->password))->toBeTrue();
});
