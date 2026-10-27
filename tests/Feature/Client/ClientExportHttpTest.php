<?php

declare(strict_types=1);

use App\Enums\ClientExportStatus;
use App\Jobs\GenerateClientExport;
use App\Models\ClientExport;
use App\Models\Clinic;
use App\Models\ClinicSubscription;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

const CLIENT_EXPORT_HTTP_NOW = '2030-01-15 02:30:00';

const CLIENT_EXPORT_HTTP_CSV = "\u{FEFF}Nome completo;CPF\r\nMaria Souza;529.982.247-25\r\n";

const CLIENT_EXPORT_HTTP_RATE_LIMITED = 'Muitas exportações seguidas. Tente de novo em alguns minutos.';

function clientExportHttpMember(Clinic $clinic, string $role): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $user = User::factory()->create(['clinic_id' => $clinic->id, 'is_active' => true]);
    $user->assignRole($role);

    return $user;
}

function clientExportHttpReady(User $requester): ClientExport
{
    $export = ClientExport::factory()->create([
        'clinic_id' => $requester->clinic_id,
        'requested_by' => $requester->id,
        'status' => ClientExportStatus::Ready,
        'row_count' => 1,
        'expires_at' => now()->addDay(),
    ]);

    $path = "clinics/{$export->clinic_id}/exports/clients/{$export->id}.csv";
    Storage::disk(config('clinical.disk'))->put($path, CLIENT_EXPORT_HTTP_CSV);
    $export->update(['path' => $path]);

    return $export;
}

function clientExportHttpRequestedBy(User $requester, array $attributes = []): ClientExport
{
    return ClientExport::factory()->create([
        'clinic_id' => $requester->clinic_id,
        'requested_by' => $requester->id,
        'expires_at' => now()->addDay(),
        ...$attributes,
    ]);
}

function clientExportHttpDownloadUrl(ClientExport $export): string
{
    Passport::actingAs(User::query()->findOrFail($export->requested_by));

    return test()->getJson("/api/v1/clients/exports/{$export->id}")->assertOk()->json('data.download_url');
}

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse(CLIENT_EXPORT_HTTP_NOW, 'UTC'));

    Storage::fake(config('clinical.disk'));
    Queue::fake();

    $this->clinic = Clinic::factory()->create(['timezone' => 'America/Sao_Paulo']);
    $this->otherClinic = Clinic::factory()->create(['timezone' => 'America/Sao_Paulo']);

    $this->owner = clientExportHttpMember($this->clinic, 'owner');
    $this->admin = clientExportHttpMember($this->clinic, 'admin');
    $this->foreignAdmin = clientExportHttpMember($this->otherClinic, 'admin');
});

describe('POST /api/v1/clients/export', function (): void {
    it('aceita o pedido com 202 e devolve o id do pedido pendente de quem chamou', function (): void {
        Passport::actingAs($this->admin);

        $response = $this->postJson('/api/v1/clients/export')->assertStatus(202);

        $export = ClientExport::query()->sole();

        expect($response->json())->toBe(['data' => ['id' => $export->id, 'status' => 'pending']])
            ->and($export->requested_by)->toBe($this->admin->id)
            ->and($export->clinic_id)->toBe($this->clinic->id);

        Queue::assertPushed(GenerateClientExport::class);
    });

    it('recusa o sexto pedido do mesmo usuário no minuto com 429, Retry-After e a mensagem própria da exportação, sem gastar a cota de outro usuário', function (): void {
        Passport::actingAs($this->admin);

        foreach (range(1, 5) as $_) {
            $this->postJson('/api/v1/clients/export')->assertStatus(202);
        }

        $response = $this->postJson('/api/v1/clients/export')->assertStatus(429);

        expect($response->json())->toBe([
            'error' => true,
            'code' => 'TOO_MANY_REQUESTS',
            'message' => CLIENT_EXPORT_HTTP_RATE_LIMITED,
        ])
            ->and((int) $response->headers->get('Retry-After'))->toBeGreaterThan(0)->toBeLessThanOrEqual(60)
            ->and(ClientExport::query()->count())->toBe(5);

        Passport::actingAs($this->owner);

        $this->postJson('/api/v1/clients/export')->assertStatus(202);
    });
});

describe('GET /api/v1/clients/exports/{id}', function (): void {
    it('devolve o pedido pronto de quem chamou com o corpo do contrato e datas em ISO 8601 UTC', function (): void {
        $export = clientExportHttpReady($this->admin);
        Passport::actingAs($this->admin);

        $data = $this->getJson("/api/v1/clients/exports/{$export->id}")->assertOk()->json('data');

        expect(array_keys($data))->toBe(['id', 'status', 'row_count', 'created_at', 'expires_at', 'download_url'])
            ->and($data['id'])->toBe($export->id)
            ->and($data['status'])->toBe('ready')
            ->and($data['row_count'])->toBe(1)
            ->and($data['created_at'])->toBe('2030-01-15T02:30:00.000000Z')
            ->and($data['expires_at'])->toBe('2030-01-16T02:30:00.000000Z')
            ->and($data['download_url'])->toBeString()->not->toBeEmpty();
    });

    it('entrega o status efetivo e só traz o link quando o pedido está pronto e dentro do prazo', function (ClientExportStatus $stored, int $expiresInMinutes, string $status, bool $hasLink): void {
        $export = clientExportHttpRequestedBy($this->admin, [
            'status' => $stored,
            'expires_at' => now()->addMinutes($expiresInMinutes),
        ]);
        Passport::actingAs($this->admin);

        $data = $this->getJson("/api/v1/clients/exports/{$export->id}")->assertOk()->json('data');

        expect($data['status'])->toBe($status)
            ->and($data['download_url'] !== null)->toBe($hasLink);
    })->with([
        'pendente' => [ClientExportStatus::Pending, 60, 'pending', false],
        'processando' => [ClientExportStatus::Processing, 60, 'processing', false],
        'falho' => [ClientExportStatus::Failed, 60, 'failed', false],
        'pronto' => [ClientExportStatus::Ready, 60, 'ready', true],
        'pronto com o prazo vencido antes da rotina' => [ClientExportStatus::Ready, -1, 'expired', false],
        'pendente com o prazo vencido' => [ClientExportStatus::Pending, -1, 'expired', false],
    ]);

    it('responde 404 NOT_FOUND ao pedido de outra pessoa, da mesma clínica ou de outra, e ao id inexistente', function (Closure $scenario): void {
        [$caller, $id] = $scenario->call($this);
        Passport::actingAs($caller);

        $response = $this->getJson("/api/v1/clients/exports/{$id}")->assertNotFound();

        expect($response->json('code'))->toBe('NOT_FOUND')
            ->and($response->json('data'))->toBeNull();
    })->with([
        'colega da mesma clínica' => [fn (): array => [$this->admin, clientExportHttpReady($this->owner)->id]],
        'usuário de outra clínica' => [fn (): array => [$this->foreignAdmin, clientExportHttpReady($this->owner)->id]],
        'id inexistente' => [fn (): array => [$this->owner, (string) Str::uuid()]],
    ]);
});

describe('GET /api/v1/clients/exports/latest', function (): void {
    it('devolve o pedido mais recente de quem chama, ignorando os mais novos de colegas e de outra clínica', function (): void {
        $this->travelTo(CarbonImmutable::parse(CLIENT_EXPORT_HTTP_NOW, 'UTC')->subHours(3));
        clientExportHttpRequestedBy($this->admin);
        $this->travelTo(CarbonImmutable::parse(CLIENT_EXPORT_HTTP_NOW, 'UTC')->subHour());
        $mine = clientExportHttpRequestedBy($this->admin);
        $this->travelTo(CarbonImmutable::parse(CLIENT_EXPORT_HTTP_NOW, 'UTC')->subMinutes(10));
        clientExportHttpRequestedBy($this->owner);
        clientExportHttpRequestedBy($this->foreignAdmin);
        $this->travelTo(CarbonImmutable::parse(CLIENT_EXPORT_HTTP_NOW, 'UTC'));

        Passport::actingAs($this->admin);

        expect($this->getJson('/api/v1/clients/exports/latest')->assertOk()->json('data.id'))->toBe($mine->id);
    });

    it('responde 204 sem corpo quando o único pedido de quem chama tem mais de 24 horas, mesmo havendo pedido recente de colega', function (): void {
        $this->travelTo(CarbonImmutable::parse(CLIENT_EXPORT_HTTP_NOW, 'UTC')->subHours(25));
        clientExportHttpRequestedBy($this->admin);
        $this->travelTo(CarbonImmutable::parse(CLIENT_EXPORT_HTTP_NOW, 'UTC'));
        clientExportHttpRequestedBy($this->owner);

        Passport::actingAs($this->admin);

        $response = $this->getJson('/api/v1/clients/exports/latest')->assertNoContent();

        expect($response->getContent())->toBe('');
    });
});

describe('download pelo link da exportação', function (): void {
    it('baixa o CSV como anexo nomeado pela data do pedido no fuso da clínica, não pela data UTC', function (): void {
        $url = clientExportHttpDownloadUrl(clientExportHttpReady($this->admin));
        $this->app['auth']->forgetGuards();

        $response = $this->get($url)->assertOk();

        expect($response->headers->get('Content-Type'))->toBe('text/csv; charset=utf-8')
            ->and($response->headers->get('Content-Disposition'))->toBe('attachment; filename=pacientes-2030-01-14.csv')
            ->and($response->streamedContent())->toBe(CLIENT_EXPORT_HTTP_CSV);
    });

    it('não abre o arquivo pelo link vencido nem pelo link com a assinatura adulterada', function (Closure $spoil): void {
        $url = clientExportHttpDownloadUrl(clientExportHttpReady($this->admin));
        $this->app['auth']->forgetGuards();

        $response = $this->get($spoil($url));

        expect($response->status())->toBe(403)
            ->and($response->headers->get('Content-Disposition'))->toBeNull();
    })->with([
        'link com mais de 15 minutos' => [function (string $url): string {
            test()->travelTo(CarbonImmutable::parse(CLIENT_EXPORT_HTTP_NOW, 'UTC')->addMinutes(16));

            return $url;
        }],
        'assinatura adulterada' => [fn (string $url): string => preg_replace('/signature=([0-9a-f])/', 'signature=0$1', $url)],
    ]);
});

describe('clínica com o acesso restrito', function (): void {
    it('deixa pedir, consultar e retomar a exportação com a clínica em restrição de escrita ou leitura', function (Closure $makeClinic): void {
        $clinic = $makeClinic();
        $admin = clientExportHttpMember($clinic, 'admin');
        Passport::actingAs($admin);

        $this->postJson('/api/v1/clients', [])->assertForbidden();

        $id = $this->postJson('/api/v1/clients/export')->assertStatus(202)->json('data.id');

        $this->getJson("/api/v1/clients/exports/{$id}")->assertOk()->assertJsonPath('data.status', 'pending');
        $this->getJson('/api/v1/clients/exports/latest')->assertOk()->assertJsonPath('data.id', $id);
    })->with([
        'bloqueada' => [fn (): Clinic => tap(Clinic::factory()->create(), fn (Clinic $clinic) => ClinicSubscription::factory()->until(now()->subDays(60))->create(['clinic_id' => $clinic->id]))],
        'suspensa' => [fn (): Clinic => tap(Clinic::factory()->create(), fn (Clinic $clinic) => ClinicSubscription::factory()->until(now()->subDays(10))->create(['clinic_id' => $clinic->id]))],
        'com o teste vencido' => [fn (): Clinic => Clinic::factory()->trialExpired()->create()],
    ]);
});
