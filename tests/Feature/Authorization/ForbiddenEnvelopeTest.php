<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create();

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    $this->receptionist = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $this->receptionist->assignRole('receptionist');
});

it('GET /api/v1/rooms sem resources.manage retorna 403 com envelope FORBIDDEN', function (): void {
    Passport::actingAs($this->receptionist);

    $this->getJson('/api/v1/rooms')
        ->assertForbidden()
        ->assertJsonPath('error', true)
        ->assertJsonPath('code', 'FORBIDDEN')
        ->assertJsonPath('message', 'Acesso negado.');
});
