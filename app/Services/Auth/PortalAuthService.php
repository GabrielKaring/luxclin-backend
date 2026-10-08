<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Enums\PasswordChangeOrigin;
use App\Models\User;
use App\Repositories\Contracts\ClinicRepositoryInterface;
use App\Repositories\Contracts\UserRepositoryInterface;
use App\Services\Clinic\ClinicTrialService;
use App\Support\Cpf;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\PermissionRegistrar;

class PortalAuthService
{
    public function __construct(
        private readonly AuthService $authService,
        private readonly UserRepositoryInterface $users,
        private readonly ClinicRepositoryInterface $clinics,
        private readonly PasswordAuditLog $audit,
        private readonly ClinicTrialService $trial,
    ) {}

    /**
     * @throws ValidationException quando a clínica ainda não concluiu o cadastro ou está com o teste gratuito vencido
     */
    public function register(array $data): array
    {
        $clinic = $this->clinics->find($data['clinic_id']);

        if ($clinic !== null && ! $clinic->onboarding_step->isCompleted()) {
            throw ValidationException::withMessages([
                'clinic_id' => ['Esta clínica ainda não está atendendo pelo portal.'],
            ]);
        }

        if ($clinic !== null && ! $this->trial->allowsWrites($clinic)) {
            throw ValidationException::withMessages([
                'clinic_id' => ['Esta clínica não está aceitando novos cadastros pelo portal.'],
            ]);
        }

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
