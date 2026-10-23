<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\User;
use App\Notifications\InviteUserNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

function inviterOf(Clinic $clinic, string $role, string $name): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $user = User::factory()->create(['clinic_id' => $clinic->id, 'is_active' => true, 'name' => $name]);
    $user->assignRole($role);

    return $user;
}

function invitationLineSentTo(string $email): string
{
    $invited = User::query()->where('email', $email)->firstOrFail();

    $lines = [];
    Notification::assertSentTo(
        $invited,
        InviteUserNotification::class,
        function (InviteUserNotification $notification) use (&$lines): bool {
            $lines = $notification->toMail()->introLines;

            return true;
        },
    );

    return $lines[0];
}

beforeEach(function (): void {
    Notification::fake();

    $this->clinic = Clinic::factory()->create(['name' => 'Clínica Bela Pele']);
});

describe('convite de equipe', function (): void {
    it('diz no e-mail quem convidou, a clínica de quem convidou e o papel atribuído pelo POST /users', function (string $inviterRole, string $inviterName, array $payload, string $expected): void {
        Passport::actingAs(inviterOf($this->clinic, $inviterRole, $inviterName));

        $this->postJson('/api/v1/users', ['name' => 'Carla Souza', 'email' => 'carla@luxclin.app.br', ...$payload])
            ->assertCreated();

        expect(invitationLineSentTo('carla@luxclin.app.br'))->toBe($expected);
    })->with([
        'administrador' => ['admin', 'Maria Admin', ['role' => 'admin'], 'Maria Admin convidou você para a Clínica Bela Pele no Luxclin, como Administrador.'],
        'profissional' => ['admin', 'Maria Admin', ['role' => 'professional', 'job_title' => 'Biomédica esteta'], 'Maria Admin convidou você para a Clínica Bela Pele no Luxclin, como Profissional.'],
        'recepcionista' => ['admin', 'Maria Admin', ['role' => 'receptionist'], 'Maria Admin convidou você para a Clínica Bela Pele no Luxclin, como Recepcionista.'],
        'proprietário, convidado por owner' => ['owner', 'Júlia Dona', ['role' => 'owner'], 'Júlia Dona convidou você para a Clínica Bela Pele no Luxclin, como Proprietário.'],
    ]);

    it('diz no e-mail do cadastro em Profissionais que o convidado entra como Profissional', function (): void {
        Passport::actingAs(inviterOf($this->clinic, 'admin', 'Maria Admin'));

        $this->postJson('/api/v1/professionals', [
            'name' => 'Ana Lima',
            'email' => 'ana@luxclin.app.br',
            'job_title' => 'Biomédica esteta',
            'council_registration' => 'CRBM 12345',
            'procedure_ids' => [],
        ])->assertCreated();

        expect(invitationLineSentTo('ana@luxclin.app.br'))
            ->toBe('Maria Admin convidou você para a Clínica Bela Pele no Luxclin, como Profissional.');
    });
});
