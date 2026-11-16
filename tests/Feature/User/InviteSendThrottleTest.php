<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\User;
use App\Notifications\InviteUserNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

function inviteSendAdmin(Clinic $clinic): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $admin = User::factory()->create(['clinic_id' => $clinic->id, 'is_active' => true]);
    $admin->assignRole('admin');

    return $admin;
}

function inviteSendUser(User $author, string $email): TestResponse
{
    Passport::actingAs($author);

    return test()->postJson('/api/v1/users', ['name' => 'Carla Souza', 'email' => $email, 'role' => 'receptionist']);
}

function inviteSendProfessional(User $author, string $email): TestResponse
{
    Passport::actingAs($author);

    return test()->postJson('/api/v1/professionals', [
        'name' => 'Ana Lima',
        'email' => $email,
        'job_title' => 'Biomédica esteta',
        'council_registration' => 'CRBM 12345',
        'procedure_ids' => [],
    ]);
}

function assertInviteSendThrottled(TestResponse $response): void
{
    $response->assertStatus(429)->assertJsonPath('code', 'TOO_MANY_REQUESTS');

    expect((int) $response->headers->get('Retry-After'))->toBeGreaterThan(0);
}

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-16 09:00:00');
    Notification::fake();

    $this->clinic = Clinic::factory()->create();
    $this->admin = inviteSendAdmin($this->clinic);
});

it('responde 429 ao 51º convite da clínica no mesmo dia, pela equipe ou por profissionais, sem criar a conta nem enviar o e-mail e sem barrar outra clínica', function (): void {
    foreach (range(1, 25) as $invite) {
        inviteSendUser($this->admin, "equipe{$invite}@luxclin.app.br")->assertCreated();
        inviteSendProfessional($this->admin, "profissional{$invite}@luxclin.app.br")->assertCreated();
    }

    Carbon::setTestNow('2026-11-16 15:00:00');

    assertInviteSendThrottled(inviteSendUser(inviteSendAdmin($this->clinic), 'equipe51@luxclin.app.br'));
    assertInviteSendThrottled(inviteSendProfessional($this->admin, 'profissional51@luxclin.app.br'));

    expect(User::query()->whereIn('email', ['equipe51@luxclin.app.br', 'profissional51@luxclin.app.br'])->exists())->toBeFalse();
    Notification::assertSentTimes(InviteUserNotification::class, 50);

    inviteSendUser(inviteSendAdmin(Clinic::factory()->create()), 'outra-clinica@luxclin.app.br')->assertCreated();
});
