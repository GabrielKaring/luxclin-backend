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

    $this->admin = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $this->admin->assignRole('admin');

    $elsewhere = Clinic::factory()->create();

    app(PermissionRegistrar::class)->setPermissionsTeamId($elsewhere->id);

    User::factory()->create([
        'clinic_id' => $elsewhere->id,
        'cpf' => '52998224725',
        'birth_date' => '1990-01-01',
        'phone' => '48999990000',
        'gender' => 'female',
        'is_active' => true,
    ])->assignRole('client');

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    Passport::actingAs($this->admin);
});

it('POST /api/v1/clients aceita o CPF de cliente ativo de outra clínica', function (): void {
    $this->postJson('/api/v1/clients', [
        'full_name' => 'Maria Souza',
        'cpf' => '529.982.247-25',
        'birth_date' => '1990-05-20',
        'phone' => '48999990000',
        'gender' => 'female',
    ])->assertCreated();
});
