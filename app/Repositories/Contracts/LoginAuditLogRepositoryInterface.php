<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Models\User;

interface LoginAuditLogRepositoryInterface
{
    /**
     * Grava uma entrada na trilha de auditoria do login.
     *
     * @param  array<string, mixed>  $properties
     */
    public function record(string $description, array $properties, ?User $subject = null): void;
}
