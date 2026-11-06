<?php

declare(strict_types=1);

use App\Enums\ClinicAccessStatus;
use App\Enums\OnboardingStep;
use App\Enums\TrialFingerprintKind;
use App\Models\Clinic;
use App\Models\ClinicRegistrationIntent;
use App\Models\TrialFingerprint;
use App\Models\User;
use App\Notifications\ClinicRegistrationConfirmationNotification;
use App\Repositories\Contracts\ClinicPurgeRepositoryInterface;
use App\Services\Clinic\TrialFingerprintService;
use App\Support\TrialFingerprintDigest;
use Database\Factories\ClinicFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\PassportProxyClient;
use Tests\Support\WeeklyScheduleFixtures;

uses(RefreshDatabase::class);

const REUSE_CNPJ = '11222333000181';

const REUSE_CNPJ_MASKED = '11.222.333/0001-81';

const REUSE_OTHER_CNPJ = '11444777000161';

const REUSE_LOCK_NOT_AVAILABLE = '55P03';

beforeEach(function (): void {
    Carbon::setTestNow('2026-10-09 12:00:00');
    Notification::fake();
});

function reuseAlreadyTrialedElsewhere(TrialFingerprintKind $kind, string $value): void
{
    app(TrialFingerprintService::class)->remember((string) Str::uuid(), $kind, $value);
}

function reuseConfirmRegistration(string $email, string $clinicName): Clinic
{
    $token = Str::random(64);

    ClinicRegistrationIntent::factory()->create([
        'clinic_name' => $clinicName,
        'email' => $email,
        'token_hash' => hash('sha256', $token),
    ]);

    test()->postJson('/api/v1/onboarding/session', ['token' => $token])->assertOk();

    return Clinic::query()->where('name', $clinicName)->sole();
}

// Faz o papel de outro cadastro simultâneo só até o lock: numa conexão própria, tenta tomar a
// impressão do e-mail e desiste em 200 ms. Não chega a conferir nem a gravar, então prova a espera,
// não o que o cadastro decide depois dela; e, como a transação do teste nunca fecha, também não
// prova que o lock é solto no commit da confirmação.
function reuseConcurrentRegistrationLockError(string $email): ?string
{
    config(['database.connections.concurrent' => config('database.connections.pgsql')]);
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('concurrent');

    try {
        DB::transaction(function () use ($email): void {
            DB::statement("set local lock_timeout = '200ms'");
            app(TrialFingerprintService::class)->lockForTransaction(TrialFingerprintKind::Email, $email);
        });

        return null;
    } catch (QueryException $e) {
        return (string) ($e->errorInfo[0] ?? $e->getCode());
    } finally {
        DB::setDefaultConnection($default);
    }
}

function reuseOwnerOf(Clinic $clinic): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $owner = User::factory()->create(['clinic_id' => $clinic->id, 'is_active' => true]);
    $owner->assignRole('owner');

    return $owner;
}

function reuseClinicAtDataStep(ClinicFactory $factory): Clinic
{
    return $factory->create([
        'document' => null,
        'onboarding_step' => OnboardingStep::ClinicSetup,
        'onboarding_completed_at' => null,
    ]);
}

function reuseClinicDataPayload(): array
{
    return [
        'legal_name' => 'Bem Estar Serviços Médicos LTDA',
        'document' => REUSE_CNPJ_MASKED,
        'phone' => '(11) 3344-5566',
        'zip_code' => '01310-100',
        'street' => 'Avenida Paulista',
        'number' => '1000',
        'district' => 'Bela Vista',
        'city' => 'São Paulo',
        'state' => 'SP',
    ];
}

function reuseSettingsPayload(string $document): array
{
    return ['document' => $document, 'business_hours' => WeeklyScheduleFixtures::grid()];
}

function reuseTrialTrail(Clinic $clinic): Collection
{
    return Activity::query()->where('log_name', 'trial')->where('subject_id', $clinic->id)->orderBy('id')->get();
}

function reuseExpectTrialDenied(Clinic $clinic, TrialFingerprintKind $reused): void
{
    $clinic->refresh();
    $trail = reuseTrialTrail($clinic);

    expect($clinic->access_status)->toBe(ClinicAccessStatus::TrialExpired)
        ->and($clinic->trial_ends_at->equalTo(now()))->toBeTrue()
        ->and($trail->pluck('description')->all())->toBe(['denied'])
        ->and($trail[0]->properties['reused'])->toBe($reused->value);
}

function reuseConfirmationMailSentTo(string $address): string
{
    $html = '';

    Notification::assertSentOnDemand(
        ClinicRegistrationConfirmationNotification::class,
        function (ClinicRegistrationConfirmationNotification $notification, array $channels, AnonymousNotifiable $notifiable) use ($address, &$html): bool {
            if (($notifiable->routes['mail'] ?? null) !== $address) {
                return false;
            }

            $html = (string) $notification->toMail()->render();

            return true;
        },
    );

    return $html;
}

describe('cadastro público', function (): void {
    it('nega o teste à clínica confirmada com variação Gmail do e-mail de um teste anterior, mesmo depois da eliminação da primeira clínica', function (): void {
        PassportProxyClient::configure();

        $primeira = reuseConfirmRegistration('ana.paula@gmail.com', 'Clínica Primeira');
        expect($primeira->access_status)->toBe(ClinicAccessStatus::Trial);

        app(ClinicPurgeRepositoryInterface::class)->purge($primeira->id);
        expect(Clinic::withTrashed()->whereKey($primeira->id)->exists())->toBeFalse()
            ->and(User::withTrashed()->where('email', 'ana.paula@gmail.com')->exists())->toBeFalse();

        reuseExpectTrialDenied(
            reuseConfirmRegistration('anapaula+promo@googlemail.com', 'Clínica Segunda'),
            TrialFingerprintKind::Email,
        );
    });

    it('responde ao cadastro do e-mail que já teve teste igual ao do e-mail inédito, e só o e-mail de confirmação dele avisa que não há novo teste', function (): void {
        reuseAlreadyTrialedElsewhere(TrialFingerprintKind::Email, 'maria.souza@clinicabelapele.app.br');

        $repetido = $this->postJson('/api/v1/auth/register-clinic', [
            'clinic_name' => 'Clínica Bela Pele',
            'owner_name' => 'Maria Souza',
            'email' => 'maria.souza@clinicabelapele.app.br',
            'terms_accepted' => true,
        ]);
        $inedito = $this->postJson('/api/v1/auth/register-clinic', [
            'clinic_name' => 'Clínica Bela Pele',
            'owner_name' => 'Joana Lima',
            'email' => 'joana.lima@clinicabelapele.app.br',
            'terms_accepted' => true,
        ]);

        expect([$repetido->status(), $repetido->json()])->toBe([$inedito->status(), $inedito->json()])
            ->and($repetido->status())->toBe(202)
            ->and(reuseConfirmationMailSentTo('maria.souza@clinicabelapele.app.br'))
            ->toContain('sem o período de teste gratuito')
            ->not->toContain('novo período')
            ->not->toContain('14 dias')
            ->and(reuseConfirmationMailSentTo('joana.lima@clinicabelapele.app.br'))
            ->toContain('teste gratuito de 14 dias')
            ->not->toContain('sem o período de teste gratuito');
    });

    it('faz o cadastro simultâneo de outro alias do mesmo e-mail esperar a confirmação em curso terminar, sem segurar e-mails diferentes', function (): void {
        PassportProxyClient::configure();

        reuseConfirmRegistration('bia.corrida+1@gmail.com', 'Clínica Corrida');

        expect(reuseConcurrentRegistrationLockError('biacorrida+2@googlemail.com'))->toBe(REUSE_LOCK_NOT_AVAILABLE)
            ->and(reuseConcurrentRegistrationLockError('carla.corrida@gmail.com'))->toBeNull();
    });
});

describe('CNPJ informado depois da criação', function (): void {
    it('aceita no passo de dados o CNPJ que já teve teste em outra clínica e encerra na hora o teste em curso', function (): void {
        reuseAlreadyTrialedElsewhere(TrialFingerprintKind::Document, REUSE_CNPJ);
        $clinic = reuseClinicAtDataStep(Clinic::factory()->trial());
        Passport::actingAs(reuseOwnerOf($clinic));

        $this->postJson('/api/v1/onboarding/clinic', reuseClinicDataPayload())
            ->assertOk()
            ->assertJsonPath('data.step', OnboardingStep::Preferences->value);

        expect($clinic->fresh()->document)->toBe(REUSE_CNPJ);
        reuseExpectTrialDenied($clinic, TrialFingerprintKind::Document);
    });

    it('mantém ativa a clínica que informa no passo de dados um CNPJ que já teve teste em outra clínica', function (): void {
        reuseAlreadyTrialedElsewhere(TrialFingerprintKind::Document, REUSE_CNPJ);
        $clinic = reuseClinicAtDataStep(Clinic::factory());
        Passport::actingAs(reuseOwnerOf($clinic));

        $this->postJson('/api/v1/onboarding/clinic', reuseClinicDataPayload())->assertOk();

        expect($clinic->fresh()->access_status)->toBe(ClinicAccessStatus::Active)
            ->and($clinic->fresh()->trial_ends_at)->toBeNull()
            ->and(reuseTrialTrail($clinic))->toBeEmpty();
    });

    it('mantém o teste da clínica que troca o CNPJ em settings e depois volta ao primeiro', function (): void {
        $clinic = Clinic::factory()->trial()->create(['document' => null]);
        $fimDoTeste = $clinic->trial_ends_at;
        Passport::actingAs(reuseOwnerOf($clinic));

        foreach ([REUSE_CNPJ, REUSE_OTHER_CNPJ, REUSE_CNPJ_MASKED] as $document) {
            $this->putJson('/api/v1/clinic/settings', reuseSettingsPayload($document))->assertOk();
        }

        expect($clinic->fresh()->access_status)->toBe(ClinicAccessStatus::Trial)
            ->and($clinic->fresh()->trial_ends_at->equalTo($fimDoTeste))->toBeTrue()
            ->and(reuseTrialTrail($clinic))->toBeEmpty();
    });

    it('encerra o teste da clínica que pega em settings o CNPJ que outra clínica informou e depois trocou', function (): void {
        $primeira = Clinic::factory()->trial()->create(['document' => null]);
        Passport::actingAs(reuseOwnerOf($primeira));
        $this->putJson('/api/v1/clinic/settings', reuseSettingsPayload(REUSE_CNPJ))->assertOk();
        $this->putJson('/api/v1/clinic/settings', reuseSettingsPayload(REUSE_OTHER_CNPJ))->assertOk();

        $segunda = Clinic::factory()->trial()->create();
        Passport::actingAs(reuseOwnerOf($segunda));
        $this->putJson('/api/v1/clinic/settings', reuseSettingsPayload(REUSE_CNPJ_MASKED))->assertOk();

        expect($segunda->fresh()->document)->toBe(REUSE_CNPJ);
        reuseExpectTrialDenied($segunda, TrialFingerprintKind::Document);
    });
});

describe('provisionamento pelo operador', function (): void {
    it('cria pelo clinic:provision --trial a clínica sem teste gratuito quando o CNPJ já teve teste, e avisa na saída', function (): void {
        reuseAlreadyTrialedElsewhere(TrialFingerprintKind::Document, REUSE_CNPJ);

        $this->artisan('clinic:provision', [
            'name' => 'Clínica Retorno',
            'document' => REUSE_CNPJ_MASKED,
            'owner-name' => 'Bia Dona',
            'owner-email' => 'bia@clinicaretorno.com.br',
            '--trial' => true,
        ])->expectsOutputToContain('sem o teste gratuito')->assertSuccessful();

        reuseExpectTrialDenied(Clinic::query()->where('document', REUSE_CNPJ)->sole(), TrialFingerprintKind::Document);
    });

    it('guarda do e-mail e do CNPJ da clínica criada só a impressão com chave, nunca o dado em claro', function (): void {
        $this->artisan('clinic:provision', [
            'name' => 'Clínica Nova',
            'document' => REUSE_CNPJ_MASKED,
            'owner-name' => 'Ana Dona',
            'owner-email' => 'ana.dona@clinicanova.com.br',
            '--trial' => true,
        ])->assertSuccessful();

        $impressoes = TrialFingerprint::query()->get();
        $digests = $impressoes->pluck('digest')->all();
        $esperadas = fn (): array => [
            TrialFingerprintDigest::of(TrialFingerprintKind::Email, 'ana.dona@clinicanova.com.br'),
            TrialFingerprintDigest::of(TrialFingerprintKind::Document, REUSE_CNPJ),
        ];

        expect($impressoes->toJson())
            ->not->toContain('ana.dona')
            ->not->toContain('clinicanova')
            ->not->toContain(REUSE_CNPJ)
            ->not->toContain('11.222.333')
            ->and($digests)->toEqualCanonicalizing($esperadas());

        config(['trial.fingerprint_key' => 'outra-chave-de-impressao']);

        expect(array_intersect($digests, $esperadas()))->toBe([]);
    });
});
