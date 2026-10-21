<?php

declare(strict_types=1);

use App\Enums\ClinicRole;
use App\Models\Clinic;
use App\Models\User;
use App\Rules\IsClinicProfessional;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;

uses(RefreshDatabase::class);

function isClinicProfessionalFailure(mixed $value): ?string
{
    $message = null;

    (new IsClinicProfessional)->validate('professional_id', $value, function (string $error) use (&$message): void {
        $message = $error;
    });

    return $message;
}

it('IsClinicProfessional falha com "Sessão inválida" quando não há usuário autenticado', function (): void {
    expect(isClinicProfessionalFailure(fake()->uuid()))->toBe('Sessão inválida.');
});

it('IsClinicProfessional aceita quem tem perfil profissional mesmo inativo, porque valida o perfil e não a situação', function (string $role): void {
    $clinic = Clinic::factory()->create();
    $inactive = User::factory()->professional($clinic, ClinicRole::from($role))->create(['is_active' => false]);

    Passport::actingAs(User::factory()->create(['clinic_id' => $clinic->id, 'is_active' => true]));

    expect(isClinicProfessionalFailure($inactive->id))->toBeNull();
})->with(['professional', 'owner', 'receptionist']);
