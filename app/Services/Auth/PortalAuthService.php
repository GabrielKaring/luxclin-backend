<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Models\User;
use App\Repositories\Contracts\UserRepositoryInterface;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

class PortalAuthService
{
    public function __construct(
        private readonly AuthService $authService,
        private readonly UserRepositoryInterface $users,
    ) {}

    public function register(array $data): array
    {
        $user = DB::transaction(function () use ($data): User {
            $user = $this->users->findByCpfAndClinic($data['cpf'], $data['clinic_id']);

            if ($user) {
                $this->users->update($user, [
                    'email' => $data['email'],
                    'password' => $data['password'],
                    'phone' => $data['phone'] ?? null,
                ]);
            } else {
                $user = $this->users->create([
                    'name' => $data['name'],
                    'email' => $data['email'],
                    'password' => $data['password'],
                    'cpf' => $data['cpf'],
                    'phone' => $data['phone'] ?? null,
                    'clinic_id' => $data['clinic_id'],
                ]);
            }

            if (! $user->hasRole('client')) {
                app(PermissionRegistrar::class)->setPermissionsTeamId($data['clinic_id']);
                $user->assignRole('client');
            }

            return $user;
        });

        $tokens = $this->authService->login($data['email'], $data['password']);

        return ['tokens' => $tokens, 'user' => $user];
    }
}
