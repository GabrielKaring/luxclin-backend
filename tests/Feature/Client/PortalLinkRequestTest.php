<?php

declare(strict_types=1);

use App\Enums\PlanCode;
use App\Enums\PortalLinkRequestStatus;
use App\Models\Clinic;
use App\Models\ClinicSubscription;
use App\Models\DataSubjectRequest;
use App\Models\PortalLinkRequest;
use App\Models\User;
use App\Notifications\PortalAccessApprovedNotification;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Laravel\Passport\Passport;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\PassportProxyClient;

uses(RefreshDatabase::class);

const PORTAL_LINK_ENDPOINT = '/api/v1/portal-link-requests';

const PORTAL_LINK_CPF = '52998224725';

const PORTAL_LINK_EMAIL = 'maria.portal@email.com.br';

const PORTAL_LINK_PHONE = '11999999999';

const PORTAL_LINK_PASSWORD = 'SenhaEscolhida@2026';

const PORTAL_LINK_ALREADY_DECIDED = 'Este pedido já foi decidido.';

const PORTAL_LINK_RECORD_HAS_ACCESS = 'A ficha já tem acesso ao portal.';

const PORTAL_LINK_EMAIL_TAKEN = 'O e-mail deste pedido já está em uso.';

function portalLinkMember(Clinic $clinic, string $role, string $name = 'Equipe da Clínica'): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $member = User::factory()->create(['clinic_id' => $clinic->id, 'is_active' => true, 'name' => $name]);
    $member->assignRole($role);

    return $member;
}

function portalLinkRecord(Clinic $clinic, array $attributes = []): User
{
    return User::factory()->unverified()->create(array_merge([
        'name' => 'Maria da Ficha',
        'cpf' => PORTAL_LINK_CPF,
        'clinic_id' => $clinic->id,
        'email' => null,
        'password' => null,
        'phone' => null,
        'is_active' => true,
    ], $attributes));
}

function portalLinkRequest(User $record, array $attributes = []): PortalLinkRequest
{
    return PortalLinkRequest::factory()->create(array_merge([
        'clinic_id' => $record->clinic_id,
        'client_id' => $record->id,
        'name' => 'Maria Informada no Portal',
        'email' => PORTAL_LINK_EMAIL,
        'phone' => PORTAL_LINK_PHONE,
        'password_hash' => Hash::make(PORTAL_LINK_PASSWORD),
        'status' => PortalLinkRequestStatus::Pending,
        'decided_by' => null,
        'decided_at' => null,
    ], $attributes));
}

/**
 * @return array<string, mixed>
 */
function portalLinkRecordState(User $record): array
{
    $fresh = User::query()->withTrashed()->findOrFail($record->id);

    return [
        'email' => $fresh->email,
        'password' => $fresh->password,
        'phone' => $fresh->phone,
        'email_verified_at' => $fresh->email_verified_at,
        'roles' => DB::table('model_has_roles')->where('model_uuid', $record->id)->count(),
    ];
}

/**
 * @return list<string>
 */
function portalLinkApprovedMailRecipients(): array
{
    $recipients = [];

    foreach (Notification::sentNotifications() as $byId) {
        foreach ($byId as $byClass) {
            foreach ($byClass[PortalAccessApprovedNotification::class] ?? [] as $sent) {
                $recipients[] = (string) $sent['notifiable']->routeNotificationFor('mail', $sent['notification']);
            }
        }
    }

    return $recipients;
}

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-16 12:00:00');
    Notification::fake();

    $this->clinic = Clinic::factory()->create();
    $this->admin = portalLinkMember($this->clinic, 'admin', 'Ana Administradora');
    $this->record = portalLinkRecord($this->clinic);
});

describe('fila de pedidos', function (): void {
    it('lista por padrão só os pedidos pendentes da própria clínica, paginados, no formato do contrato e com o CPF completo para quem vê a identidade', function (): void {
        $pendente = portalLinkRequest($this->record);
        portalLinkRequest($this->record, ['email' => 'outra@email.com.br', 'status' => PortalLinkRequestStatus::Rejected, 'decided_by' => $this->admin->id, 'decided_at' => now()]);
        $outraClinica = Clinic::factory()->create();
        portalLinkRequest(portalLinkRecord($outraClinica));

        Passport::actingAs($this->admin);

        $resposta = $this->getJson(PORTAL_LINK_ENDPOINT)->assertOk();

        $item = $resposta->json('data.0');

        expect($resposta->json('data'))->toHaveCount(1)
            ->and($resposta->json('meta.total'))->toBe(1)
            ->and($resposta->json('meta.current_page'))->toBe(1)
            ->and(array_keys($item))->toEqualCanonicalizing(['id', 'status', 'name', 'email', 'phone', 'client', 'created_at', 'decided_at', 'decided_by_name'])
            ->and($item['id'])->toBe($pendente->id)
            ->and($item['status'])->toBe('pending')
            ->and($item['name'])->toBe('Maria Informada no Portal')
            ->and($item['email'])->toBe(PORTAL_LINK_EMAIL)
            ->and($item['phone'])->toBe(PORTAL_LINK_PHONE)
            ->and($item['client'])->toBe(['id' => $this->record->id, 'name' => 'Maria da Ficha', 'cpf' => '529.982.247-25'])
            ->and(Carbon::parse($item['created_at'])->equalTo(now()))->toBeTrue()
            ->and($item['decided_at'])->toBeNull()
            ->and($item['decided_by_name'])->toBeNull()
            ->and(json_encode($resposta->json()))->not->toContain('password');
    });

    it('filtra a fila pelo status pedido', function (string $status): void {
        $porStatus = [
            'pending' => portalLinkRequest($this->record),
            'approved' => portalLinkRequest($this->record, ['email' => 'aprovado@email.com.br', 'status' => PortalLinkRequestStatus::Approved, 'decided_by' => $this->admin->id, 'decided_at' => now()]),
            'rejected' => portalLinkRequest($this->record, ['email' => 'recusado@email.com.br', 'status' => PortalLinkRequestStatus::Rejected, 'decided_by' => $this->admin->id, 'decided_at' => now()]),
        ];

        Passport::actingAs($this->admin);

        $resposta = $this->getJson(PORTAL_LINK_ENDPOINT."?status={$status}")->assertOk();

        expect(array_column($resposta->json('data'), 'id'))->toBe([$porStatus[$status]->id])
            ->and($resposta->json('data.0.status'))->toBe($status);
    })->with(['pending', 'approved', 'rejected']);

    it('mascara o CPF da ficha para quem decide pedidos sem ver a identidade do paciente', function (): void {
        portalLinkRequest($this->record);
        $profissional = portalLinkMember($this->clinic, 'professional');
        $profissional->givePermissionTo('patients.edit');

        Passport::actingAs($profissional->fresh());

        $this->getJson(PORTAL_LINK_ENDPOINT)
            ->assertOk()
            ->assertJsonPath('data.0.client.cpf', '***.982.247-**');
    });
});

describe('aprovação', function (): void {
    it('libera a ficha com o e-mail, a senha e o telefone do pedido, dá o papel client, recusa os outros pendentes da ficha e avisa a paciente', function (): void {
        $pedido = portalLinkRequest($this->record);
        $rival = portalLinkRequest($this->record, ['email' => 'quem.tentou@email.com.br', 'password_hash' => Hash::make('OutraSenha@2026')]);
        $outraFicha = portalLinkRecord($this->clinic, ['cpf' => '11144477735', 'name' => 'Outra Paciente']);
        $pedidoDeOutraFicha = portalLinkRequest($outraFicha, ['email' => 'outra.paciente@email.com.br']);

        Passport::actingAs($this->admin);

        $resposta = $this->postJson(PORTAL_LINK_ENDPOINT."/{$pedido->id}/approve")->assertOk();

        $ficha = $this->record->fresh();

        expect($resposta->json('data.id'))->toBe($pedido->id)
            ->and($resposta->json('data.status'))->toBe('approved')
            ->and(Carbon::parse($resposta->json('data.decided_at'))->equalTo(now()))->toBeTrue()
            ->and($resposta->json('data.decided_by_name'))->toBe('Ana Administradora')
            ->and($resposta->json('data.client.id'))->toBe($this->record->id)
            ->and($ficha->email)->toBe(PORTAL_LINK_EMAIL)
            ->and(Hash::check(PORTAL_LINK_PASSWORD, (string) $ficha->password))->toBeTrue()
            ->and($ficha->phone)->toBe(PORTAL_LINK_PHONE)
            ->and($ficha->email_verified_at)->not->toBeNull()
            ->and($ficha->name)->toBe('Maria da Ficha')
            ->and(DB::table('model_has_roles')->join('roles', 'roles.id', '=', 'model_has_roles.role_id')->where('model_uuid', $ficha->id)->pluck('roles.name')->all())->toBe(['client'])
            ->and($pedido->fresh()->status)->toBe(PortalLinkRequestStatus::Approved)
            ->and($pedido->fresh()->decided_by)->toBe($this->admin->id)
            ->and($rival->fresh()->status)->toBe(PortalLinkRequestStatus::Rejected)
            ->and($pedidoDeOutraFicha->fresh()->status)->toBe(PortalLinkRequestStatus::Pending)
            ->and(portalLinkApprovedMailRecipients())->toBe([PORTAL_LINK_EMAIL])
            ->and(is_subclass_of(PortalAccessApprovedNotification::class, ShouldQueue::class))->toBeTrue()
            ->and(is_subclass_of(PortalAccessApprovedNotification::class, ShouldBeEncrypted::class))->toBeTrue();
    });

    it('deixa a paciente entrar com a senha que ela escolheu no cadastro depois da aprovação', function (): void {
        PassportProxyClient::configure();
        $pedido = portalLinkRequest($this->record);

        Passport::actingAs($this->admin);
        $this->postJson(PORTAL_LINK_ENDPOINT."/{$pedido->id}/approve")->assertOk();

        app('auth')->forgetGuards();

        $accessToken = $this->postJson('/api/v1/auth/login', ['email' => PORTAL_LINK_EMAIL, 'password' => PORTAL_LINK_PASSWORD])
            ->assertOk()
            ->json('data.access_token');

        app('auth')->forgetGuards();

        $this->withToken($accessToken)
            ->getJson('/api/v1/me')
            ->assertOk()
            ->assertJsonPath('data.id', $this->record->id);
    });
});

describe('recusa', function (): void {
    it('marca o pedido como recusado sem tocar a ficha nem avisar a paciente', function (): void {
        $pedido = portalLinkRequest($this->record);
        $outroPendente = portalLinkRequest($this->record, ['email' => 'segunda@email.com.br']);
        $fichaAntes = portalLinkRecordState($this->record);

        Passport::actingAs($this->admin);

        $resposta = $this->postJson(PORTAL_LINK_ENDPOINT."/{$pedido->id}/reject")->assertOk();

        expect($resposta->json('data.id'))->toBe($pedido->id)
            ->and($resposta->json('data.status'))->toBe('rejected')
            ->and($resposta->json('data.decided_by_name'))->toBe('Ana Administradora')
            ->and(Carbon::parse($resposta->json('data.decided_at'))->equalTo(now()))->toBeTrue()
            ->and($pedido->fresh()->status)->toBe(PortalLinkRequestStatus::Rejected)
            ->and($outroPendente->fresh()->status)->toBe(PortalLinkRequestStatus::Pending)
            ->and(portalLinkRecordState($this->record))->toEqual($fichaAntes)
            ->and(portalLinkApprovedMailRecipients())->toBe([]);
    });
});

describe('conflitos', function (): void {
    it('recusa com 409 e a mensagem do conflito, sem mudar o pedido nem a ficha e sem avisar ninguém', function (string $acao, Closure $cenario, string $mensagem): void {
        $pedido = $cenario($this);
        $statusAntes = $pedido->fresh()->status;
        $fichaAntes = portalLinkRecordState($this->record);

        Passport::actingAs($this->admin);

        $resposta = $this->postJson(PORTAL_LINK_ENDPOINT."/{$pedido->id}/{$acao}")->assertStatus(409);

        expect($resposta->json('code'))->toBe('RESOURCE_CONFLICT')
            ->and($resposta->json('message'))->toBe($mensagem)
            ->and($pedido->fresh()->status)->toBe($statusAntes)
            ->and(portalLinkRecordState($this->record))->toEqual($fichaAntes)
            ->and(portalLinkApprovedMailRecipients())->toBe([]);
    })->with([
        'aprovar pedido já recusado' => ['approve', fn ($test): PortalLinkRequest => portalLinkRequest($test->record, ['status' => PortalLinkRequestStatus::Rejected, 'decided_by' => $test->admin->id, 'decided_at' => now()]), PORTAL_LINK_ALREADY_DECIDED],
        'recusar pedido já aprovado' => ['reject', fn ($test): PortalLinkRequest => portalLinkRequest($test->record, ['status' => PortalLinkRequestStatus::Approved, 'decided_by' => $test->admin->id, 'decided_at' => now()]), PORTAL_LINK_ALREADY_DECIDED],
        'aprovar quando a ficha ganhou e-mail e senha' => ['approve', function ($test): PortalLinkRequest {
            $test->record->forceFill(['email' => 'dona.da.ficha@email.com.br', 'password' => 'Senha@Antiga1'])->save();

            return portalLinkRequest($test->record);
        }, PORTAL_LINK_RECORD_HAS_ACCESS],
        'aprovar quando a ficha foi desativada' => ['approve', function ($test): PortalLinkRequest {
            $test->record->forceFill(['is_active' => false])->save();

            return portalLinkRequest($test->record);
        }, PORTAL_LINK_RECORD_HAS_ACCESS],
        'aprovar quando a ficha foi removida' => ['approve', function ($test): PortalLinkRequest {
            $pedido = portalLinkRequest($test->record);
            $test->record->delete();

            return $pedido;
        }, PORTAL_LINK_RECORD_HAS_ACCESS],
        'aprovar quando o e-mail do pedido ganhou conta' => ['approve', function ($test): PortalLinkRequest {
            User::factory()->create(['clinic_id' => Clinic::factory()->create()->id, 'email' => PORTAL_LINK_EMAIL]);

            return portalLinkRequest($test->record);
        }, PORTAL_LINK_EMAIL_TAKEN],
    ]);
});

describe('acesso às rotas', function (): void {
    it('barra a decisão sem mudar o pedido', function (Closure $cenario, int $status, string $codigo): void {
        [$ator, $pedido] = $cenario($this);

        Passport::actingAs($ator);

        $this->postJson(PORTAL_LINK_ENDPOINT."/{$pedido->id}/approve")
            ->assertStatus($status)
            ->assertJsonPath('code', $codigo);

        expect($pedido->fresh()->status)->toBe(PortalLinkRequestStatus::Pending)
            ->and(portalLinkApprovedMailRecipients())->toBe([]);
    })->with([
        'pedido de outra clínica' => [fn ($test): array => [$test->admin, portalLinkRequest(portalLinkRecord(Clinic::factory()->create()))], 404, 'NOT_FOUND'],
        'quem não edita pacientes' => [fn ($test): array => [portalLinkMember($test->clinic, 'professional'), portalLinkRequest($test->record)], 403, 'FORBIDDEN'],
        'clínica sem o módulo do portal no plano' => [function ($test): array {
            config(['billing.enforce_modules' => true]);
            ClinicSubscription::factory()->plan(PlanCode::Essencial)->create(['clinic_id' => $test->clinic->id]);

            return [$test->admin, portalLinkRequest($test->record)];
        }, 403, 'PLAN_UPGRADE_REQUIRED'],
    ]);
});

describe('privacidade', function (): void {
    it('apaga os pedidos de vínculo da paciente quando ela é anonimizada, mantendo os de outra ficha', function (): void {
        Storage::fake(config('clinical.disk'));
        app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
        $this->record->assignRole('client');
        portalLinkRequest($this->record);
        portalLinkRequest($this->record, ['email' => 'recusado@email.com.br', 'status' => PortalLinkRequestStatus::Rejected, 'decided_by' => $this->admin->id, 'decided_at' => now()]);
        $deOutraFicha = portalLinkRequest(portalLinkRecord($this->clinic, ['cpf' => '11144477735']), ['email' => 'outra.paciente@email.com.br']);
        $solicitacao = DataSubjectRequest::factory()->deletion()->create(['clinic_id' => $this->clinic->id, 'client_id' => $this->record->id]);

        Passport::actingAs($this->admin);

        $this->postJson("/api/v1/privacy/requests/{$solicitacao->id}/anonymize")->assertOk();

        expect(DB::table('portal_link_requests')->where('client_id', $this->record->id)->count())->toBe(0)
            ->and(DB::table('portal_link_requests')->pluck('id')->all())->toBe([$deOutraFicha->id]);
    });

    it('não grava o hash da senha do pedido no histórico de atividades', function (): void {
        $pedido = portalLinkRequest($this->record);
        $hash = (string) DB::table('portal_link_requests')->where('id', $pedido->id)->value('password_hash');

        Passport::actingAs($this->admin);
        $this->postJson(PORTAL_LINK_ENDPOINT."/{$pedido->id}/approve")->assertOk();

        $historico = Activity::query()
            ->where('subject_type', $pedido->getMorphClass())
            ->where('subject_id', $pedido->id)
            ->get()
            ->map(fn (Activity $log): string => $log->properties->toJson(JSON_UNESCAPED_SLASHES))
            ->implode("\n");

        expect($historico)->not->toBe('')
            ->and($historico)->not->toContain('password_hash')
            ->and($hash)->not->toBe('')
            ->and($historico)->not->toContain($hash);
    });
});
