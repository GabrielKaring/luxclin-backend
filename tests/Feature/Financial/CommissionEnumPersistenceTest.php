<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Enums\CommissionStatus;
use App\Enums\CommissionType;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\Commission;
use App\Models\Procedure;
use App\Models\User;
use App\Services\Financial\CommissionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

/*
|--------------------------------------------------------------------------
| Comissão: tipo e status como enum de domínio
|--------------------------------------------------------------------------
|
| O tipo de comissão e o status são conjuntos fechados: o model devolve o
| case, o banco guarda a string do enum do Postgres e o JSON da API continua
| entregando a string crua — o contrato com o cliente não muda.
|
*/

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->service = app(CommissionService::class);
    $this->indexUrl = '/api/v1/commissions';
    $this->closeUrl = '/api/v1/commissions/close';

    $this->clinic = Clinic::factory()->create();

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    $this->admin = User::factory()->create(['clinic_id' => $this->clinic->id]);
    $this->admin->assignRole('admin');

    $this->professional = User::factory()->create(['clinic_id' => $this->clinic->id]);
    $this->professional->assignRole('professional');

    $this->client = User::factory()->create(['clinic_id' => $this->clinic->id]);
    $this->client->assignRole('client');
});

/**
 * Agendamento concluído pronto para virar comissão.
 */
function completedAppointmentFor(object $test, Procedure $procedure, float $price): Appointment
{
    return Appointment::factory()->create([
        'clinic_id' => $test->clinic->id,
        'professional_id' => $test->professional->id,
        'client_id' => $test->client->id,
        'procedure_id' => $procedure->id,
        'price' => $price,
        'status' => AppointmentStatus::Completed,
        'starts_at' => now()->subHour(),
        'ends_at' => now(),
    ]);
}

// ─── Casts do model ─────────────────────────────────────────────────────────

it('devolve o tipo de comissão como enum ao reler a comissão do banco', function (CommissionType $type): void {
    $commission = Commission::factory()->create([
        'clinic_id' => $this->clinic->id,
        'professional_id' => $this->professional->id,
        'commission_type' => $type,
    ]);

    expect(Commission::withoutGlobalScopes()->findOrFail($commission->id)->commission_type)->toBe($type);
})->with([
    'percentual' => CommissionType::Percentage,
    'fixo' => CommissionType::Fixed,
]);

it('devolve o status como enum ao reler a comissão do banco', function (CommissionStatus $status): void {
    $commission = Commission::factory()->create([
        'clinic_id' => $this->clinic->id,
        'professional_id' => $this->professional->id,
        'status' => $status,
    ]);

    expect(Commission::withoutGlobalScopes()->findOrFail($commission->id)->status)->toBe($status);
})->with([
    'aberta' => CommissionStatus::Open,
    'paga' => CommissionStatus::Paid,
]);

it('devolve o tipo de comissão do procedimento como enum ao relê-lo do banco', function (CommissionType $type): void {
    $procedure = Procedure::factory()->create([
        'clinic_id' => $this->clinic->id,
        'commission_type' => $type,
    ]);

    expect(Procedure::withoutGlobalScopes()->findOrFail($procedure->id)->commission_type)->toBe($type);
})->with([
    'percentual' => CommissionType::Percentage,
    'fixo' => CommissionType::Fixed,
]);

it('reconhece como paga apenas a comissão fechada', function (CommissionStatus $status, bool $isPaid): void {
    $commission = Commission::factory()->create([
        'clinic_id' => $this->clinic->id,
        'professional_id' => $this->professional->id,
        'status' => $status,
    ]);

    expect($commission->isPaid())->toBe($isPaid);
})->with([
    'aberta' => [CommissionStatus::Open, false],
    'paga' => [CommissionStatus::Paid, true],
]);

// ─── Persistência ───────────────────────────────────────────────────────────

it('grava o status aberto e o snapshot do tipo com a string do enum na coluna', function (CommissionType $type, float $commissionValue): void {
    $procedure = Procedure::factory()->create([
        'clinic_id' => $this->clinic->id,
        'price' => 200.00,
        'commission_type' => $type,
        'commission_value' => $commissionValue,
    ]);

    $commission = $this->service->generateForAppointment(completedAppointmentFor($this, $procedure, 200.00));

    $row = DB::table('commissions')->where('id', $commission->id)->first();

    expect($row->status)->toBe(CommissionStatus::Open->value)
        ->and($row->commission_type)->toBe($type->value);
})->with([
    'percentual' => [CommissionType::Percentage, 10.0],
    'fixo' => [CommissionType::Fixed, 50.0],
]);

it('grava a string paid na coluna ao fechar o período', function (): void {
    $commission = Commission::factory()->create([
        'clinic_id' => $this->clinic->id,
        'professional_id' => $this->professional->id,
        'period' => '2026-05',
        'status' => CommissionStatus::Open,
    ]);

    $this->service->closePeriod($this->clinic->id, '2026-05');

    expect(DB::table('commissions')->where('id', $commission->id)->value('status'))
        ->toBe(CommissionStatus::Paid->value);
});

it('recolhe no fechamento apenas as comissões abertas do período pedido', function (): void {
    $doPeriodo = Commission::factory()->create([
        'clinic_id' => $this->clinic->id,
        'professional_id' => $this->professional->id,
        'period' => '2026-05',
        'status' => CommissionStatus::Open,
    ]);

    $deOutroPeriodo = Commission::factory()->create([
        'clinic_id' => $this->clinic->id,
        'professional_id' => $this->professional->id,
        'period' => '2026-06',
        'status' => CommissionStatus::Open,
    ]);

    $this->service->closePeriod($this->clinic->id, '2026-05');

    expect($doPeriodo->fresh()->status)->toBe(CommissionStatus::Paid)
        ->and($deOutroPeriodo->fresh()->status)->toBe(CommissionStatus::Open);
});

it('não recolhe no fechamento comissão aberta de outra clínica no mesmo período', function (): void {
    Commission::factory()->create([
        'clinic_id' => $this->clinic->id,
        'professional_id' => $this->professional->id,
        'period' => '2026-05',
        'status' => CommissionStatus::Open,
    ]);

    $outraClinica = Clinic::factory()->create();
    $daOutraClinica = Commission::factory()->create([
        'clinic_id' => $outraClinica->id,
        'period' => '2026-05',
        'status' => CommissionStatus::Open,
    ]);

    $this->service->closePeriod($this->clinic->id, '2026-05');

    expect($daOutraClinica->fresh()->status)->toBe(CommissionStatus::Open);
});

it('não reescreve na coluna a comissão já paga ao fechar o período de novo', function (): void {
    $this->travelTo('2026-05-31 18:00:00');

    $doPrimeiroFechamento = Commission::factory()->create([
        'clinic_id' => $this->clinic->id,
        'professional_id' => $this->professional->id,
        'period' => '2026-05',
        'status' => CommissionStatus::Open,
    ]);

    $this->service->closePeriod($this->clinic->id, '2026-05');

    $primeiraLinha = DB::table('commissions')->where('id', $doPrimeiroFechamento->id)->first();

    $this->travelTo('2026-06-10 09:00:00');

    $atrasada = Commission::factory()->create([
        'clinic_id' => $this->clinic->id,
        'professional_id' => $this->professional->id,
        'period' => '2026-05',
        'status' => CommissionStatus::Open,
    ]);

    $this->service->closePeriod($this->clinic->id, '2026-05');

    $primeiraLinhaRelida = DB::table('commissions')->where('id', $doPrimeiroFechamento->id)->first();

    expect($primeiraLinhaRelida->status)->toBe(CommissionStatus::Paid->value)
        ->and($primeiraLinhaRelida->paid_at)->toBe($primeiraLinha->paid_at)
        ->and(DB::table('commissions')->where('id', $atrasada->id)->value('status'))
        ->toBe(CommissionStatus::Paid->value);
});

// ─── Contrato JSON do extrato ───────────────────────────────────────────────

it('entrega tipo e status como string no extrato de comissões', function (CommissionType $type, CommissionStatus $status): void {
    Commission::factory()->create([
        'clinic_id' => $this->clinic->id,
        'professional_id' => $this->professional->id,
        'commission_type' => $type,
        'status' => $status,
    ]);

    Passport::actingAs($this->admin);

    $this->getJson($this->indexUrl)
        ->assertOk()
        ->assertJsonPath('data.0.commission_type', $type->value)
        ->assertJsonPath('data.0.status', $status->value);
})->with([
    'percentual aberta' => [CommissionType::Percentage, CommissionStatus::Open],
    'fixa paga' => [CommissionType::Fixed, CommissionStatus::Paid],
]);

it('devolve 422 no endpoint de fechamento quando todas as comissões do período já estão pagas', function (): void {
    Commission::factory()->create([
        'clinic_id' => $this->clinic->id,
        'professional_id' => $this->professional->id,
        'period' => '2026-05',
        'status' => CommissionStatus::Paid,
        'paid_at' => now(),
    ]);

    Passport::actingAs($this->admin);

    $this->postJson($this->closeUrl, ['period' => '2026-05'])
        ->assertUnprocessable()
        ->assertJsonPath('error', true)
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonPath('details.period', ['No completed appointments in this period']);
});
