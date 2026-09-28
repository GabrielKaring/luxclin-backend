<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

function ageBandsMember(string $role): User
{
    $clinic = Clinic::factory()->create();
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $user = User::factory()->create(['clinic_id' => $clinic->id, 'is_active' => true]);
    $user->assignRole($role);

    return $user;
}

describe('GET /api/v1/analytics/age-bands', function (): void {
    it('lista as faixas que recebem recomendação, em ordem crescente e sem 0-17', function (string $role): void {
        Passport::actingAs(ageBandsMember($role));

        $this->getJson('/api/v1/analytics/age-bands')
            ->assertOk()
            ->assertExactJson(['data' => ['18-24', '25-34', '35-44', '45-54', '55-64', '65+']]);
    })->with(['admin', 'owner']);

    it('recusa quem não é admin nem owner', function (string $role): void {
        Passport::actingAs(ageBandsMember($role));

        $this->getJson('/api/v1/analytics/age-bands')->assertForbidden();
    })->with(['professional', 'receptionist', 'client']);

    it('exige autenticação', function (): void {
        $this->getJson('/api/v1/analytics/age-bands')->assertUnauthorized();
    });

    it('responde sem nenhuma chamada HTTP de saída', function (): void {
        Http::fake();
        Passport::actingAs(ageBandsMember('admin'));

        $this->getJson('/api/v1/analytics/age-bands')->assertOk();

        Http::assertNothingSent();
    });
});
