<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Enums\ClinicalRecordStatus;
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
| Numa clínica que remunera por comissão, finalizar o prontuário conclui o
| atendimento E credita a comissão do profissional, na MESMA transação, com
| price/commission_type/commission_value congelados no momento do atendimento.
| Finalizar duas vezes o mesmo atendimento não duplica a comissão.
|
| Numa clínica que não remunera por comissão, a finalização conclui o
| atendimento do mesmo jeito e nenhuma comissão nasce.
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
    // Os casos deste arquivo, salvo onde dito o contrário, descrevem a clínica
    // que remunera por comissão.
    $this->clinic = Clinic::factory()->create(['uses_commission' => true]);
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

it('finaliza o atendimento cujo procedimento foi excluído e credita a comissão congelada dele', function (): void {
    $procedure = Procedure::factory()->create([
        'clinic_id' => $this->clinic->id,
        'price' => 400.00,
        'commission_type' => 'fixed',
        'commission_value' => 60.00,
    ]);

    $appointment = commissionFlowAppointment($this, $procedure, 400.00);
    $record = commissionFlowRecord($this, $appointment);

    $procedure->delete();

    Passport::actingAs($this->professional);

    $this->postJson("/api/v1/records/{$record->id}/finalize")->assertOk();

    expect($appointment->fresh()->status)->toBe(AppointmentStatus::Completed)
        ->and($record->fresh()->status)->toBe(ClinicalRecordStatus::Finalized)
        ->and(Commission::count())->toBe(1);

    $commission = Commission::firstOrFail();

    expect($commission->procedure_id)->toBe($procedure->id)
        ->and($commission->commission_type)->toBe(CommissionType::Fixed)
        ->and((float) $commission->amount)->toBe(60.00);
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
        'status' => ClinicalRecordStatus::Draft,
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
        ->assertJsonPath('data.status', ClinicalRecordStatus::Finalized->value);

    expect($record->fresh()->isFinalized())->toBeTrue();
    expect(Commission::count())->toBe(0);
});

// ─── Clínica que não remunera por comissão ───────────────────────────────────

it('clínica sem remuneração por comissão conclui o atendimento sem creditar comissão', function (): void {
    $this->clinic->update(['uses_commission' => false]);

    $procedure = Procedure::factory()->create([
        'clinic_id' => $this->clinic->id,
        'commission_type' => 'percentage',
        'commission_value' => 10.00,
    ]);

    $appointment = commissionFlowAppointment($this, $procedure, 200.00);
    $record = commissionFlowRecord($this, $appointment);

    Passport::actingAs($this->professional);

    $this->postJson("/api/v1/records/{$record->id}/finalize")
        ->assertOk()
        ->assertJsonPath('data.status', ClinicalRecordStatus::Finalized->value);

    expect($record->fresh()->isFinalized())->toBeTrue()
        ->and($record->fresh()->finalized_at)->not->toBeNull()
        ->and($appointment->fresh()->status)->toBe(AppointmentStatus::Completed);

    $this->assertDatabaseCount('commissions', 0);
});

it('desligar a comissão só vale para as finalizações seguintes', function (): void {
    $procedure = Procedure::factory()->create([
        'clinic_id' => $this->clinic->id,
        'commission_type' => 'percentage',
        'commission_value' => 10.00,
    ]);

    $before = commissionFlowAppointment($this, $procedure, 200.00);
    $beforeRecord = commissionFlowRecord($this, $before);

    Passport::actingAs($this->professional);
    $this->postJson("/api/v1/records/{$beforeRecord->id}/finalize")->assertOk();

    $this->clinic->update(['uses_commission' => false]);

    $after = commissionFlowAppointment($this, $procedure, 200.00);
    $afterRecord = commissionFlowRecord($this, $after);

    $this->postJson("/api/v1/records/{$afterRecord->id}/finalize")->assertOk();

    // A comissão do atendimento anterior é um crédito já concedido; desligar a
    // política adiante não pode revogá-lo.
    expect(Commission::count())->toBe(1);

    $this->assertDatabaseHas('commissions', ['appointment_id' => $before->id]);
    $this->assertDatabaseMissing('commissions', ['appointment_id' => $after->id]);
});

// ─── Caminho estranho — clínica do atendimento indisponível ──────────────────

it('clínica do atendimento removida aborta a finalização e desfaz tudo', function (): void {
    $procedure = Procedure::factory()->create([
        'clinic_id' => $this->clinic->id,
        'commission_type' => 'percentage',
        'commission_value' => 10.00,
    ]);

    $appointment = commissionFlowAppointment($this, $procedure, 200.00);
    $record = commissionFlowRecord($this, $appointment);

    // Sem a clínica ninguém sabe se o atendimento remunera; concluir o
    // atendimento assim deixaria o profissional sem o repasse em silêncio.
    $this->clinic->delete();

    expect(fn () => app(ClinicalRecordService::class)->finalize($this->professional, $record->id))
        ->toThrow(DomainException::class);

    $this->assertDatabaseHas('clinical_records', [
        'id' => $record->id,
        'status' => ClinicalRecordStatus::Draft,
        'finalized_at' => null,
    ]);

    $this->assertDatabaseHas('appointments', [
        'id' => $appointment->id,
        'status' => AppointmentStatus::InProgress->value,
    ]);

    $this->assertDatabaseCount('commissions', 0);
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
