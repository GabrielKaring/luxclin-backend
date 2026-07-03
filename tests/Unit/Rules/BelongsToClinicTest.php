<?php

declare(strict_types=1);

use App\Rules\BelongsToClinic;

it('BelongsToClinic falha com "Sessão inválida" quando não há usuário autenticado', function (): void {
    $rule = new BelongsToClinic('users');

    $message = null;
    $rule->validate('professional_id', fake()->uuid(), function (string $error) use (&$message): void {
        $message = $error;
    });

    expect($message)->toBe('Sessão inválida.');
});
