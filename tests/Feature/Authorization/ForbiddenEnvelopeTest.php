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

    $this->receptionist = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $this->receptionist->assignRole('receptionist');

    $this->professional = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $this->professional->assignRole('professional');
});

// ─── GET (leitura) — rota role:admin|owner ───────────────────────────────────

it('GET /api/v1/rooms sem papel admin|owner retorna 403 com envelope FORBIDDEN', function (): void {
    Passport::actingAs($this->receptionist);

    $this->getJson('/api/v1/rooms')
        ->assertForbidden()
        ->assertJsonPath('error', true)
        ->assertJsonPath('code', 'FORBIDDEN')
        ->assertJsonPath('message', 'Acesso negado.');
});

it('GET /api/v1/rooms para professional também traz o envelope FORBIDDEN', function (): void {
    Passport::actingAs($this->professional);

    $this->getJson('/api/v1/rooms')
        ->assertForbidden()
        ->assertJsonPath('error', true)
        ->assertJsonPath('code', 'FORBIDDEN');
});

// ─── POST (escrita) — rota role:admin|owner ──────────────────────────────────

it('POST /api/v1/rooms sem papel admin|owner retorna 403 com envelope FORBIDDEN', function (): void {
    Passport::actingAs($this->receptionist);

    $this->postJson('/api/v1/rooms', ['name' => 'Sala 1'])
        ->assertForbidden()
        ->assertJsonPath('error', true)
        ->assertJsonPath('code', 'FORBIDDEN')
        ->assertJsonPath('message', 'Acesso negado.');
});

// ─── PUT/DELETE (escrita) — gating precede a resolução do recurso ─────────────

it('PUT /api/v1/rooms/{room} sem papel admin|owner retorna 403 com envelope FORBIDDEN', function (): void {
    $room = Room::factory()->create(['clinic_id' => $this->clinic->id]);

    Passport::actingAs($this->professional);

    $this->putJson("/api/v1/rooms/{$room->id}", ['name' => 'Renomeada'])
        ->assertForbidden()
        ->assertJsonPath('error', true)
        ->assertJsonPath('code', 'FORBIDDEN');
});

it('DELETE /api/v1/rooms/{room} sem papel admin|owner retorna 403 com envelope FORBIDDEN', function (): void {
    $room = Room::factory()->create(['clinic_id' => $this->clinic->id]);

    Passport::actingAs($this->receptionist);

    $this->deleteJson("/api/v1/rooms/{$room->id}")
        ->assertForbidden()
        ->assertJsonPath('error', true)
        ->assertJsonPath('code', 'FORBIDDEN');
});
