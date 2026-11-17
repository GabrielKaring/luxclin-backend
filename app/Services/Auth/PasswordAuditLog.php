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

    /**
     * Sem autor, a escrita é do próprio titular.
     */
    public function changed(User $user, PasswordChangeOrigin $origin, ?User $causer = null): void
    {
        try {
            $this->entries->record(AuthActivity::PasswordChanged, [
                'origin' => $origin->value,
                'first_access' => $origin->isFirstAccess(),
                'ip' => request()->ip(),
            ], $user, $causer ?? $user);
        } catch (Throwable $e) {
            Log::warning('Não foi possível registrar a escrita de senha na trilha de auditoria.', [
                'origin' => $origin->value,
                'exception' => $e,
            ]);
        }
    }
}
