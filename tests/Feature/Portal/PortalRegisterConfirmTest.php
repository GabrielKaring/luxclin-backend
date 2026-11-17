<?php

declare(strict_types=1);

use App\Enums\ClinicAccessStatus;
use App\Enums\OnboardingStep;
use App\Enums\PortalLinkRequestStatus;
use App\Models\Clinic;
use App\Models\PortalLinkRequest;
use App\Models\PortalRegistrationIntent;
use App\Models\User;
use App\Repositories\Contracts\UserRepositoryInterface;
use App\Repositories\Eloquent\UserRepository;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\PassportProxyClient;

uses(RefreshDatabase::class);

const PORTAL_CONFIRM_ENDPOINT = '/api/v1/portal/register/confirm';

const PORTAL_CONFIRM_TOKEN = 'Hn3kQ7pXw2Lm9Rt4Vb6Yc8Zd1Fg5Jh0Ks3Np7Qr2Tu6Wx9Ya4Bc8De1Gf5Hj0Lm';

const PORTAL_CONFIRM_PASSWORD = 'SenhaNova@2026';

const PORTAL_CONFIRM_EMAIL = 'maria.paciente@email.com.br';

const PORTAL_CONFIRM_CPF = '52998224725';

const PORTAL_CONFIRM_SECOND_TOKEN = 'Qw8eRt5yUi2oPa7sDf4gHj1kLz9xCv6bNm3QwErTyUiOpAsDfGhJkLzXcVbNm012';

const PORTAL_CONFIRM_PENDING_BODY = [
    'data' => [
        'status' => 'pending_approval',
        'message' => 'Recebemos seu cadastro. A clínica vai conferir seus dados e liberar o acesso ao portal; avisaremos por e-mail.',
    ],
];

const PORTAL_CONFIRM_REFUSAL_BODY = [
    'error' => true,
    'code' => 'VALIDATION_ERROR',
    'message' => 'Os dados fornecidos são inválidos.',
    'details' => [
        'token' => ['Não foi possível concluir o cadastro com este link. Faça o cadastro de novo ou procure a clínica.'],
    ],
];

function portalConfirmIntent(Clinic $clinic, string $token = PORTAL_CONFIRM_TOKEN): PortalRegistrationIntent
{
    return PortalRegistrationIntent::factory()->create([
        'clinic_id' => $clinic->id,
        'name' => 'Maria Paciente',
        'email' => PORTAL_CONFIRM_EMAIL,
        'cpf' => PORTAL_CONFIRM_CPF,
        'phone' => '(48) 99999-0001',
        'token_hash' => hash('sha256', $token),
    ]);
}

function portalConfirm(string $token = PORTAL_CONFIRM_TOKEN, array $overrides = [], string $ip = '198.51.100.10'): TestResponse
{
    app('auth')->forgetGuards();

    return test()
        ->withServerVariables(['REMOTE_ADDR' => $ip])
        ->postJson(PORTAL_CONFIRM_ENDPOINT, array_merge([
            'token' => $token,
            'password' => PORTAL_CONFIRM_PASSWORD,
            'password_confirmation' => PORTAL_CONFIRM_PASSWORD,
        ], $overrides));
}

function portalReceptionRecord(Clinic $clinic, array $attributes = []): User
{
    return User::factory()->unverified()->create(array_merge([
        'name' => 'Maria da Recepção',
        'cpf' => PORTAL_CONFIRM_CPF,
        'clinic_id' => $clinic->id,
        'email' => null,
        'password' => null,
        'phone' => null,
        'is_active' => true,
    ], $attributes));
}

/**
 * @return list<array{0: string, 1: string|null}>
 */
function portalRolesOf(User $user): array
{
    return DB::table('model_has_roles')
        ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
        ->where('model_has_roles.model_uuid', $user->id)
        ->get(['roles.name', 'model_has_roles.clinic_id'])
        ->map(fn (object $row): array => [$row->name, $row->clinic_id])
        ->all();
}

function portalPasswordTrailOf(User $user): Activity
{
    return Activity::query()
        ->where('log_name', 'auth')
        ->where('description', 'password.changed')
        ->where('subject_id', $user->id)
        ->sole();
}

beforeEach(function (): void {
    Carbon::setTestNow('2026-10-09 12:00:00');
    PassportProxyClient::configure();

    $this->clinic = Clinic::factory()->create();
});

describe('confirmação aceita', function (): void {
    it('cria a conta com o papel client na clínica da intenção, e-mail verificado e trilha de primeira senha, apaga a intenção e devolve a sessão no formato do login', function (): void {
        portalConfirmIntent($this->clinic);

        $resposta = portalConfirm()->assertCreated();

        $user = User::query()->where('email', PORTAL_CONFIRM_EMAIL)->sole();
        $trilha = portalPasswordTrailOf($user);

        expect(array_keys($resposta->json('data')))->toEqualCanonicalizing(['user', 'token_type', 'expires_in', 'access_token', 'refresh_token', 'refresh_token_expires_in'])
            ->and($resposta->json('data.user.id'))->toBe($user->id)
            ->and($resposta->json('data.token_type'))->toBe('Bearer')
            ->and($resposta->json('data.access_token'))->toBeString()->not->toBeEmpty()
            ->and($resposta->json('data.refresh_token'))->toBeString()->not->toBeEmpty()
            ->and($user->clinic_id)->toBe($this->clinic->id)
            ->and($user->cpf)->toBe(PORTAL_CONFIRM_CPF)
            ->and($user->email_verified_at)->not->toBeNull()
            ->and(Hash::check(PORTAL_CONFIRM_PASSWORD, (string) $user->password))->toBeTrue()
            ->and(portalRolesOf($user))->toBe([['client', $this->clinic->id]])
            ->and($trilha->properties['origin'])->toBe('portal_register')
            ->and($trilha->properties['first_access'])->toBeTrue()
            ->and(PortalRegistrationIntent::query()->count())->toBe(0);
    });

    it('guarda um pedido de vínculo pendente com o hash da senha e responde 202 sem sessão quando o CPF tem ficha reivindicável na clínica, sem tocar a ficha nem criar usuário', function (): void {
        $ficha = portalReceptionRecord($this->clinic);
        $intencao = portalConfirmIntent($this->clinic);
        $usuariosAntes = User::query()->withTrashed()->count();

        $resposta = portalConfirm()->assertStatus(202);

        $ficha->refresh();
        $pedido = PortalLinkRequest::query()->sole();

        expect($resposta->json())->toBe(PORTAL_CONFIRM_PENDING_BODY)
            ->and(User::query()->withTrashed()->count())->toBe($usuariosAntes)
            ->and($ficha->email)->toBeNull()
            ->and($ficha->password)->toBeNull()
            ->and($ficha->phone)->toBeNull()
            ->and($ficha->email_verified_at)->toBeNull()
            ->and(portalRolesOf($ficha))->toBe([])
            ->and($pedido->clinic_id)->toBe($this->clinic->id)
            ->and($pedido->client_id)->toBe($ficha->id)
            ->and($pedido->status)->toBe(PortalLinkRequestStatus::Pending)
            ->and($pedido->name)->toBe('Maria Paciente')
            ->and($pedido->email)->toBe(PORTAL_CONFIRM_EMAIL)
            ->and($pedido->phone)->toBe($intencao->phone)
            ->and($pedido->password_hash)->not->toBe(PORTAL_CONFIRM_PASSWORD)
            ->and(Hash::check(PORTAL_CONFIRM_PASSWORD, (string) $pedido->password_hash))->toBeTrue()
            ->and(PortalRegistrationIntent::query()->count())->toBe(0);
    });

    it('aceita outro pedido pendente para a mesma ficha, vindo de outro cadastro, sem recusar o primeiro', function (): void {
        $ficha = portalReceptionRecord($this->clinic);
        portalConfirmIntent($this->clinic);
        PortalRegistrationIntent::factory()->create([
            'clinic_id' => $this->clinic->id,
            'name' => 'Outra Pessoa',
            'email' => 'outra.pessoa@email.com.br',
            'cpf' => PORTAL_CONFIRM_CPF,
            'phone' => null,
            'token_hash' => hash('sha256', PORTAL_CONFIRM_SECOND_TOKEN),
        ]);

        portalConfirm()->assertStatus(202);
        portalConfirm(PORTAL_CONFIRM_SECOND_TOKEN)->assertStatus(202);

        $pedidos = PortalLinkRequest::query()->where('client_id', $ficha->id)->get();

        expect($pedidos->pluck('email')->all())->toEqualCanonicalizing([PORTAL_CONFIRM_EMAIL, 'outra.pessoa@email.com.br'])
            ->and($pedidos->every(fn (PortalLinkRequest $pedido): bool => $pedido->status === PortalLinkRequestStatus::Pending))->toBeTrue()
            ->and($ficha->fresh()->email)->toBeNull();
    });

    it('abre o pedido de vínculo para a ficha ativa quando o CPF também tem uma ficha excluída na clínica', function (): void {
        $excluida = portalReceptionRecord($this->clinic, ['name' => 'Maria Excluída']);
        $excluida->delete();
        $ativa = portalReceptionRecord($this->clinic);
        portalConfirmIntent($this->clinic);

        portalConfirm()->assertStatus(202);

        expect(PortalLinkRequest::query()->sole()->client_id)->toBe($ativa->id);
    });

    it('não vincula a ficha com o mesmo CPF de outra clínica e cria a conta na clínica da intenção', function (): void {
        $outraClinica = Clinic::factory()->create();
        $fichaDeFora = portalReceptionRecord($outraClinica);
        portalConfirmIntent($this->clinic);

        $resposta = portalConfirm()->assertCreated();

        $fichaDeFora->refresh();
        $criado = User::query()->where('email', PORTAL_CONFIRM_EMAIL)->sole();

        expect($resposta->json('data.user.id'))->toBe($criado->id)
            ->and($criado->id)->not->toBe($fichaDeFora->id)
            ->and($criado->clinic_id)->toBe($this->clinic->id)
            ->and($fichaDeFora->email)->toBeNull()
            ->and($fichaDeFora->password)->toBeNull()
            ->and(portalRolesOf($fichaDeFora))->toBe([]);
    });
});

describe('recusa genérica', function (): void {
    it('recusa com o mesmo corpo, sem criar usuário nem pedido de vínculo e mantendo a intenção', function (Closure $cenario): void {
        portalConfirmIntent($this->clinic);
        $token = $cenario($this->clinic) ?? PORTAL_CONFIRM_TOKEN;
        $usuariosAntes = User::query()->withTrashed()->count();
        $fichasAntes = User::query()->withTrashed()->orderBy('id')->get()->map->only(['id', 'email', 'password', 'deleted_at', 'updated_at'])->all();

        $resposta = portalConfirm($token)->assertUnprocessable();

        expect($resposta->json())->toBe(PORTAL_CONFIRM_REFUSAL_BODY)
            ->and(User::query()->withTrashed()->count())->toBe($usuariosAntes)
            ->and(User::query()->withTrashed()->orderBy('id')->get()->map->only(['id', 'email', 'password', 'deleted_at', 'updated_at'])->all())->toEqual($fichasAntes)
            ->and(PortalRegistrationIntent::query()->count())->toBe(1)
            ->and(PortalLinkRequest::query()->count())->toBe(0);
    })->with([
        'token inexistente' => [fn (): string => 'TokenQueNuncaFoiEmitido0000000000000000000000000000000000000000'],
        'token vencido' => [function (): null {
            test()->travelTo(Carbon::parse('2026-10-11 12:00:01'));

            return null;
        }],
        'ficha com o CPF já tem acesso' => [function (Clinic $clinic): null {
            portalReceptionRecord($clinic, ['email' => 'dona.da.ficha@email.com.br', 'password' => 'Senha@Antiga1']);

            return null;
        }],
        'ficha com o CPF está inativa' => [function (Clinic $clinic): null {
            portalReceptionRecord($clinic, ['is_active' => false]);

            return null;
        }],
        'ficha com o CPF foi removida' => [function (Clinic $clinic): null {
            portalReceptionRecord($clinic)->delete();

            return null;
        }],
        'e-mail ganhou conta depois do cadastro' => [function (): null {
            User::factory()->create(['email' => PORTAL_CONFIRM_EMAIL]);

            return null;
        }],
        'e-mail ganhou conta depois removida' => [function (): null {
            User::factory()->create(['email' => PORTAL_CONFIRM_EMAIL])->delete();

            return null;
        }],
        'clínica perdeu o onboarding concluído' => [function (Clinic $clinic): null {
            $clinic->forceFill(['onboarding_step' => OnboardingStep::ClinicSetup, 'onboarding_completed_at' => null])->save();

            return null;
        }],
        'clínica com o teste gratuito vencido' => [function (Clinic $clinic): null {
            $clinic->forceFill(['access_status' => ClinicAccessStatus::TrialExpired, 'trial_ends_at' => now()->subDay()])->save();

            return null;
        }],
    ]);

    it('recusa a segunda confirmação do mesmo link com o corpo genérico, sem criar segunda conta', function (): void {
        portalConfirmIntent($this->clinic);

        portalConfirm()->assertCreated();
        $usuariosDepoisDaPrimeira = User::query()->withTrashed()->count();

        $segunda = portalConfirm()->assertUnprocessable();

        expect($segunda->json())->toBe(PORTAL_CONFIRM_REFUSAL_BODY)
            ->and(User::query()->withTrashed()->count())->toBe($usuariosDepoisDaPrimeira)
            ->and(User::query()->where('email', PORTAL_CONFIRM_EMAIL)->count())->toBe(1);
    });

    it('recusa com o corpo genérico, sem criar usuário e mantendo a intenção, quando a gravação da conta esbarra no índice único', function (): void {
        portalConfirmIntent($this->clinic);
        app()->instance(UserRepositoryInterface::class, new class extends UserRepository
        {
            /**
             * Dublê da corrida perdida: o insert real nunca acontece, e a conta
             * rival que teria causado a violação não existe no banco.
             */
            public function create(array $data): User
            {
                throw new UniqueConstraintViolationException('pgsql', 'insert into "users"', [], new PDOException('duplicate key value violates unique constraint "users_email_unique"'));
            }
        });
        $usuariosAntes = User::query()->withTrashed()->count();

        $resposta = portalConfirm()->assertUnprocessable();

        expect($resposta->json())->toBe(PORTAL_CONFIRM_REFUSAL_BODY)
            ->and(User::query()->withTrashed()->count())->toBe($usuariosAntes)
            ->and(PortalRegistrationIntent::query()->count())->toBe(1);
    });
});

describe('validação da entrada', function (): void {
    it('recusa com 422 no campo certo, sem criar usuário nem consumir a intenção', function (array $overrides, string $campo): void {
        portalConfirmIntent($this->clinic);

        portalConfirm(PORTAL_CONFIRM_TOKEN, $overrides)
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_ERROR')
            ->assertJsonValidationErrors($campo, 'details');

        expect(User::query()->where('email', PORTAL_CONFIRM_EMAIL)->exists())->toBeFalse()
            ->and(PortalRegistrationIntent::query()->count())->toBe(1);
    })->with([
        'senha sem maiúscula nem símbolo' => [['password' => 'senhafraca123', 'password_confirmation' => 'senhafraca123'], 'password'],
        'confirmação diferente da senha' => [['password_confirmation' => 'OutraSenha@2026'], 'password'],
        'token ausente' => [['token' => null], 'token'],
    ]);
});

it('barra a confirmação com 429 pelo balde do token, e um token diferente abre outro balde', function (): void {
    config([
        'auth.credential_throttle.exchange_per_token_hour' => 3,
        'auth.credential_throttle.exchange_per_ip_minute' => 100,
        'auth.credential_throttle.exchange_per_ip_hour' => 100,
    ]);

    foreach (range(1, 3) as $_) {
        portalConfirm('TokenRepetido')->assertUnprocessable();
    }

    $barrada = portalConfirm('TokenRepetido')->assertStatus(429);

    expect($barrada->json('code'))->toBe('TOO_MANY_REQUESTS')
        ->and((int) $barrada->headers->get('Retry-After'))->toBeGreaterThan(0);

    portalConfirm('OutroToken')->assertUnprocessable();
});
