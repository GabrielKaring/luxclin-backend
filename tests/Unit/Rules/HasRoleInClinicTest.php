<?php

declare(strict_types=1);

use App\Rules\HasRoleInClinic;

it('HasRoleInClinic falha com "Sessão inválida" quando não há usuário autenticado', function (): void {
    $rule = new HasRoleInClinic('professional');

    $message = null;
    $rule->validate('professional_ids.0', fake()->uuid(), function (string $error) use (&$message): void {
        $message = $error;
    });

    expect($message)->toBe('Sessão inválida.');
});
