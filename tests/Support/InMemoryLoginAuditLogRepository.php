<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Enums\AuthActivity;
use App\Models\User;
use App\Repositories\Contracts\LoginAuditLogRepositoryInterface;

/**
 * Trilha de login que vive só em memória.
 *
 * O teste de unidade da proteção não declara trait de banco — é o que permite rodar a
 * suíte em paralelo. Com a trilha real, cada erro registrado gravaria uma linha que
 * ninguém reverte, no banco base compartilhado.
 */
final class InMemoryLoginAuditLogRepository implements LoginAuditLogRepositoryInterface
{
    /** @var list<array{description: string, properties: array<string, mixed>, subject: ?User, causer: ?User}> */
    public array $entries = [];

    public function record(AuthActivity $activity, array $properties, ?User $subject = null, ?User $causer = null): void
    {
        $this->entries[] = [
            'description' => $activity->value,
            'properties' => $properties,
            'subject' => $subject,
            'causer' => $causer,
        ];
    }
}
