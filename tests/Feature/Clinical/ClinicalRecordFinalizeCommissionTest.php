<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Enums\CommissionStatus;
use App\Enums\CommissionType;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\ClinicalRecord;
use App\Models\Commission;
use App\Models\Procedure;
use App\Models\User;
use App\Services\Clinical\ClinicalRecordService;
use App\Services\Financial\CommissionService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

/*
|--------------------------------------------------------------------------
| Finalização do prontuário → geração da comissão
|--------------------------------------------------------------------------
|
| Finalizar o prontuário conclui o atendimento E credita a comissão do
| profissional, na MESMA transação, com price/commission_type/commission_value
| congelados no momento do atendimento. Finalizar duas vezes o mesmo
| atendimento não duplica a comissão.
|
*/

uses(RefreshDatabase::class);

function commissionFlowMember(string $clinicId, string $role): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinicId);

    $user = User::factory()->create(['clinic_id' => $clinicId, 'is_active' => true]);
    $user->assignRole($role);

    return $user;
}

/**
 * Slot horário determinístico e sempre novo: a tabela appointments tem
 * constraint de exclusão que proíbe sobreposição por profissional.
 */
function commissionFlowSlot(): CarbonImmutable
{
    static $slot = 0;

    return CarbonImmutable::parse('2026-01-05 08:00:00')->addHours($slot++);
}

function commissionFlowAppointment(object $ctx, Procedure $procedure, float $price): Appointment
{
    $startsAt = commissionFlowSlot();

    return Appointment::factory()->create([
        'clinic_id' => $ctx->clinic->id,
        'client_id' => $ctx->client->id,
        'professional_id' => $ctx->professional->id,
        'procedure_id' => $procedure->id,
        'status' => AppointmentStatus::InProgress,
        'price' => $price,
        'starts_at' => $startsAt,
        'ends_at' => $startsAt->addHour(),
    ]);
}

function commissionFlowRecord(object $ctx, Appointment $appointment): ClinicalRecord
{
    return ClinicalRecord::factory()->create([
        'clinic_id' => $ctx->clinic->id,
        'appointment_id' => $appointment->id,
        'client_id' => $ctx->client->id,
        'professional_id' => $ctx->professional->id,
    ]);
}

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create();
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    $this->admin = commissionFlowMember($this->clinic->id, 'admin');
    $this->professional = commissionFlowMember($this->clinic->id, 'professional');
    $this->client = commissionFlowMember($this->clinic->id, 'client');
});

// ─── Uma finalização credita exatamente uma comissão ────────────────────────

it('finalizar o prontuário conclui o atendimento e gera exatamente uma comissão', function (): void {
    $procedure = Procedure::factory()->create([
        'clinic_id' => $this->clinic->id,
        'price' => 500.00,
        'commission_type' => 'percentage',
        'commission_value' => 10.00,
    ]);

    // Preço cobrado no atendimento difere do preço de tabela do procedimento:
    // a comissão tem de seguir o que foi efetivamente cobrado.
    $appointment = commissionFlowAppointment($this, $procedure, 200.00);
    $record = commissionFlowRecord($this, $appointment);

    Passport::actingAs($this->professional);

    $this->postJson("/api/v1/records/{$record->id}/finalize")->assertOk();

    expect($appointment->fresh()->status)->toBe(AppointmentStatus::Completed);
    expect(Commission::count())->toBe(1);

    $commission = Commission::firstOrFail();

    expect($commission->appointment_id)->toBe($appointment->id)
        ->and($commission->professional_id)->toBe($this->professional->id)
        ->and($commission->procedure_id)->toBe($procedure->id)
        ->and($commission->commission_type)->toBe(CommissionType::Percentage)
        ->and((float) $commission->commission_value)->toBe(10.00)
        ->and((float) $commission->price)->toBe(200.00)
        ->and((float) $commission->amount)->toBe(20.00)
        ->and($commission->period)->toBe($appointment->starts_at->format('Y-m'))
        ->and($commission->status)->toBe(CommissionStatus::Open);
});

it('congela o tipo e o valor de comissão fixos do procedimento no momento do atendimento', function (): void {
    $procedure = Procedure::factory()->create([
        'clinic_id' => $this->clinic->id,
        'price' => 300.00,
        'commission_type' => 'fixed',
        'commission_value' => 45.50,
    ]);

    $appointment = commissionFlowAppointment($this, $procedure, 300.00);
    $record = commissionFlowRecord($this, $appointment);

    Passport::actingAs($this->professional);

    $this->postJson("/api/v1/records/{$record->id}/finalize")->assertOk();

    $commission = Commission::firstOrFail();

    expect($commission->commission_type)->toBe(CommissionType::Fixed)
        ->and((float) $commission->commission_value)->toBe(45.50)
        ->and((float) $commission->amount)->toBe(45.50);
});

it('alterar o procedimento depois não altera a comissão já gerada', function (): void {
    $procedure = Procedure::factory()->create([
        'clinic_id' => $this->clinic->id,
        'price' => 200.00,
        'commission_type' => 'percentage',
        'commission_value' => 10.00,
    ]);

    $appointment = commissionFlowAppointment($this, $procedure, 200.00);
    $record = commissionFlowRecord($this, $appointment);

    Passport::actingAs($this->professional);

    $this->postJson("/api/v1/records/{$record->id}/finalize")->assertOk();

    $procedure->update([
        'price' => 900.00,
        'commission_type' => 'fixed',
        'commission_value' => 300.00,
    ]);

    $commission = Commission::firstOrFail();

    expect($commission->commission_type)->toBe(CommissionType::Percentage)
        ->and((float) $commission->commission_value)->toBe(10.00)
        ->and((float) $commission->price)->toBe(200.00)
        ->and((float) $commission->amount)->toBe(20.00);
});

// ─── A segunda finalização não duplica a comissão ───────────────────────────

it('segunda finalização do mesmo prontuário devolve 409 e não duplica a comissão', function (): void {
    $procedure = Procedure::factory()->create([
        'clinic_id' => $this->clinic->id,
        'commission_type' => 'percentage',
        'commission_value' => 10.00,
    ]);

    $appointment = commissionFlowAppointment($this, $procedure, 200.00);
    $record = commissionFlowRecord($this, $appointment);

    Passport::actingAs($this->professional);

    $this->postJson("/api/v1/records/{$record->id}/finalize")->assertOk();

    $this->postJson("/api/v1/records/{$record->id}/finalize")
        ->assertStatus(409)
        ->assertJsonPath('code', 'RESOURCE_CONFLICT');

    expect(Commission::count())->toBe(1);
});

it('gerar a comissão do mesmo atendimento uma segunda vez devolve o registro existente', function (): void {
    $procedure = Procedure::factory()->create([
        'clinic_id' => $this->clinic->id,
        'commission_type' => 'percentage',
        'commission_value' => 10.00,
    ]);

    $appointment = commissionFlowAppointment($this, $procedure, 200.00);
    $record = commissionFlowRecord($this, $appointment);

    Passport::actingAs($this->professional);

    $this->postJson("/api/v1/records/{$record->id}/finalize")->assertOk();

    $first = Commission::firstOrFail();

    $again = app(CommissionService::class)->generateForAppointment($appointment->fresh());

    expect($again->id)->toBe($first->id);
    expect(Commission::count())->toBe(1);
});

// ─── Atomicidade: comissão e finalização vivem ou morrem juntas ─────────────

it('falha após a geração da comissão reverte o prontuário, o atendimento e a comissão', function (): void {
    $procedure = Procedure::factory()->create([
        'clinic_id' => $this->clinic->id,
        'commission_type' => 'percentage',
        'commission_value' => 10.00,
    ]);

    $appointment = commissionFlowAppointment($this, $procedure, 200.00);
    $record = commissionFlowRecord($this, $appointment);

    Passport::actingAs($this->professional);

    // Falha simulada DEPOIS que a linha da comissão já foi inserida: só a
    // transação em volta de todo o fluxo desfaz o crédito indevido.
    Commission::created(function (): void {
        throw new RuntimeException('falha simulada após a geração da comissão');
    });

    expect(fn () => app(ClinicalRecordService::class)->finalize($this->professional, $record->id))
        ->toThrow(RuntimeException::class);

    expect(Commission::count())->toBe(0);

    $this->assertDatabaseHas('clinical_records', [
        'id' => $record->id,
        'status' => ClinicalRecord::STATUS_DRAFT,
        'finalized_at' => null,
    ]);

    $this->assertDatabaseHas('appointments', [
        'id' => $appointment->id,
        'status' => AppointmentStatus::InProgress->value,
    ]);
});

// ─── Caminho estranho — prontuário sem atendimento vinculado ─────────────────

it('finaliza sem gerar comissão quando o prontuário não tem atendimento vinculado', function (): void {
    $procedure = Procedure::factory()->create([
        'clinic_id' => $this->clinic->id,
        'commission_type' => 'percentage',
        'commission_value' => 10.00,
    ]);

    $appointment = commissionFlowAppointment($this, $procedure, 200.00);
    $record = commissionFlowRecord($this, $appointment);

    $appointment->delete();

    Passport::actingAs($this->professional);

    $this->postJson("/api/v1/records/{$record->id}/finalize")
        ->assertOk()
        ->assertJsonPath('data.status', ClinicalRecord::STATUS_FINALIZED);

    expect($record->fresh()->isFinalized())->toBeTrue();
    expect(Commission::count())->toBe(0);
});

// ─── Isolamento entre clínicas ───────────────────────────────────────────────

it('a comissão gerada pertence à clínica do atendimento e não vaza para outra clínica', function (): void {
    $procedure = Procedure::factory()->create([
        'clinic_id' => $this->clinic->id,
        'commission_type' => 'percentage',
        'commission_value' => 10.00,
    ]);

    $appointment = commissionFlowAppointment($this, $procedure, 200.00);
    $record = commissionFlowRecord($this, $appointment);

    Passport::actingAs($this->professional);
    $this->postJson("/api/v1/records/{$record->id}/finalize")->assertOk();

    $this->assertDatabaseHas('commissions', [
        'appointment_id' => $appointment->id,
        'clinic_id' => $this->clinic->id,
    ]);

    $otherClinic = Clinic::factory()->create();
    $otherAdmin = commissionFlowMember($otherClinic->id, 'admin');

    Passport::actingAs($otherAdmin);
    app(PermissionRegistrar::class)->setPermissionsTeamId($otherClinic->id);

    $period = $appointment->starts_at->format('Y-m');

    expect(app(CommissionService::class)->list($otherAdmin, period: $period)->commissions->total())->toBe(0);

    Passport::actingAs($this->admin);
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    expect(app(CommissionService::class)->list($this->admin, period: $period)->commissions->total())->toBe(1);
});
