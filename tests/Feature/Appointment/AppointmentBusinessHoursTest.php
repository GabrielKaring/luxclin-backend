<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\Procedure;
use App\Models\Room;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

uses(RefreshDatabase::class);

/**
 * Monta uma clínica com a janela informada e um contexto mínimo (recepcionista
 * autenticável, profissional, sala ativa e procedimento de 60 min sem
 * equipamento) para consultar disponibilidade.
 *
 * @param  array<string, mixed>  $clinicAttrs
 */
function bootClinic(array $clinicAttrs = [])
{
    /** @var TestCase $test */
    $test = test();

    $test->clinic = Clinic::factory()->create($clinicAttrs);

    app(PermissionRegistrar::class)->setPermissionsTeamId($test->clinic->id);

    $test->receptionist = User::factory()->create(['clinic_id' => $test->clinic->id, 'is_active' => true]);
    $test->receptionist->assignRole('receptionist');

    $test->client = User::factory()->create(['clinic_id' => $test->clinic->id, 'is_active' => true]);
    $test->professional = User::factory()->create(['clinic_id' => $test->clinic->id, 'is_active' => true]);
    $test->professional->assignRole('professional');

    $test->room = Room::factory()->create(['clinic_id' => $test->clinic->id]);

    $test->procedure = Procedure::factory()->create([
        'clinic_id' => $test->clinic->id,
        'duration_minutes' => 60,
        'equipment_id' => null,
    ]);

    // Pré-condição do POST /appointments: profissional habilitado ao procedimento.
    $test->procedure->professionals()->attach($test->professional->id);

    return $test;
}

/**
 * @return list<string> horários de início (ISO 8601) devolvidos pelo endpoint.
 */
function availabilitySlots(string $date): array
{
    /** @var TestCase $test */
    $test = test();

    Passport::actingAs($test->receptionist);

    return $test->getJson('/api/v1/appointments/availability?'.http_build_query([
        'professional_id' => $test->professional->id,
        'procedure_id' => $test->procedure->id,
        'date' => $date,
    ]))->assertOk()->json('data');
}

// ─── Janela default (America/Sao_Paulo, 08:00–18:00) é LOCAL ──────────────────

it('gera a grade de 08:00 a 18:00 no horário LOCAL da clínica default (-03:00)', function (): void {
    // Congela bem antes do dia consultado: a antecedência não recorta a grade.
    Carbon::setTestNow('2026-09-01 00:00:00');

    bootClinic(); // factory: America/Sao_Paulo, 08:00, 18:00

    $slots = availabilitySlots('2026-09-10');

    // Primeiro slot começa às 08:00 LOCAL (11:00 UTC), não às 08:00 UTC.
    expect($slots[0])->toBe('2026-09-10T11:00:00.000000Z');

    // Último início cabe antes das 18:00 local (procedimento de 60 min → 17:00).
    expect(end($slots))->toBe('2026-09-10T20:00:00.000000Z');

    // Toda a grade sai em UTC com Z, no formato dos Resources; nenhum slot às 08:00 UTC (bug antigo).
    foreach ($slots as $slot) {
        expect($slot)->toEndWith('.000000Z');
    }
    expect($slots)->not->toContain('2026-09-10T08:00:00.000000Z');

    // 08:00→17:00 local, passo de 30 min = 19 slots.
    expect($slots)->toHaveCount(19);
});

// ─── Fuso diferente de SP ─────────────────────────────────────────────────────

it('reflete a janela no fuso da clínica quando o timezone é America/Manaus (-04:00)', function (): void {
    Carbon::setTestNow('2026-09-01 00:00:00');

    bootClinic(['timezone' => 'America/Manaus']); // 08:00–18:00 em -04:00

    $slots = availabilitySlots('2026-09-10');

    expect($slots[0])->toBe('2026-09-10T12:00:00.000000Z')
        ->and(end($slots))->toBe('2026-09-10T21:00:00.000000Z');

    foreach ($slots as $slot) {
        expect($slot)->toEndWith('.000000Z');
    }
    // Não pode sair na janela de São Paulo.
    expect($slots)->not->toContain('2026-09-10T11:00:00.000000Z');
});

it('respeita opening_time e closing_time customizados da clínica (07:00–12:00)', function (): void {
    Carbon::setTestNow('2026-09-01 00:00:00');

    bootClinic(['opening_time' => '07:00', 'closing_time' => '12:00']);

    $slots = availabilitySlots('2026-09-10');

    // Abre 07:00 e o último início é 11:00 (fecha 12:00, procedimento de 60 min).
    expect($slots[0])->toBe('2026-09-10T10:00:00.000000Z')
        ->and(end($slots))->toBe('2026-09-10T14:00:00.000000Z');

    // Janela lida da clínica, não os 08:00–18:00 antigos hardcoded.
    expect($slots)->not->toContain('2026-09-10T15:00:00.000000Z');

    // 07:00→11:00 local, passo de 30 min = 9 slots.
    expect($slots)->toHaveCount(9);
});

// ─── Antecedência mínima respeita a janela/fuso (tempo congelado) ─────────────

it('a antecedência de 1h recorta os slots no fuso local da clínica', function (): void {
    // "Agora" = 13:00 UTC = 10:00 local. Antecedência de 1h → 11:00 local.
    Carbon::setTestNow('2026-09-10 13:00:00');

    bootClinic();

    $slots = availabilitySlots('2026-09-10');

    // Nada antes de 11:00 local; o primeiro disponível é exatamente 11:00 local.
    expect($slots[0])->toBe('2026-09-10T14:00:00.000000Z');

    foreach (['11:00', '12:00', '13:00', '13:30'] as $pastUtc) {
        expect($slots)->not->toContain("2026-09-10T{$pastUtc}:00.000000Z");
    }
    foreach ($slots as $slot) {
        expect($slot)->toEndWith('.000000Z');
    }
});

// ─── Sugestões do 409 respeitam a janela/fuso (tempo congelado) ───────────────

it('as sugestões do 409 caem na janela local da clínica', function (): void {
    // "Agora" = 09:00 UTC = 06:00 local: a janela inteira está no futuro.
    Carbon::setTestNow('2026-09-10 09:00:00');

    $test = bootClinic();

    // Profissional ocupado 10:00–11:00 local (13:00–14:00 UTC, armazenado em UTC).
    Appointment::factory()->create([
        'clinic_id' => $test->clinic->id,
        'client_id' => $test->client->id,
        'professional_id' => $test->professional->id,
        'procedure_id' => $test->procedure->id,
        'room_id' => $test->room->id,
        'starts_at' => Carbon::parse('2026-09-10 13:00:00'),
        'ends_at' => Carbon::parse('2026-09-10 14:00:00'),
        'status' => AppointmentStatus::Pending,
    ]);

    Passport::actingAs($test->receptionist);

    // Tenta 10:30 local (13:30 UTC) → conflita com o profissional.
    $response = $test->postJson('/api/v1/appointments', [
        'client_id' => $test->client->id,
        'professional_id' => $test->professional->id,
        'procedure_id' => $test->procedure->id,
        'room_id' => $test->room->id,
        'starts_at' => '2026-09-10T13:30:00+00:00',
    ])
        ->assertStatus(409)
        ->assertJsonPath('conflict', 'professional');

    $suggestions = $response->json('suggestions');

    // Primeiro horário livre após o conflito: 11:00 local, devolvido em UTC.
    expect($suggestions[0])->toBe('2026-09-10T14:00:00.000000Z');

    // Toda sugestão sai em UTC com Z e cai dentro da janela local 08:00–17:00.
    foreach ($suggestions as $suggestion) {
        expect($suggestion)->toEndWith('.000000Z');

        $localHour = (int) Carbon::parse($suggestion)->setTimezone('America/Sao_Paulo')->format('H');
        expect($localHour)->toBeGreaterThanOrEqual(8)->toBeLessThanOrEqual(17);
    }
});
