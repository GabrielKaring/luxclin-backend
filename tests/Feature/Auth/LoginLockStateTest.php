<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Spatie\Activitylog\Models\Activity;

uses(RefreshDatabase::class);

function lockableUser(array $attributes = []): User
{
    return User::factory()->create(array_merge([
        'clinic_id' => Clinic::factory()->create()->id,
    ], $attributes));
}

/** Escrita pela via prevista para o campo: fora do mass assignment. */
function lockUser(User $user, ?Carbon $at): User
{
    $user->forceFill(['login_locked_at' => $at])->save();

    return $user->refresh();
}

function latestUpdateActivity(User $user): ?Activity
{
    return Activity::query()
        ->where('subject_type', $user->getMorphClass())
        ->where('subject_id', $user->getKey())
        ->where('description', 'updated')
        ->latest('id')
        ->first();
}

// ─── A coluna e o seu estado inicial ──────────────────────────────────────────

it('mantém a coluna de travamento do login na tabela de usuários', function (): void {
    expect(Schema::hasColumn('users', 'login_locked_at'))->toBeTrue();
});

it('cria usuário sem travamento de login', function (): void {
    expect(lockableUser()->login_locked_at)->toBeNull();
});

it('aceita null na coluna de travamento', function (): void {
    $user = lockUser(lockableUser(), null);

    expect($user->login_locked_at)->toBeNull();
});

// ─── Leitura como data ────────────────────────────────────────────────────────

it('lê o instante do travamento como data, e não como texto', function (): void {
    $frozen = Carbon::parse('2026-03-10 08:30:00');
    Carbon::setTestNow($frozen);

    $user = lockUser(lockableUser(), Carbon::now());

    expect($user->login_locked_at)->toBeInstanceOf(Carbon::class)
        ->and($user->login_locked_at->equalTo($frozen))->toBeTrue();

    Carbon::setTestNow();
});

it('devolve o instante do travamento como data também depois de reler do banco', function (): void {
    $user = lockUser(lockableUser(), Carbon::parse('2026-02-28 23:59:59'));

    expect(User::findOrFail($user->id)->login_locked_at)->toBeInstanceOf(Carbon::class);
});

// ─── Estado independente de is_active ─────────────────────────────────────────

it('não desativa o usuário ao travar o login', function (): void {
    $user = lockUser(lockableUser(['is_active' => true]), Carbon::now());

    expect($user->is_active)->toBeTrue();
});

it('não trava o login ao desativar o usuário', function (): void {
    $user = lockableUser(['is_active' => true]);

    $user->update(['is_active' => false]);

    expect($user->refresh()->is_active)->toBeFalse()
        ->and($user->login_locked_at)->toBeNull();
});

it('mantém o usuário travado ativo depois de destravar', function (): void {
    $user = lockUser(lockableUser(['is_active' => true]), Carbon::now());
    $user = lockUser($user, null);

    expect($user->login_locked_at)->toBeNull()
        ->and($user->is_active)->toBeTrue();
});

// ─── Campo protegido do mass assignment ───────────────────────────────────────

it('ignora o travamento do login vindo num update de massa', function (): void {
    $user = lockableUser();

    $user->update(['name' => 'Nome Novo', 'login_locked_at' => Carbon::now()]);

    expect($user->refresh()->login_locked_at)->toBeNull()
        ->and($user->name)->toBe('Nome Novo');
});

it('ignora o destravamento vindo num update de massa', function (): void {
    $lockedAt = Carbon::parse('2026-03-01 12:00:00');
    $user = lockUser(lockableUser(), $lockedAt);

    $user->update(['login_locked_at' => null]);

    expect($user->refresh()->login_locked_at)->not->toBeNull();
});

it('ignora o travamento do login vindo num fill', function (): void {
    $user = lockableUser();

    $user->fill(['login_locked_at' => Carbon::now()]);

    expect($user->login_locked_at)->toBeNull();
});

// ─── Auditoria do travamento ──────────────────────────────────────────────────

it('registra o travamento do login na auditoria', function (): void {
    $frozen = Carbon::parse('2026-04-05 10:00:00');
    Carbon::setTestNow($frozen);

    $user = lockUser(lockableUser(), Carbon::now());

    $activity = latestUpdateActivity($user);

    expect($activity)->not->toBeNull()
        ->and($activity->properties['attributes'])->toHaveKey('login_locked_at')
        ->and($activity->properties['attributes']['login_locked_at'])->not->toBeNull();

    Carbon::setTestNow();
});

it('registra o destravamento do login na auditoria', function (): void {
    $user = lockUser(lockableUser(), Carbon::parse('2026-04-05 10:00:00'));

    $user = lockUser($user, null);

    $activity = latestUpdateActivity($user);

    expect($activity)->not->toBeNull()
        ->and($activity->properties['attributes'])->toHaveKey('login_locked_at')
        ->and($activity->properties['attributes']['login_locked_at'])->toBeNull()
        ->and($activity->properties['old']['login_locked_at'])->not->toBeNull();
});

it('atribui o travamento ao sistema quando não há usuário autenticado', function (): void {
    $user = lockUser(lockableUser(), Carbon::now());

    expect(latestUpdateActivity($user)->causer_id)->toBeNull();
});

it('não registra auditoria quando o travamento é gravado sem mudança de valor', function (): void {
    $user = User::findOrFail(lockableUser()->id);
    $before = Activity::query()->count();

    lockUser($user, null);

    expect(Activity::query()->count())->toBe($before);
});
