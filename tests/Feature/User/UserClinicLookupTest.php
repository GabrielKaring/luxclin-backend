<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\User;
use App\Repositories\Contracts\UserRepositoryInterface;
use App\Services\Appointment\ProfessionalAssignmentRules;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

const USER_LOOKUP_MISSING_ID = '00000000-0000-4000-8000-000000000000';

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create();
    $this->otherClinic = Clinic::factory()->create();
    $this->ownProfessional = User::factory()->professional($this->clinic)->create(['is_active' => true]);
    $this->foreignProfessional = User::factory()->professional($this->otherClinic)->create(['is_active' => true]);
});

it('findForClinic devolve o usuário da clínica pedida e nada para o de outra clínica', function (): void {
    $users = app(UserRepositoryInterface::class);

    expect($users->findForClinic($this->clinic->id, $this->ownProfessional->id)?->id)->toBe($this->ownProfessional->id)
        ->and($users->findForClinic($this->clinic->id, $this->foreignProfessional->id))->toBeNull();
});

it('só considera ativo o profissional ativo da clínica informada', function (string $target, bool $active): void {
    $id = match ($target) {
        'own' => $this->ownProfessional->id,
        'foreign' => $this->foreignProfessional->id,
        'missing' => USER_LOOKUP_MISSING_ID,
    };

    expect(app(ProfessionalAssignmentRules::class)->isActive($this->clinic->id, $id))->toBe($active);
})->with([
    'ativo da própria clínica' => ['own', true],
    'ativo de outra clínica' => ['foreign', false],
    'id inexistente' => ['missing', false],
]);
