<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\Room;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

function tenantMember(Clinic $clinic, string $role = 'admin'): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $user = User::factory()->create(['clinic_id' => $clinic->id]);
    $user->assignRole($role);

    return $user;
}

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create();
    $this->otherClinic = Clinic::factory()->create();

    Room::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Sala da clínica']);
    Room::factory()->create(['clinic_id' => $this->otherClinic->id, 'name' => 'Sala da outra']);
});

it('não entrega registro algum a usuário autenticado sem clínica', function (): void {
    Passport::actingAs(User::factory()->create(['clinic_id' => null]));

    expect(Room::query()->count())->toBe(0);
});

it('recusa a criação de registro por usuário autenticado sem clínica', function (): void {
    Passport::actingAs(User::factory()->create(['clinic_id' => null]));

    expect(fn () => Room::factory()->create(['clinic_id' => null]))
        ->toThrow(AuthorizationException::class);
});

it('não deixa órfã a linha que o usuário sem clínica tentou criar', function (): void {
    Passport::actingAs(User::factory()->create(['clinic_id' => null]));

    try {
        Room::factory()->create(['clinic_id' => null]);
    } catch (AuthorizationException) {
        // A recusa é o comportamento sob teste; o que importa é o que sobrou no banco.
    }

    expect(Room::withoutGlobalScopes()->whereNull('clinic_id')->count())->toBe(0);
});

it('entrega ao usuário com clínica apenas os registros da própria clínica', function (): void {
    Passport::actingAs(tenantMember($this->clinic));

    expect(Room::query()->pluck('name')->all())->toBe(['Sala da clínica']);
});

it('estampa a clínica do usuário no registro criado sem clínica explícita', function (): void {
    Passport::actingAs(tenantMember($this->clinic));

    $room = Room::factory()->create(['clinic_id' => null]);

    expect($room->clinic_id)->toBe($this->clinic->id);
});

it('não aplica escopo quando não há usuário autenticado', function (): void {
    expect(Room::query()->count())->toBe(2);
});

it('mantém a leitura sem escopo para serviços que dispensam o escopo global', function (): void {
    Passport::actingAs(User::factory()->create(['clinic_id' => null]));

    expect(Room::withoutGlobalScopes()->count())->toBe(2);
});
