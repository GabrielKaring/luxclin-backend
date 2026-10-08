<?php

declare(strict_types=1);

use App\Enums\OnboardingStep;
use App\Models\Clinic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

const SETUP_TOUR_URL = '/api/v1/me/setup-tour/complete';

function setupTourMember(Clinic $clinic, string $role): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $user = User::factory()->create(['clinic_id' => $clinic->id, 'is_active' => true]);
    $user->assignRole($role);

    return $user;
}

beforeEach(function (): void {
    Carbon::setTestNow('2026-10-08 14:05:00');

    $this->clinic = Clinic::factory()->create();
    $this->owner = setupTourMember($this->clinic, 'owner');
});

it('grava o instante atual, devolve-o em ISO 8601 UTC com microssegundos e o /me deixa de trazer null', function (): void {
    Passport::actingAs($this->owner);

    $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.setup_tour_completed_at', null);

    $this->postJson(SETUP_TOUR_URL)
        ->assertOk()
        ->assertExactJson(['data' => ['setup_tour_completed_at' => '2026-10-08T14:05:00.000000Z']]);

    Passport::actingAs($this->owner->fresh());
    $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.setup_tour_completed_at', '2026-10-08T14:05:00.000000Z');
});

it('devolve a primeira data, sem regravá-la, numa conclusão posterior', function (): void {
    Passport::actingAs($this->owner);
    $this->postJson(SETUP_TOUR_URL)->assertOk();

    Carbon::setTestNow('2026-10-08 16:00:00');

    $this->postJson(SETUP_TOUR_URL)
        ->assertOk()
        ->assertExactJson(['data' => ['setup_tour_completed_at' => '2026-10-08T14:05:00.000000Z']]);

    expect($this->owner->fresh()->setup_tour_completed_at?->toDateTimeString())->toBe('2026-10-08 14:05:00');
});

it('marca só o usuário autenticado, deixando pendente o colega da mesma clínica', function (): void {
    $receptionist = setupTourMember($this->clinic, 'receptionist');

    Passport::actingAs($this->owner);
    $this->postJson(SETUP_TOUR_URL)->assertOk();

    Passport::actingAs($receptionist);
    $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.setup_tour_completed_at', null);

    expect($receptionist->fresh()->setup_tour_completed_at)->toBeNull();
});

it('conclui o tour fora dos gates de clínica e de papel', function (Closure $actor): void {
    Passport::actingAs($actor());

    $this->postJson(SETUP_TOUR_URL)
        ->assertOk()
        ->assertJsonPath('data.setup_tour_completed_at', '2026-10-08T14:05:00.000000Z');
})->with([
    'owner com teste gratuito vencido' => [fn () => setupTourMember(Clinic::factory()->trialExpired()->create(), 'owner')],
    'owner com primeiro acesso incompleto' => [fn () => setupTourMember(Clinic::factory()->create(['onboarding_step' => OnboardingStep::Registered]), 'owner')],
    'paciente' => [fn () => setupTourMember(test()->clinic, 'client')],
]);

it('responde 401 UNAUTHENTICATED sem token', function (): void {
    $this->postJson(SETUP_TOUR_URL)
        ->assertUnauthorized()
        ->assertJsonPath('code', 'UNAUTHENTICATED')
        ->assertJsonPath('message', 'Não autenticado.');
});
