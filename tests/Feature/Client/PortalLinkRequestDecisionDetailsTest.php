<?php

declare(strict_types=1);

use App\Enums\PortalLinkRequestStatus;
use App\Models\Clinic;
use App\Models\PortalLinkRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Laravel\Passport\Passport;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

const LINK_DETAILS_ENDPOINT = '/api/v1/portal-link-requests';

const LINK_DETAILS_RECORD_PHONE = '11988887777';

function linkDetailsRecord(Clinic $clinic, array $attributes = []): User
{
    return User::factory()->unverified()->create(array_merge([
        'clinic_id' => $clinic->id,
        'cpf' => '52998224725',
        'email' => null,
        'password' => null,
        'phone' => null,
        'is_active' => true,
    ], $attributes));
}

function linkDetailsPending(User $record, array $attributes = []): PortalLinkRequest
{
    return PortalLinkRequest::factory()->create(array_merge([
        'clinic_id' => $record->clinic_id,
        'client_id' => $record->id,
        'email' => 'paciente.portal@email.com.br',
        'phone' => null,
        'password_hash' => Hash::make('SenhaDoPortal@2026'),
        'status' => PortalLinkRequestStatus::Pending,
    ], $attributes));
}

function linkDetailsStoredHash(PortalLinkRequest $request): ?string
{
    return DB::table('portal_link_requests')->where('id', $request->id)->value('password_hash');
}

beforeEach(function (): void {
    Notification::fake();

    $this->clinic = Clinic::factory()->create();
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
    $this->admin = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $this->admin->assignRole('admin');
});

it('registra a escrita de senha da ficha na trilha de autenticação como primeiro acesso pela aprovação do pedido, com quem aprovou como autor', function (): void {
    $record = linkDetailsRecord($this->clinic);
    $pedido = linkDetailsPending($record);

    Passport::actingAs($this->admin);

    $this->postJson(LINK_DETAILS_ENDPOINT."/{$pedido->id}/approve")->assertOk();

    $trilha = Activity::query()
        ->where('log_name', 'auth')
        ->where('description', 'password.changed')
        ->where('subject_id', $record->id)
        ->sole();

    expect($trilha->properties['origin'])->toBe('portal_link_approved')
        ->and($trilha->properties['first_access'])->toBeTrue()
        ->and($trilha->subject_type)->toBe($record->getMorphClass())
        ->and($trilha->causer_type)->toBe($this->admin->getMorphClass())
        ->and($trilha->causer_id)->toBe($this->admin->id);
});

it('descarta o hash da senha do pedido aprovado e dos pendentes da mesma ficha recusados junto, sem tocar o pendente de outra ficha', function (): void {
    $record = linkDetailsRecord($this->clinic);
    $pedido = linkDetailsPending($record);
    $rival = linkDetailsPending($record, ['email' => 'rival@email.com.br']);
    $deOutraFicha = linkDetailsPending(linkDetailsRecord($this->clinic, ['cpf' => '11144477735']), ['email' => 'outra@email.com.br']);

    Passport::actingAs($this->admin);

    $this->postJson(LINK_DETAILS_ENDPOINT."/{$pedido->id}/approve")->assertOk();

    expect(linkDetailsStoredHash($pedido))->toBeNull()
        ->and(linkDetailsStoredHash($rival))->toBeNull()
        ->and(linkDetailsStoredHash($deOutraFicha))->not->toBeNull()
        ->and(Hash::check('SenhaDoPortal@2026', (string) $record->fresh()->password))->toBeTrue();
});

it('descarta o hash da senha do pedido recusado, sem tocar o outro pendente da mesma ficha', function (): void {
    $record = linkDetailsRecord($this->clinic);
    $pedido = linkDetailsPending($record);
    $outro = linkDetailsPending($record, ['email' => 'outro@email.com.br']);

    Passport::actingAs($this->admin);

    $this->postJson(LINK_DETAILS_ENDPOINT."/{$pedido->id}/reject")->assertOk();

    expect(linkDetailsStoredHash($pedido))->toBeNull()
        ->and(linkDetailsStoredHash($outro))->not->toBeNull();
});

it('mantém o telefone que a recepção gravou na ficha quando o pedido aprovado veio sem telefone', function (): void {
    $record = linkDetailsRecord($this->clinic, ['phone' => LINK_DETAILS_RECORD_PHONE]);
    $pedido = linkDetailsPending($record, ['phone' => null]);

    Passport::actingAs($this->admin);

    $this->postJson(LINK_DETAILS_ENDPOINT."/{$pedido->id}/approve")->assertOk();

    expect($record->fresh()->phone)->toBe(LINK_DETAILS_RECORD_PHONE)
        ->and($record->fresh()->email)->toBe('paciente.portal@email.com.br');
});

it('recusa com 422 no campo certo o filtro da fila fora dos valores aceitos', function (string $query, string $campo): void {
    Passport::actingAs($this->admin);

    $this->getJson(LINK_DETAILS_ENDPOINT."?{$query}")
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonValidationErrors([$campo], 'details');
})->with([
    'situação desconhecida' => ['status=expired', 'status'],
    'tamanho de página fora da lista' => ['per_page=5000', 'per_page'],
]);

it('responde 404 com o envelope padrão, sem erro de servidor, quando o id do pedido não é uuid', function (string $acao): void {
    Passport::actingAs($this->admin);

    $this->postJson(LINK_DETAILS_ENDPOINT."/123/{$acao}")
        ->assertNotFound()
        ->assertJsonPath('code', 'NOT_FOUND');
})->with(['approve', 'reject']);
