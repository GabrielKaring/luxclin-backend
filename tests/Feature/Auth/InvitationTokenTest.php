<?php

declare(strict_types=1);

use App\Enums\InvitationContext;
use App\Models\Clinic;
use App\Models\User;
use App\Repositories\Contracts\InvitationTokenRepositoryInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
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

it('encontra o convite pelo hash e descreve a quem pertence', function (): void {
    $this->invitations->store(
        $this->user->id,
        InvitationContext::CLINIC_ONBOARDING,
        invitationHash('token-em-claro'),
        now()->addHours(24),
    );

    $invitation = $this->invitations->findByHash(invitationHash('token-em-claro'), InvitationContext::CLINIC_ONBOARDING);

    expect($invitation->userId)->toBe($this->user->id)
        ->and($invitation->context)->toBe(InvitationContext::CLINIC_ONBOARDING)
        ->and($invitation->expiresAt->toDateTimeString())->toBe('2026-08-18 10:00:00')
        ->and($invitation->usedAt)->toBeNull();
});

it('não guarda o token em claro, apenas o hash', function (): void {
    $this->invitations->store(
        $this->user->id,
        InvitationContext::CLINIC_ONBOARDING,
        invitationHash('token-em-claro'),
        now()->addHours(24),
    );

    expect(DB::table('invitation_tokens')->where('token_hash', 'token-em-claro')->exists())->toBeFalse()
        ->and(DB::table('invitation_tokens')->count())->toBe(1);
});

it('não encontra convite de hash desconhecido', function (): void {
    expect($this->invitations->findByHash(invitationHash('nunca-emitido'), InvitationContext::CLINIC_ONBOARDING))
        ->toBeNull();
});

it('não entrega convite gravado em outro contexto', function (): void {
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

    expect($this->invitations->findByHash(invitationHash('token-de-outro-fluxo'), InvitationContext::CLINIC_ONBOARDING))
        ->toBeNull();
});

it('marca o convite como consumido', function (): void {
    $this->invitations->store($this->user->id, InvitationContext::CLINIC_ONBOARDING, invitationHash('t'), now()->addHours(24));

    $invitation = $this->invitations->findByHash(invitationHash('t'), InvitationContext::CLINIC_ONBOARDING);
    $this->invitations->markUsed($invitation->id, now());

    expect($this->invitations->findByHash(invitationHash('t'), InvitationContext::CLINIC_ONBOARDING)->usedAt)
        ->not->toBeNull();
});

it('descarta os convites pendentes ao reemitir, deixando só o novo válido', function (): void {
    $this->invitations->store($this->user->id, InvitationContext::CLINIC_ONBOARDING, invitationHash('antigo'), now()->addHours(24));

    $this->invitations->discardPending($this->user->id, InvitationContext::CLINIC_ONBOARDING);
    $this->invitations->store($this->user->id, InvitationContext::CLINIC_ONBOARDING, invitationHash('novo'), now()->addHours(24));

    expect($this->invitations->findByHash(invitationHash('antigo'), InvitationContext::CLINIC_ONBOARDING))->toBeNull()
        ->and($this->invitations->findByHash(invitationHash('novo'), InvitationContext::CLINIC_ONBOARDING))->not->toBeNull();
});

it('preserva o convite já consumido ao descartar os pendentes', function (): void {
    $this->invitations->store($this->user->id, InvitationContext::CLINIC_ONBOARDING, invitationHash('usado'), now()->addHours(24));
    $usado = $this->invitations->findByHash(invitationHash('usado'), InvitationContext::CLINIC_ONBOARDING);
    $this->invitations->markUsed($usado->id, now());

    $this->invitations->discardPending($this->user->id, InvitationContext::CLINIC_ONBOARDING);

    expect($this->invitations->findByHash(invitationHash('usado'), InvitationContext::CLINIC_ONBOARDING))->not->toBeNull();
});

it('não descarta convite pendente de outro usuário', function (): void {
    $outro = User::factory()->create(['clinic_id' => Clinic::factory()->create()->id]);
    $this->invitations->store($outro->id, InvitationContext::CLINIC_ONBOARDING, invitationHash('do-outro'), now()->addHours(24));

    $this->invitations->discardPending($this->user->id, InvitationContext::CLINIC_ONBOARDING);

    expect($this->invitations->findByHash(invitationHash('do-outro'), InvitationContext::CLINIC_ONBOARDING))->not->toBeNull();
});

it('reconhece convite pendente dentro da validade', function (): void {
    $this->invitations->store($this->user->id, InvitationContext::CLINIC_ONBOARDING, invitationHash('t'), now()->addHours(24));

    expect($this->invitations->hasPending($this->user->id, InvitationContext::CLINIC_ONBOARDING, now()))->toBeTrue();
});

it('não reconhece como pendente o convite vencido', function (): void {
    $this->invitations->store($this->user->id, InvitationContext::CLINIC_ONBOARDING, invitationHash('t'), now()->addHours(24));

    expect($this->invitations->hasPending($this->user->id, InvitationContext::CLINIC_ONBOARDING, now()->addHours(25)))
        ->toBeFalse();
});

it('não reconhece como pendente o convite já consumido', function (): void {
    $this->invitations->store($this->user->id, InvitationContext::CLINIC_ONBOARDING, invitationHash('t'), now()->addHours(24));
    $invitation = $this->invitations->findByHash(invitationHash('t'), InvitationContext::CLINIC_ONBOARDING);
    $this->invitations->markUsed($invitation->id, now());

    expect($this->invitations->hasPending($this->user->id, InvitationContext::CLINIC_ONBOARDING, now()))->toBeFalse();
});

it('deriva a validade do convite de onboarding da configuração', function (): void {
    config(['auth.onboarding_invite_expire_hours' => 48]);

    expect(InvitationContext::CLINIC_ONBOARDING->expiresInHours())->toBe(48);
});
