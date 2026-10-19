<?php

declare(strict_types=1);

namespace App\Services\Clinic;

use App\DTOs\Clinic\NoticeRecipients;
use App\Enums\ClinicRole;
use App\Models\User;
use App\Repositories\Contracts\UserRepositoryInterface;
use App\Services\Mail\DeliverabilityGuard;
use Illuminate\Support\Collection;

class ClinicRecipientService
{
    public function __construct(
        private readonly UserRepositoryInterface $users,
        private readonly DeliverabilityGuard $deliverability,
    ) {}

    // Todos os owners ativos que recebem e-mail; nenhum deles, o admin ativo mais antigo que receba.
    // Desativado não entra: não consegue entrar para agir sobre o aviso.
    public function noticeRecipients(string $clinicId): ?NoticeRecipients
    {
        $owners = $this->reachable($clinicId, ClinicRole::Owner)->values()->all();

        if ($owners !== []) {
            return new NoticeRecipients($owners, false);
        }

        $admin = $this->reachable($clinicId, ClinicRole::Admin)->first();

        return $admin === null ? null : new NoticeRecipients([$admin], true);
    }

    private function reachable(string $clinicId, ClinicRole $role): Collection
    {
        return $this->users->allByRoleInClinic($clinicId, $role->value)->filter(
            fn (User $user): bool => $user->is_active && $this->deliverability->blocking($user->email) === null,
        );
    }
}
