<?php

declare(strict_types=1);

use App\Enums\InvitationContext;
use App\Enums\OnboardingStep;
use App\Exceptions\ClinicProvisioningException;
use App\Models\Clinic;
use App\Models\UndeliverableAddress;
use App\Models\User;
use App\Notifications\ClinicOnboardingNotification;
use App\Repositories\Contracts\InvitationTokenRepositoryInterface;
use App\Services\Clinic\ClinicProvisioningService;
use App\Services\Mail\Contracts\MxResolverInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

const VALID_CNPJ = '11222333000181';

beforeEach(function (): void {
    Carbon::setTestNow('2026-08-17 10:00:00');
    Notification::fake();

    $this->provisioning = app(ClinicProvisioningService::class);
    $this->invitations = app(InvitationTokenRepositoryInterface::class);
});

function provisionClinic(object $test, array $overrides = []): object
{
    return $test->provisioning->provision(
        $overrides['name'] ?? 'Clínica Bem Estar',
        $overrides['document'] ?? VALID_CNPJ,
        $overrides['ownerName'] ?? 'Ana Dona',
        $overrides['ownerEmail'] ?? 'ana@clinica.com',
    );
}

function removeCatalogPermission(): void
{
    Permission::query()->where('name', 'settings.manage-team')->delete();
    app(PermissionRegistrar::class)->forgetCachedPermissions();
}

it('cria a clínica e o owner numa única passagem', function (): void {
    $result = provisionClinic($this);

    expect($result->clinic->name)->toBe('Clínica Bem Estar')
        ->and($result->clinic->document)->toBe(VALID_CNPJ)
        ->and($result->owner->email)->toBe('ana@clinica.com')
        ->and($result->owner->clinic_id)->toBe($result->clinic->id);
});

it('vincula o papel owner à clínica recém-criada, e não a team nenhum', function (): void {
    $result = provisionClinic($this);

    $vinculo = DB::table('model_has_roles')
        ->where('model_uuid', $result->owner->id)
        ->first();

    expect($vinculo)->not->toBeNull()
        ->and($vinculo->clinic_id)->toBe($result->clinic->id)
        ->and(Role::query()->findOrFail($vinculo->role_id)->clinic_id)->toBe($result->clinic->id);
});

it('dá ao owner as permissões logo após o provisionamento, mesmo com o cache de permissões repopulado antes do commit', function (): void {
    $registrar = app(PermissionRegistrar::class);
    $registrar->getPermissions();
    $staleCache = $registrar->getCacheRepository()->get($registrar->cacheKey);

    User::created(fn () => $registrar->getCacheRepository()->forever($registrar->cacheKey, $staleCache));

    $result = provisionClinic($this);

    $registrar->setPermissionsTeamId($result->clinic->id);

    expect(User::query()->findOrFail($result->owner->id)->hasPermissionTo('settings.manage-team'))->toBeTrue();
});

it('recusa com mensagem própria quando o catálogo de permissões não foi semeado', function (): void {
    removeCatalogPermission();

    expect(fn () => provisionClinic($this))
        ->toThrow(ClinicProvisioningException::class, 'RolesAndPermissionsSeeder');
});

it('não deixa clínica órfã quando o provisionamento dos papéis falha', function (): void {
    removeCatalogPermission();

    try {
        provisionClinic($this);
    } catch (ClinicProvisioningException) {
        // A recusa é esperada; o que está sob teste é o que sobrou no banco.
    }

    expect(Clinic::query()->where('document', VALID_CNPJ)->exists())->toBeFalse()
        ->and(User::query()->where('email', 'ana@clinica.com')->exists())->toBeFalse();
});

it('recusa CNPJ inválido', function (): void {
    expect(fn () => provisionClinic($this, ['document' => '11222333000180']))
        ->toThrow(ClinicProvisioningException::class, 'não é válido');
});

it('recusa CNPJ já cadastrado e diz de quem ele é', function (): void {
    provisionClinic($this);

    expect(fn () => provisionClinic($this, ['ownerEmail' => 'outra@clinica.com']))
        ->toThrow(ClinicProvisioningException::class, 'Clínica Bem Estar');
});

it('reconhece o CNPJ duplicado mesmo vindo com máscara', function (): void {
    provisionClinic($this);

    expect(fn () => provisionClinic($this, ['document' => '11.222.333/0001-81', 'ownerEmail' => 'outra@clinica.com']))
        ->toThrow(ClinicProvisioningException::class, 'já pertence à clínica');
});

it('recusa e-mail já usado, inclusive por usuário removido', function (): void {
    $removido = User::factory()->create([
        'clinic_id' => Clinic::factory()->create()->id,
        'email' => 'ana@clinica.com',
    ]);
    $removido->delete();

    expect(fn () => provisionClinic($this))
        ->toThrow(ClinicProvisioningException::class, 'já está em uso');
});

it('recusa provisionar owner em domínio reservado por RFC sem consultar o resolvedor de MX, sem criar clínica nem usuário', function (): void {
    app()->instance(MxResolverInterface::class, new class implements MxResolverInterface
    {
        public function hasMailExchanger(string $domain): ?bool
        {
            throw new RuntimeException("MxResolver consultado para {$domain}, mas o domínio é reservado.");
        }
    });

    expect(fn () => provisionClinic($this, ['ownerEmail' => 'ana@clinica.test']))
        ->toThrow(ClinicProvisioningException::class, 'clinica.test');

    expect(Clinic::query()->where('document', VALID_CNPJ)->exists())->toBeFalse()
        ->and(User::query()->where('email', 'ana@clinica.test')->exists())->toBeFalse();

    Notification::assertNothingSent();
});

it('recusa provisionar quando o domínio do e-mail do owner não publica servidor de e-mail, sem criar clínica nem usuário', function (): void {
    app(MxResolverInterface::class)->withoutMx('semmx.app.br');

    expect(fn () => provisionClinic($this, ['ownerEmail' => 'ana@semmx.app.br']))
        ->toThrow(ClinicProvisioningException::class, 'semmx.app.br');

    expect(Clinic::query()->where('document', VALID_CNPJ)->exists())->toBeFalse()
        ->and(User::query()->where('email', 'ana@semmx.app.br')->exists())->toBeFalse();

    Notification::assertNothingSent();
});

it('deixa o owner sem senha utilizável, incapaz de logar antes do cadastro', function (): void {
    $result = provisionClinic($this);

    expect($result->owner->is_active)->toBeTrue()
        ->and($result->owner->email_verified_at)->toBeNull()
        ->and($result->owner->validateForPassportPasswordGrant('Password123'))->toBeFalse()
        ->and($result->owner->validateForPassportPasswordGrant(''))->toBeFalse();
});

it('convida o owner com token de onboarding válido pelo prazo configurado', function (): void {
    $result = provisionClinic($this);

    $convite = DB::table('invitation_tokens')->where('user_id', $result->owner->id)->sole();

    expect($convite->context)->toBe(InvitationContext::CLINIC_ONBOARDING->value)
        ->and($convite->expires_at)->toBe(now()->addHours(24)->toDateTimeString())
        ->and($convite->used_at)->toBeNull();

    Notification::assertSentTo($result->owner, ClinicOnboardingNotification::class);
});

it('grava o prazo do convite nas horas da configuração, nunca encurtado para minutos', function (int $hours): void {
    config(['auth.onboarding_invite_expire_hours' => $hours]);

    $result = provisionClinic($this);

    $convite = DB::table('invitation_tokens')->where('user_id', $result->owner->id)->sole();

    expect($convite->expires_at)->toBe(now()->addHours($hours)->toDateTimeString());
})->with([24, 48, 72]);

it('devolve a URL do convite apontando para o onboarding', function (): void {
    $result = provisionClinic($this);

    expect($result->invitationUrl)->toContain('/onboarding?token=');
});

it('semeia a grade semanal dos sete dias sem chamada extra', function (): void {
    $result = provisionClinic($this);

    expect(DB::table('clinic_business_hours')->where('clinic_id', $result->clinic->id)->count())->toBe(7);
});

it('reemite o convite invalidando o link anterior', function (): void {
    $result = provisionClinic($this);
    $primeiraUrl = $result->invitationUrl;

    $reenvio = $this->provisioning->resendInvitation($result->clinic->document);

    expect($reenvio->invitationUrl)->not->toBe($primeiraUrl)
        ->and(DB::table('invitation_tokens')->where('user_id', $result->owner->id)->count())->toBe(1);
});

it('reemite o convite mesmo com o e-mail do owner bloqueado pelo provedor', function (): void {
    $result = provisionClinic($this);
    $primeiraUrl = $result->invitationUrl;
    UndeliverableAddress::factory()->create(['address' => $result->owner->email]);

    $reenvio = $this->provisioning->resendInvitation($result->clinic->document);

    expect($reenvio->invitationUrl)->not->toBe($primeiraUrl)
        ->and(DB::table('invitation_tokens')->where('user_id', $result->owner->id)->count())->toBe(1);
});

it('reemite para o owner que já usou o convite sem concluir o cadastro', function (): void {
    $result = provisionClinic($this);

    DB::table('invitation_tokens')->where('user_id', $result->owner->id)->update(['used_at' => now()]);

    $reenvio = $this->provisioning->resendInvitation($result->clinic->document);

    expect($reenvio->invitationUrl)->toContain('/onboarding?token=')
        ->and(DB::table('invitation_tokens')->where('user_id', $result->owner->id)->whereNull('used_at')->count())
        ->toBe(1);
});

it('recusa reemitir quando o cadastro da clínica já foi concluído', function (): void {
    $result = provisionClinic($this);

    Clinic::query()->whereKey($result->clinic->id)->update([
        'onboarding_step' => OnboardingStep::Completed->value,
        'onboarding_completed_at' => now(),
    ]);

    expect(fn () => $this->provisioning->resendInvitation($result->clinic->document))
        ->toThrow(ClinicProvisioningException::class, 'já foi concluído');
});

it('não emite convite algum para o cadastro já concluído', function (): void {
    $result = provisionClinic($this);

    DB::table('invitation_tokens')->where('user_id', $result->owner->id)->delete();
    Clinic::query()->whereKey($result->clinic->id)->update([
        'onboarding_step' => OnboardingStep::Completed->value,
        'onboarding_completed_at' => now(),
    ]);

    try {
        $this->provisioning->resendInvitation($result->clinic->document);
    } catch (ClinicProvisioningException) {
        // A recusa é esperada; o que está sob teste é não ter sobrado convite.
    }

    expect(DB::table('invitation_tokens')->where('user_id', $result->owner->id)->count())->toBe(0);
});

it('recusa reemitir para clínica sem owner', function (): void {
    $semOwner = Clinic::factory()->create();

    expect(fn () => $this->provisioning->resendInvitation($semOwner->document))
        ->toThrow(ClinicProvisioningException::class, 'não tem usuário owner');
});
