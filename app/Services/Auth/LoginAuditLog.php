<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Enums\AuthActivity;
use App\Models\User;
use App\Repositories\Contracts\LoginAuditLogRepositoryInterface;
use App\Support\Email;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Trilha das recusas do login, no mesmo log de atividade que audita o resto do sistema.
 *
 * O e-mail entra como resumo, nunca em claro: a tentativa também acontece contra endereço
 * que não é de ninguém, e guardar o endereço tentado criaria um cadastro paralelo que a
 * anonimização do titular não alcançaria. O resumo é o mesmo que chaveia o contador, então
 * dá para correlacionar as três coisas sem identificar quem não é cliente.
 *
 * Registrar é best-effort de propósito: a trilha não pode ser pré-requisito do controle de
 * segurança. Se a escrita falhar, a espera e o travamento seguem valendo, e quem some é a
 * linha do log — não a proteção.
 */
class LoginAuditLog
{
    public function __construct(
        private readonly LoginAuditLogRepositoryInterface $entries,
    ) {}

    public function failedAttempt(string $email): void
    {
        $this->record(AuthActivity::LoginFailed, $email);
    }

    public function waitOpened(string $email, int $backoffSeconds): void
    {
        $this->record(AuthActivity::LoginWaitOpened, $email, properties: ['backoff_seconds' => $backoffSeconds]);
    }

    public function locked(User $user): void
    {
        $this->record(AuthActivity::LoginLocked, $user->email, $user);
    }

    /**
     * @param  array<string, mixed>  $properties
     */
    private function record(AuthActivity $activity, string $email, ?User $user = null, array $properties = []): void
    {
        try {
            $this->entries->record($activity, [
                'email_fingerprint' => Email::fingerprint($email),
                'ip' => request()->ip(),
                ...$properties,
            ], $user);
        } catch (Throwable $e) {
            Log::warning('Não foi possível registrar a recusa de login na trilha de auditoria.', [
                'description' => $activity->value,
                'exception' => $e,
            ]);
        }
    }
}
