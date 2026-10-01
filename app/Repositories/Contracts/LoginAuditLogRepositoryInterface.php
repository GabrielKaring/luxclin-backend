<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Enums\AuthActivity;
use App\Models\User;

interface LoginAuditLogRepositoryInterface
{
    /**
     * Grava uma entrada na trilha de auditoria da autenticação.
     *
     * O autor é explícito porque os fluxos sem sessão também têm um: quem apresenta o
     * token prova ser o dono, e causer nulo faria a linha parecer ação do sistema.
     *
     * @param  array<string, mixed>  $properties
     */
    public function record(AuthActivity $activity, array $properties, ?User $subject = null, ?User $causer = null): void;
}
