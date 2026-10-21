<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\Equipment;
use App\Models\Procedure;
use App\Models\Room;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

function seedNamedListingItem(string $url, string $clinicId, string $name, string $email): void
{
    $attributes = ['clinic_id' => $clinicId, 'name' => $name, 'is_active' => true];

    match ($url) {
        '/api/v1/users' => User::factory()->create([...$attributes, 'email' => $email])->assignRole('receptionist'),
        '/api/v1/clients' => User::factory()->create([...$attributes, 'email' => $email])->assignRole('client'),
        '/api/v1/equipment' => Equipment::factory()->create($attributes),
        '/api/v1/procedures' => Procedure::factory()->create($attributes),
        '/api/v1/rooms' => Room::factory()->create($attributes),
    };
}

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create();

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    $this->admin = User::factory()->create([
        'clinic_id' => $this->clinic->id,
        'name' => 'Gestora',
        'email' => 'gestora@clinica.test',
        'is_active' => true,
    ]);
    $this->admin->assignRole('admin');
});

dataset('listagens com busca por nome', [
    'equipe' => '/api/v1/users',
    'pacientes' => '/api/v1/clients',
    'equipamentos' => '/api/v1/equipment',
    'procedimentos' => '/api/v1/procedures',
    'salas' => '/api/v1/rooms',
]);

dataset('curingas do LIKE', [
    'porcentagem' => ['%', 'Item 100%', 'Item cem'],
    'sublinhado contra qualquer caractere' => ['a_b', 'Item a_b', 'Item aXb'],
    'barra invertida' => ['\\', 'Item C\\D', 'Item CD'],
]);

it('trata o curinga digitado na busca como texto e só devolve o nome que o contém', function (string $url, string $search, string $match, string $decoy): void {
    seedNamedListingItem($url, $this->clinic->id, $match, 'primeiro@clinica.test');
    seedNamedListingItem($url, $this->clinic->id, $decoy, 'segundo@clinica.test');

    Passport::actingAs($this->admin);

    $response = $this->getJson($url.'?'.http_build_query(['search' => $search]))->assertOk();

    $names = collect($response->json('data'))->map(fn (array $item): string => $item['full_name'] ?? $item['name']);

    expect($names->all())->toBe([$match]);
})->with('listagens com busca por nome')->with('curingas do LIKE');
