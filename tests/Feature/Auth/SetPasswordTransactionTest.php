<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\User;
use App\Repositories\Contracts\UserRepositoryInterface;
use App\Repositories\Eloquent\UserRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Password;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

it('desfaz a troca de senha quando a marcação de e-mail verificado falha na mesma transação', function (): void {
    $clinic = Clinic::factory()->create();
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $user = User::factory()->create([
        'clinic_id' => $clinic->id,
        'email' => 'convidado@luxclin.app.br',
        'email_verified_at' => null,
    ]);

    $senhaAntes = (string) $user->password;
    $token = Password::broker('invites')->createToken($user);

    app()->bind(UserRepositoryInterface::class, fn () => new class extends UserRepository
    {
        public function markEmailVerified(User $user): User
        {
            throw new RuntimeException('falha simulada após atualizar a senha');
        }
    });

    $this->postJson('/api/v1/auth/set-password', [
        'token' => $token,
        'email' => 'convidado@luxclin.app.br',
        'password' => 'novaSenha@2026',
        'password_confirmation' => 'novaSenha@2026',
    ])->assertStatus(500);

    expect((string) $user->fresh()->password)->toBe($senhaAntes)
        ->and($user->fresh()->email_verified_at)->toBeNull();
});
