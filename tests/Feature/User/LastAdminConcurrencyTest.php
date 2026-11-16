<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\ProfessionalProfile;
use App\Models\User;
use App\Repositories\Contracts\UserRepositoryInterface;
use App\Repositories\Eloquent\UserRepository;
use App\Services\Professional\ProfessionalService;
use App\Services\User\UserService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\TruncatesDatabase;

uses(TruncatesDatabase::class);

const LAST_ADMIN_RACE_MESSAGE = 'A clínica deve ter ao menos 1 admin ativo.';

const LAST_ADMIN_RACE_LOCK_NOT_AVAILABLE = '55P03';

function lastAdminRaceMember(Clinic $clinic, string $role): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $user = User::factory()->create(['clinic_id' => $clinic->id, 'is_active' => true]);
    $user->assignRole($role);

    return $user;
}

function lastAdminRaceRivalDeactivates(User $owner, string $adminId): string
{
    $original = config('database.default');

    config(['database.default' => 'concurrent']);

    try {
        DB::connection('concurrent')->statement("set lock_timeout = '200ms'");

        $admin = User::query()->findOrFail($adminId);
        app(UserService::class)->update($owner, $admin, $admin->name, 'admin', false);

        return 'desativou';
    } catch (ValidationException $e) {
        return $e->errors() === ['is_active' => [LAST_ADMIN_RACE_MESSAGE]] ? 'último admin' : 'outra validação';
    } catch (QueryException $e) {
        return (string) ($e->errorInfo[0] ?? $e->getCode());
    } finally {
        config(['database.default' => $original]);
    }
}

function lastAdminRaceRivalBeforeWrite(stdClass $outcome, string $targetId, Closure $rival): void
{
    app()->bind(UserRepositoryInterface::class, fn () => new class($outcome, $targetId, $rival) extends UserRepository
    {
        public function __construct(
            private readonly stdClass $outcome,
            private readonly string $targetId,
            private readonly Closure $rival,
        ) {}

        public function update(User $user, array $data): User
        {
            if (! $this->outcome->acted && $user->id === $this->targetId) {
                $this->outcome->acted = true;
                $this->outcome->rival = ($this->rival)();
            }

            return parent::update($user, $data);
        }
    });
}

function lastAdminRaceWithProfile(User $user): User
{
    ProfessionalProfile::factory()->create(['user_id' => $user->id, 'clinic_id' => $user->clinic_id]);

    return $user;
}

function lastAdminRaceRowLockedElsewhere(string $userId): string
{
    try {
        DB::connection('concurrent')->select('select id from users where id = ? for no key update nowait', [$userId]);

        return 'linha livre';
    } catch (QueryException $e) {
        return ($e->errorInfo[0] ?? null) === LAST_ADMIN_RACE_LOCK_NOT_AVAILABLE ? 'linha travada' : 'outro erro';
    }
}

function lastAdminRaceProbeRowAtClinicLock(stdClass $probe, string $targetId): void
{
    app()->bind(UserRepositoryInterface::class, fn () => new class($probe, $targetId) extends UserRepository
    {
        public function __construct(
            private readonly stdClass $probe,
            private readonly string $targetId,
        ) {}

        public function lockActiveAdminsForTransaction(string $clinicId): void
        {
            $this->probe->targetRow ??= lastAdminRaceRowLockedElsewhere($this->targetId);

            parent::lockActiveAdminsForTransaction($clinicId);
        }
    });
}

function lastAdminRaceActiveAdmins(User ...$users): int
{
    return User::query()
        ->whereKey(array_map(fn (User $user): string => $user->id, $users))
        ->where('is_active', true)
        ->get()
        ->filter(fn (User $user): bool => $user->hasRole('admin'))
        ->count();
}

function lastAdminRaceDeactivationBody(string $route, User $admin): array
{
    return match ($route) {
        'users' => ['name' => $admin->name, 'role' => 'admin', 'is_active' => false],
        'professionals' => ['is_active' => false],
        'professionals corpo completo' => ['name' => $admin->name, 'job_title' => 'Biomédica', 'is_active' => false],
    };
}

beforeEach(function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        $this->markTestSkipped('A corrida depende do isolamento READ COMMITTED e das travas do PostgreSQL.');
    }

    config(['database.connections.concurrent' => config('database.connections.pgsql')]);

    $this->clinic = Clinic::factory()->create();
    $this->owner = lastAdminRaceMember($this->clinic, 'owner');
    $this->firstAdmin = lastAdminRaceMember($this->clinic, 'admin');
    $this->secondAdmin = lastAdminRaceMember($this->clinic, 'admin');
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

it('mantém um admin ativo e recusa uma das duas desativações simultâneas dos dois únicos admins', function (): void {
    $outcome = new stdClass;
    $outcome->acted = false;
    $outcome->rival = null;

    lastAdminRaceRivalBeforeWrite(
        $outcome,
        $this->firstAdmin->id,
        fn (): string => lastAdminRaceRivalDeactivates($this->owner, $this->secondAdmin->id),
    );

    Passport::actingAs($this->owner);

    $response = $this->putJson("/api/v1/users/{$this->firstAdmin->id}", [
        'name' => $this->firstAdmin->name,
        'role' => 'admin',
        'is_active' => false,
    ]);

    expect($outcome->acted)->toBeTrue();

    $rival = $outcome->rival === LAST_ADMIN_RACE_LOCK_NOT_AVAILABLE
        ? lastAdminRaceRivalDeactivates($this->owner, $this->secondAdmin->id)
        : $outcome->rival;

    $main = match ($response->getStatusCode()) {
        200 => 'desativou',
        422 => $response->json('code') === 'VALIDATION_ERROR'
            && $response->json('details.is_active') === [LAST_ADMIN_RACE_MESSAGE] ? 'último admin' : 'outra validação',
        default => (string) $response->getStatusCode(),
    };

    $activeAdmins = DB::table('users')
        ->whereIn('id', [$this->firstAdmin->id, $this->secondAdmin->id])
        ->where('is_active', true)
        ->count();

    expect($activeAdmins)->toBe(1)
        ->and([$main, $rival])->toEqualCanonicalizing(['desativou', 'último admin']);
});

it('trava a linha do admin antes da trava de admins da clínica ao desativá-lo', function (string $route): void {
    lastAdminRaceWithProfile($this->firstAdmin);

    $probe = new stdClass;
    $probe->targetRow = null;

    lastAdminRaceProbeRowAtClinicLock($probe, $this->firstAdmin->id);

    Passport::actingAs($this->owner);

    $path = str_starts_with($route, 'professionals') ? 'professionals' : 'users';

    $this->putJson("/api/v1/{$path}/{$this->firstAdmin->id}", lastAdminRaceDeactivationBody($route, $this->firstAdmin))
        ->assertOk();

    expect($probe->targetRow)->toBe('linha travada')
        ->and($this->firstAdmin->fresh()->is_active)->toBeFalse();
})->with([
    'PUT /users' => ['users'],
    'PUT /professionals só com o status' => ['professionals'],
    'PUT /professionals com o corpo completo' => ['professionals corpo completo'],
]);

it('mantém um admin ativo quando o PUT /professionals desativa um dos dois únicos admins enquanto o outro é desativado', function (string $route): void {
    lastAdminRaceWithProfile($this->firstAdmin);

    $outcome = new stdClass;
    $outcome->acted = false;
    $outcome->rival = null;

    lastAdminRaceRivalBeforeWrite(
        $outcome,
        $this->firstAdmin->id,
        fn (): string => lastAdminRaceRivalDeactivates($this->owner, $this->secondAdmin->id),
    );

    Passport::actingAs($this->owner);

    $response = $this->putJson("/api/v1/professionals/{$this->firstAdmin->id}", lastAdminRaceDeactivationBody($route, $this->firstAdmin));

    expect($outcome->acted)->toBeTrue();

    $rival = $outcome->rival === LAST_ADMIN_RACE_LOCK_NOT_AVAILABLE
        ? lastAdminRaceRivalDeactivates($this->owner, $this->secondAdmin->id)
        : $outcome->rival;

    $main = match ($response->getStatusCode()) {
        200 => 'desativou',
        422 => $response->json('code') === 'VALIDATION_ERROR'
            && $response->json('details.is_active') === [LAST_ADMIN_RACE_MESSAGE] ? 'último admin' : 'outra validação',
        default => (string) $response->getStatusCode(),
    };

    expect(lastAdminRaceActiveAdmins($this->firstAdmin, $this->secondAdmin))->toBe(1)
        ->and([$main, $rival])->toEqualCanonicalizing(['desativou', 'último admin']);
})->with([
    'só com o status' => ['professionals'],
    'com o corpo completo' => ['professionals corpo completo'],
]);

it('recusa com 422 em role o rebaixamento do único admin ativo, mantendo o papel', function (string $role): void {
    $this->secondAdmin->update(['is_active' => false]);

    Passport::actingAs($this->owner);

    $this->putJson("/api/v1/users/{$this->firstAdmin->id}", [
        'name' => $this->firstAdmin->name,
        'role' => $role,
        'is_active' => true,
        'job_title' => 'Biomédica',
    ])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonPath('details.role', [LAST_ADMIN_RACE_MESSAGE]);

    expect($this->firstAdmin->fresh()->hasRole('admin'))->toBeTrue()
        ->and($this->firstAdmin->fresh()->is_active)->toBeTrue();
})->with(['receptionist', 'professional']);

it('promove a owner o único admin ativo, que passa a ter o papel owner e segue ativo', function (): void {
    $this->secondAdmin->update(['is_active' => false]);

    Passport::actingAs($this->owner);

    $this->putJson("/api/v1/users/{$this->firstAdmin->id}", [
        'name' => $this->firstAdmin->name,
        'role' => 'owner',
        'is_active' => true,
        'is_professional' => false,
    ])->assertOk();

    $promoted = $this->firstAdmin->fresh();

    expect($promoted->getRoleNames()->all())->toBe(['owner'])
        ->and($promoted->is_active)->toBeTrue();
});

it('mantém um admin ativo quando um dos dois únicos admins é rebaixado enquanto o outro é desativado', function (): void {
    $outcome = new stdClass;
    $outcome->acted = false;
    $outcome->rival = null;

    lastAdminRaceRivalBeforeWrite(
        $outcome,
        $this->firstAdmin->id,
        fn (): string => lastAdminRaceRivalDeactivates($this->owner, $this->secondAdmin->id),
    );

    Passport::actingAs($this->owner);

    $response = $this->putJson("/api/v1/users/{$this->firstAdmin->id}", [
        'name' => $this->firstAdmin->name,
        'role' => 'receptionist',
        'is_active' => true,
    ]);

    expect($outcome->acted)->toBeTrue();

    $rival = $outcome->rival === LAST_ADMIN_RACE_LOCK_NOT_AVAILABLE
        ? lastAdminRaceRivalDeactivates($this->owner, $this->secondAdmin->id)
        : $outcome->rival;

    $main = match ($response->getStatusCode()) {
        200 => 'rebaixou',
        422 => $response->json('details.role') === [LAST_ADMIN_RACE_MESSAGE] ? 'último admin' : 'outra validação',
        default => (string) $response->getStatusCode(),
    };

    expect(lastAdminRaceActiveAdmins($this->firstAdmin, $this->secondAdmin))->toBe(1)
        ->and([$main, $rival])->toBeIn([['rebaixou', 'último admin'], ['último admin', 'desativou']]);
});

it('trata como sem efeito a desativação de um admin que outra requisição já desativou depois de ele ser lido', function (string $route): void {
    $stale = User::query()->findOrFail($this->firstAdmin->id);

    Passport::actingAs($this->owner);

    $this->putJson("/api/v1/users/{$this->firstAdmin->id}", lastAdminRaceDeactivationBody('users', $this->firstAdmin))
        ->assertOk();

    match ($route) {
        'users' => app(UserService::class)->update($this->owner, $stale, $stale->name, 'admin', false),
        'professionals' => app(ProfessionalService::class)->changeActivation(lastAdminRaceWithProfile($stale), false),
    };

    expect($this->firstAdmin->fresh()->is_active)->toBeFalse()
        ->and($this->secondAdmin->fresh()->is_active)->toBeTrue();
})->with(['users', 'professionals']);
