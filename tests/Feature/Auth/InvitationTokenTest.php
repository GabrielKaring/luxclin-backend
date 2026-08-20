<?php

declare(strict_types=1);

use App\Enums\InvitationContext;
use App\Models\Clinic;
use App\Models\User;
use App\Repositories\Contracts\InvitationTokenRepositoryInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Carbon::setTestNow('2026-08-17 10:00:00');

    $this->invitations = app(InvitationTokenRepositoryInterface::class);
    $this->user = User::factory()->create(['clinic_id' => Clinic::factory()->create()->id]);
});

function invitationHash(string $token): string
{
    return hash('sha256', $token);
}

function invitationRows(string $userId): Collection
{
    return DB::table('invitation_tokens')->where('user_id', $userId)->get();
}

function storeInvitation(object $test, string $token, ?Carbon $expiresAt = null): void
{
    $test->invitations->store(
        $test->user->id,
        InvitationContext::CLINIC_ONBOARDING,
        $token,
        $expiresAt ?? now()->addHours(24),
    );
}

it('guarda o convite com o contexto e o prazo informados', function (): void {
    storeInvitation($this, 'token-em-claro');

    $row = invitationRows($this->user->id)->sole();

    expect($row->context)->toBe('clinic_onboarding')
        ->and($row->expires_at)->toBe('2026-08-18 10:00:00')
        ->and($row->used_at)->toBeNull();
});

it('não guarda o token em claro, apenas o hash', function (): void {
    storeInvitation($this, 'token-em-claro');

    $row = invitationRows($this->user->id)->sole();

    expect($row->token_hash)->toBe(invitationHash('token-em-claro'))
        ->and($row->token_hash)->not->toBe('token-em-claro');
});

it('descarta os convites pendentes, deixando espaço para um novo', function (): void {
    storeInvitation($this, 'antigo');

    $this->invitations->discardPending($this->user->id, InvitationContext::CLINIC_ONBOARDING);
    storeInvitation($this, 'novo');

    expect(invitationRows($this->user->id)->pluck('token_hash')->all())
        ->toBe([invitationHash('novo')]);
});

it('preserva o convite já consumido ao descartar os pendentes', function (): void {
    storeInvitation($this, 'usado');
    DB::table('invitation_tokens')->update(['used_at' => now()]);

    $this->invitations->discardPending($this->user->id, InvitationContext::CLINIC_ONBOARDING);

    expect(invitationRows($this->user->id))->toHaveCount(1);
});

it('não descarta convite pendente de outro usuário', function (): void {
    $outro = User::factory()->create(['clinic_id' => Clinic::factory()->create()->id]);
    $this->invitations->store($outro->id, InvitationContext::CLINIC_ONBOARDING, 'do-outro', now()->addHours(24));

    $this->invitations->discardPending($this->user->id, InvitationContext::CLINIC_ONBOARDING);

    expect(invitationRows($outro->id))->toHaveCount(1);
});

it('não alcança convite gravado em outro contexto', function (): void {
    // O contexto é filtrado na consulta, não conferido depois. Como só existe um caso no enum
    // hoje, a linha de outro contexto é gravada direto para que a garantia seja exercitada.
    DB::table('invitation_tokens')->insert([
        'id' => (string) Str::uuid(),
        'user_id' => $this->user->id,
        'context' => 'outro_contexto',
        'token_hash' => invitationHash('token-de-outro-fluxo'),
        'expires_at' => now()->addHours(24),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->invitations->discardPending($this->user->id, InvitationContext::CLINIC_ONBOARDING);

    expect(invitationRows($this->user->id)->pluck('context')->all())->toBe(['outro_contexto']);
});

it('reconhece como pendente o convite ainda não consumido', function (): void {
    storeInvitation($this, 'pendente');

    expect($this->invitations->findPendingUserId('pendente', InvitationContext::CLINIC_ONBOARDING))
        ->toBe($this->user->id);
});

it('deixa de reconhecer como pendente o convite consumido', function (): void {
    storeInvitation($this, 'usado');
    $this->invitations->consume('usado', InvitationContext::CLINIC_ONBOARDING);

    expect($this->invitations->findPendingUserId('usado', InvitationContext::CLINIC_ONBOARDING))->toBeNull();
});

it('não entrega duas vezes o mesmo convite', function (): void {
    storeInvitation($this, 'usado');

    expect($this->invitations->consume('usado', InvitationContext::CLINIC_ONBOARDING))->toBe($this->user->id)
        ->and($this->invitations->consume('usado', InvitationContext::CLINIC_ONBOARDING))->toBeNull();
});

it('não afeta o convite do usuário quando o de outro é consumido', function (): void {
    $outro = User::factory()->create(['clinic_id' => Clinic::factory()->create()->id]);
    $this->invitations->store($outro->id, InvitationContext::CLINIC_ONBOARDING, 'do-outro', now()->addHours(24));
    storeInvitation($this, 'meu');

    $this->invitations->consume('do-outro', InvitationContext::CLINIC_ONBOARDING);

    expect($this->invitations->findPendingUserId('meu', InvitationContext::CLINIC_ONBOARDING))
        ->toBe($this->user->id);
});

it('não aponta emissão nenhuma para o usuário que nunca recebeu convite', function (): void {
    expect($this->invitations->lastIssuedAt($this->user->id, InvitationContext::CLINIC_ONBOARDING))->toBeNull()
        ->and($this->invitations->lastIssuedAt($this->user->id, InvitationContext::PASSWORD_RESET))->toBeNull();
});

it('aponta a emissão mais recente, e não a última linha gravada', function (): void {
    Carbon::setTestNow('2026-08-17 10:07:30');
    storeInvitation($this, 'recente');

    Carbon::setTestNow('2026-08-17 10:00:00');
    storeInvitation($this, 'antigo');

    expect($this->invitations->lastIssuedAt($this->user->id, InvitationContext::CLINIC_ONBOARDING)?->toDateTimeString())
        ->toBe('2026-08-17 10:07:30');
});

it('conta a emissão já consumida, para que usar o token não libere um pedido novo', function (): void {
    storeInvitation($this, 'usado');
    $this->invitations->consume('usado', InvitationContext::CLINIC_ONBOARDING);

    expect($this->invitations->lastIssuedAt($this->user->id, InvitationContext::CLINIC_ONBOARDING)?->toDateTimeString())
        ->toBe('2026-08-17 10:00:00');
});

it('separa por contexto a emissão mais recente do mesmo usuário', function (): void {
    $this->invitations->store($this->user->id, InvitationContext::CLINIC_ONBOARDING, 'convite', now()->addHours(24));

    expect($this->invitations->lastIssuedAt($this->user->id, InvitationContext::PASSWORD_RESET))->toBeNull();

    Carbon::setTestNow('2026-08-17 10:30:00');
    $this->invitations->store($this->user->id, InvitationContext::PASSWORD_RESET, 'redefinicao', now()->addMinutes(15));

    expect($this->invitations->lastIssuedAt($this->user->id, InvitationContext::CLINIC_ONBOARDING)?->toDateTimeString())
        ->toBe('2026-08-17 10:00:00')
        ->and($this->invitations->lastIssuedAt($this->user->id, InvitationContext::PASSWORD_RESET)?->toDateTimeString())
        ->toBe('2026-08-17 10:30:00');
});

it('não deixa a emissão de outro usuário responder pela consulta', function (): void {
    $outro = User::factory()->create(['clinic_id' => Clinic::factory()->create()->id]);
    $this->invitations->store($outro->id, InvitationContext::PASSWORD_RESET, 'do-outro', now()->addMinutes(15));

    expect($this->invitations->lastIssuedAt($this->user->id, InvitationContext::PASSWORD_RESET))->toBeNull()
        ->and($this->invitations->lastIssuedAt($outro->id, InvitationContext::PASSWORD_RESET)?->toDateTimeString())
        ->toBe('2026-08-17 10:00:00');
});
