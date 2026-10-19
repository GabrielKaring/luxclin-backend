<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Enums\AuthActivity;
use App\Enums\PasswordChangeOrigin;
use App\Models\User;
use App\Repositories\Contracts\LoginAuditLogRepositoryInterface;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Trilha das escritas de senha, no mesmo log de atividade que audita a autenticação.
 */
class PasswordAuditLog
{
    public function __construct(
        private readonly LoginAuditLogRepositoryInterface $entries,
    ) {}

    public function changed(User $user, PasswordChangeOrigin $origin): void
    {
        try {
            $this->entries->record(AuthActivity::PasswordChanged, [
                'origin' => $origin->value,
                'first_access' => $origin->isFirstAccess(),
                'ip' => request()->ip(),
            ], $user, $user);
        } catch (Throwable $e) {
            Log::warning('Não foi possível registrar a escrita de senha na trilha de auditoria.', [
                'origin' => $origin->value,
                'exception' => $e,
            ]);
        }
    }
}
