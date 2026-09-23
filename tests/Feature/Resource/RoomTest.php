<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\Room;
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

    $this->professional = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $this->professional->assignRole('professional');
});

// ─── GET /api/v1/rooms ───────────────────────────────────────────────────────

it('GET /api/v1/rooms retorna lista paginada para admin', function (): void {
    Room::factory()->count(3)->create(['clinic_id' => $this->clinic->id]);

    Passport::actingAs($this->admin);

    $this->getJson('/api/v1/rooms')
        ->assertOk()
        ->assertJsonStructure(['data', 'meta']);
});

it('GET /api/v1/rooms retorna 403 para não-admin', function (): void {
    Passport::actingAs($this->professional);

    $this->getJson('/api/v1/rooms')->assertForbidden();
});

it('GET /api/v1/rooms não retorna salas de outra clínica', function (): void {
    $otherClinic = Clinic::factory()->create();
    Room::factory()->create(['clinic_id' => $otherClinic->id, 'name' => 'Sala Outra Clínica']);

    Passport::actingAs($this->admin);

    $response = $this->getJson('/api/v1/rooms')->assertOk();
    $names = collect($response->json('data'))->pluck('name');

    expect($names)->not->toContain('Sala Outra Clínica');
});

it('GET /api/v1/rooms filtra por nome', function (): void {
    Room::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Sala Especial']);
    Room::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Consultório Geral']);

    Passport::actingAs($this->admin);

    $response = $this->getJson('/api/v1/rooms?search=Especial')->assertOk();

    expect($response->json('data'))->toHaveCount(1)
        ->and($response->json('data.0.name'))->toBe('Sala Especial');
});

// ─── POST /api/v1/rooms ──────────────────────────────────────────────────────

it('POST /api/v1/rooms cria sala e retorna 201', function (): void {
    Passport::actingAs($this->admin);

    $this->postJson('/api/v1/rooms', ['name' => 'Sala A', 'capacity' => 3])
        ->assertCreated()
        ->assertJsonPath('data.name', 'Sala A')
        ->assertJsonPath('data.capacity', 3)
        ->assertJsonPath('data.is_active', true);
});

it('POST /api/v1/rooms retorna 422 para nome duplicado na mesma clínica', function (): void {
    Room::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Sala Duplicada']);

    Passport::actingAs($this->admin);

    $this->postJson('/api/v1/rooms', ['name' => 'Sala Duplicada', 'capacity' => 1])
        ->assertUnprocessable();
});

it('POST /api/v1/rooms permite mesmo nome em clínica diferente', function (): void {
    $otherClinic = Clinic::factory()->create();
    Room::factory()->create(['clinic_id' => $otherClinic->id, 'name' => 'Sala Compartilhada']);

    Passport::actingAs($this->admin);

    $this->postJson('/api/v1/rooms', ['name' => 'Sala Compartilhada', 'capacity' => 1])
        ->assertCreated();
});

it('POST /api/v1/rooms retorna 403 para não-admin', function (): void {
    Passport::actingAs($this->professional);

    $this->postJson('/api/v1/rooms', ['name' => 'Sala Bloqueada', 'capacity' => 1])
        ->assertForbidden();
});

// ─── PUT /api/v1/rooms/{room} ────────────────────────────────────────────────

it('PUT /api/v1/rooms/{id} atualiza sala', function (): void {
    $room = Room::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Sala Antiga']);

    Passport::actingAs($this->admin);

    $this->putJson("/api/v1/rooms/{$room->id}", ['name' => 'Sala Nova', 'capacity' => 5])
        ->assertOk()
        ->assertJsonPath('data.name', 'Sala Nova')
        ->assertJsonPath('data.capacity', 5);
});

it('PUT /api/v1/rooms/{id} retorna 404 para sala de outra clínica', function (): void {
    $otherClinic = Clinic::factory()->create();
    $otherRoom = Room::factory()->create(['clinic_id' => $otherClinic->id]);

    Passport::actingAs($this->admin);

    $this->putJson("/api/v1/rooms/{$otherRoom->id}", ['name' => 'Hack', 'capacity' => 1])
        ->assertNotFound();
});

// ─── DELETE /api/v1/rooms/{room} ─────────────────────────────────────────────

it('DELETE /api/v1/rooms/{id} exclui sala e a tira das listagens', function (): void {
    $room = Room::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Sala Removida']);

    Passport::actingAs($this->admin);

    $this->deleteJson("/api/v1/rooms/{$room->id}")->assertNoContent();

    $this->assertSoftDeleted('rooms', ['id' => $room->id]);

    $names = collect($this->getJson('/api/v1/rooms')->assertOk()->json('data'))->pluck('name');
    expect($names)->not->toContain('Sala Removida');
});

it('DELETE /api/v1/rooms/{id} retorna 404 para sala de outra clínica', function (): void {
    $otherClinic = Clinic::factory()->create();
    $otherRoom = Room::factory()->create(['clinic_id' => $otherClinic->id]);

    Passport::actingAs($this->admin);

    $this->deleteJson("/api/v1/rooms/{$otherRoom->id}")->assertNotFound();
});
