<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

const THROTTLED_CHANGE_PASSWORD = 'SenhaAtual@2026';

function throttledChangeMember(Clinic $clinic): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    return User::factory()->create(['clinic_id' => $clinic->id, 'password' => THROTTLED_CHANGE_PASSWORD, 'is_active' => true]);
}

function throttledChangeAttempt(User $user): TestResponse
{
    Passport::actingAs($user);

    return test()->postJson('/api/v1/auth/change-password', [
        'current_password' => 'SenhaQueNaoE@2026',
        'password' => 'SenhaNova@2026',
        'password_confirmation' => 'SenhaNova@2026',
    ]);
}

function assertChangePasswordThrottled(TestResponse $response): void
{
    $response->assertStatus(429)->assertJsonPath('code', 'TOO_MANY_REQUESTS');

    expect((int) $response->headers->get('Retry-After'))->toBeGreaterThan(0);
}

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-16 10:00:00');

    $this->clinic = Clinic::factory()->create();
    $this->user = throttledChangeMember($this->clinic);
});

it('responde 429 na sexta tentativa de troca de senha do mesmo usuário em um minuto, sem barrar outro usuário', function (): void {
    foreach (range(1, 5) as $attempt) {
        throttledChangeAttempt($this->user)->assertUnprocessable();
    }

    assertChangePasswordThrottled(throttledChangeAttempt($this->user));

    throttledChangeAttempt(throttledChangeMember($this->clinic))->assertUnprocessable();
});

it('responde 429 na décima primeira tentativa de troca de senha do mesmo usuário em uma hora', function (): void {
    foreach (range(1, 10) as $attempt) {
        Carbon::setTestNow(Carbon::parse('2026-11-16 10:00:00')->addMinutes($attempt * 2));

        throttledChangeAttempt($this->user)->assertUnprocessable();
    }

    Carbon::setTestNow(Carbon::parse('2026-11-16 10:30:00'));

    assertChangePasswordThrottled(throttledChangeAttempt($this->user));
});
