<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Enums\PasswordChangeOrigin;
use App\Models\User;
use App\Repositories\Contracts\UserRepositoryInterface;
use App\Support\Cpf;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\PermissionRegistrar;

class PortalAuthService
{
    public function __construct(
        private readonly AuthService $authService,
        private readonly UserRepositoryInterface $users,
        private readonly PasswordAuditLog $audit,
    ) {}

    /**
     * Cria a conta do paciente, ou vincula a ficha da recepção com o mesmo CPF,
     * e abre a sessão. A clínica já foi conferida por quem chama.
     *
     * @throws ValidationException quando a ficha encontrada pelo CPF não é reivindicável
     */
    public function register(array $data): array
    {
        $cpf = Cpf::digits($data['cpf']);

        $user = DB::transaction(function () use ($data, $cpf): User {
            $existing = $this->users->findByCpfAndClinic($cpf, $data['clinic_id']);

            $user = $existing === null
                ? $this->users->create([
                    'name' => $data['name'],
                    'email' => $data['email'],
                    'password' => $data['password'],
                    'cpf' => $cpf,
                    'phone' => $data['phone'] ?? null,
                    'clinic_id' => $data['clinic_id'],
                ])
                : $this->claim($existing, $data);

            if (! $user->hasRole('client')) {
                app(PermissionRegistrar::class)->setPermissionsTeamId($data['clinic_id']);
                $user->assignRole('client');
            }

            return $user;
        });

        $this->audit->changed($user, PasswordChangeOrigin::PORTAL_REGISTER);

        $tokens = $this->authService->login($data['email'], $data['password']);

        return ['tokens' => $tokens, 'user' => $user];
    }

    /**
     * @throws ValidationException quando a conta encontrada não é reivindicável
     */
    private function claim(User $user, array $data): User
    {
        if ($user->trashed() || $user->password !== null || $user->email !== null || ! $user->is_active) {
            $this->refuseClaim();
        }

        return $this->users->update($user, [
            'email' => $data['email'],
            'password' => $data['password'],
            'phone' => $data['phone'] ?? $user->phone,
        ]);
    }

    private function refuseClaim(): never
    {
        throw ValidationException::withMessages([
            'cpf' => ['Não foi possível concluir o cadastro com estes dados. Se você já tem acesso ao portal, entre com sua senha ou use a recuperação de senha.'],
        ]);
    }
}
