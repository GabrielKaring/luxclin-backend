<?php

declare(strict_types=1);

use App\Enums\ClinicRole;

it('rotula cada papel de equipe em pt-BR, como o frontend exibe', function (ClinicRole $role, string $label): void {
    expect($role->label())->toBe($label);
})->with([
    'owner' => [ClinicRole::Owner, 'Proprietário'],
    'admin' => [ClinicRole::Admin, 'Administrador'],
    'professional' => [ClinicRole::Professional, 'Profissional'],
    'receptionist' => [ClinicRole::Receptionist, 'Recepcionista'],
]);
