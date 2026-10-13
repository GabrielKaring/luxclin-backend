<?php

declare(strict_types=1);

use App\Enums\ClinicAccessStatus;
use App\Models\Clinic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

const ACCESS_FROZEN_NOW = '2026-01-20 10:00:00';

beforeEach(function (): void {
    $this->travelTo(Carbon::parse(ACCESS_FROZEN_NOW, 'UTC'));
});

function actingAsOwnerOf(Clinic $clinic): void
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $user = User::factory()->create(['clinic_id' => $clinic->id]);
    $user->assignRole('owner');

    Passport::actingAs($user);
}

function meAccess(): array
{
    return test()->getJson('/api/v1/me')->assertOk()->json('data.clinic.access');
}

function expectSameInstantInUtc(?string $actual, string $expected): void
{
    expect($actual)->toEndWith('Z')
        ->and(Carbon::parse($actual)->equalTo(Carbon::parse($expected, 'UTC')))->toBeTrue();
}

it('mostra a clínica em teste com a data de fim e sem data de eliminação, ignorando o estado de outra clínica', function (): void {
    $clinic = Clinic::factory()->create([
        'access_status' => ClinicAccessStatus::Trial,
        'trial_ends_at' => Carbon::parse('2026-02-03 10:00:00', 'UTC'),
    ]);
    Clinic::factory()->create([
        'access_status' => ClinicAccessStatus::TrialExpired,
        'trial_ends_at' => Carbon::parse('2026-01-01 10:00:00', 'UTC'),
    ]);

    actingAsOwnerOf($clinic);
    $access = meAccess();

    expect($access['status'])->toBe('trial')
        ->and($access['deletion_at'])->toBeNull();
    expectSameInstantInUtc($access['trial_ends_at'], '2026-02-03 10:00:00');
});

it('mostra como vencido o teste cuja data de fim chegou, sem gravar a mudança de estado', function (string $endsAt, string $deletionAt): void {
    $clinic = Clinic::factory()->create([
        'access_status' => ClinicAccessStatus::Trial,
        'trial_ends_at' => Carbon::parse($endsAt, 'UTC'),
    ]);

    actingAsOwnerOf($clinic);
    $access = meAccess();

    expect($access['status'])->toBe('trial_expired');
    expectSameInstantInUtc($access['trial_ends_at'], $endsAt);
    expectSameInstantInUtc($access['deletion_at'], $deletionAt);
    expect($clinic->fresh()->access_status)->toBe(ClinicAccessStatus::Trial);
})->with([
    'no instante exato do fim' => [ACCESS_FROZEN_NOW, '2026-04-20 10:00:00'],
    'dias depois do fim' => ['2026-01-05 08:30:00', '2026-04-05 08:30:00'],
]);

it('mostra o teste já marcado como vencido com a data de fim e a de eliminação 90 dias depois', function (): void {
    $clinic = Clinic::factory()->create([
        'access_status' => ClinicAccessStatus::TrialExpired,
        'trial_ends_at' => Carbon::parse('2025-12-15 12:00:00', 'UTC'),
    ]);

    actingAsOwnerOf($clinic);
    $access = meAccess();

    expect($access['status'])->toBe('trial_expired');
    expectSameInstantInUtc($access['trial_ends_at'], '2025-12-15 12:00:00');
    expectSameInstantInUtc($access['deletion_at'], '2026-03-15 12:00:00');
});

it('mostra a clínica convertida como ativa sem datas, mesmo com a data de fim do teste ainda gravada', function (): void {
    $clinic = Clinic::factory()->create([
        'access_status' => ClinicAccessStatus::Active,
        'trial_ends_at' => Carbon::parse('2026-01-10 10:00:00', 'UTC'),
    ]);

    actingAsOwnerOf($clinic);

    expect(meAccess())->toBe([
        'status' => 'active',
        'trial_ends_at' => null,
        'deletion_at' => null,
        'current_period_end' => null,
        'grace_ends_at' => null,
        'blocked_at' => null,
    ]);
});
