<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Models\User;
use Spatie\Permission\PermissionRegistrar;

class PortalAuthService
{
    public function __construct(
        private readonly AuthService $authService,
    ) {}

    /**
     * Registra ou atualiza um cliente no portal, vinculando pelo CPF da clínica.
     * Retorna os tokens OAuth2.
     */
    public function register(array $data): array
    {
        /** @var User|null $user */
        $user = User::where('cpf', $data['cpf'])
            ->where('clinic_id', $data['clinic_id'])
            ->first();

        if ($user) {
            $user->update([
                'email' => $data['email'],
                'password' => $data['password'],
                'phone' => $data['phone'] ?? null,
            ]);
        } else {
            $user = User::create([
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

        return $this->authService->login($data['email'], $data['password']);
    }
}
