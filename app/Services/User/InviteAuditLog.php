<?php

declare(strict_types=1);

namespace App\Services\User;

use App\Enums\AuthActivity;
use App\Models\User;
use App\Repositories\Contracts\LoginAuditLogRepositoryInterface;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Trilha dos reenvios de convite, no mesmo log de atividade que audita a autenticação.
 */
class InviteAuditLog
{
    public function __construct(
        private readonly LoginAuditLogRepositoryInterface $entries,
    ) {}

    public function resent(User $invitee, User $author): void
    {
        try {
            $this->entries->record(AuthActivity::InviteResent, [
                'ip' => request()->ip(),
            ], $invitee, $author);
        } catch (Throwable $e) {
            Log::warning('Não foi possível registrar o reenvio de convite na trilha de auditoria.', [
                'invitee_id' => $invitee->id,
                'exception' => $e,
            ]);
        }
    }
}
