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
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

function serviceCompletedAppointment(string $clinicId, string $professionalId, string $startsAt, float $price): Appointment
{
    $inicio = CarbonImmutable::parse($startsAt);

    return Appointment::factory()->create([
        'clinic_id' => $clinicId,
        'professional_id' => $professionalId,
        'procedure_id' => Procedure::factory()->create(['clinic_id' => $clinicId]),
        'status' => AppointmentStatus::Completed,
        'price' => $price,
        'starts_at' => $inicio,
        'ends_at' => $inicio->addHour(),
    ]);
}

/** Comissão sempre acompanhada do atendimento concluído que a gerou. */
function serviceCommission(string $clinicId, string $professionalId, string $startsAt, float $price, float $amount): Commission
{
    $appointment = serviceCompletedAppointment($clinicId, $professionalId, $startsAt, $price);

    return Commission::factory()->create([
        'clinic_id' => $clinicId,
        'appointment_id' => $appointment->id,
        'professional_id' => $professionalId,
        'period' => CarbonImmutable::parse($startsAt)->format('Y-m'),
        'price' => $price,
        'amount' => $amount,
    ]);
}

describe('CommissionService::calculate', function (): void {
    beforeEach(function (): void {
        $this->service = app(CommissionService::class);
    });

    it('calcula comissão por percentual corretamente', function (): void {
        $amount = $this->service->calculate(CommissionType::Percentage, 10, 100.00);
        expect($amount)->toBe(10.0);
    });

    it('calcula comissão percentual com valores de borda (percentual zero)', function (): void {
        $amount = $this->service->calculate(CommissionType::Percentage, 0, 100.00);
        expect($amount)->toBe(0.0);
    });

    it('calcula comissão percentual com procedimento sem valor de comissão configurada', function (): void {
        $amount = $this->service->calculate(CommissionType::Percentage, 0, 250.00);
        expect($amount)->toBe(0.0);
    });

    it('calcula comissão por valor fixo', function (): void {
        $amount = $this->service->calculate(CommissionType::Fixed, 50.00, 300.00);
        expect($amount)->toBe(50.0);
    });

    it('calcula comissão fixo com comissão zero', function (): void {
        $amount = $this->service->calculate(CommissionType::Fixed, 0, 100.00);
        expect($amount)->toBe(0.0);
    });

    it('arredonda resultado para 2 casas decimais', function (): void {
        $amount = $this->service->calculate(CommissionType::Percentage, 33.333, 100.00);
        expect($amount)->toBe(33.33);
    });

    it('calcula percentual com preço fracionado', function (): void {
        $amount = $this->service->calculate(CommissionType::Percentage, 10, 150.50);
        expect($amount)->toBe(15.05);
    });
});

describe('CommissionService::getSummary', function (): void {
    beforeEach(function (): void {
        $this->service = app(CommissionService::class);
        $this->clinic = Clinic::factory()->create();
        $this->professional = User::factory()->create(['clinic_id' => $this->clinic->id]);
    });

    afterEach(function (): void {
        Carbon::setTestNow();
    });

    it('assume o mês corrente quando o período não é informado', function (): void {
        Carbon::setTestNow('2026-05-15 10:00:00');

        $summary = $this->service->getSummary($this->clinic->id);

        expect($summary['period'])->toBe('2026-05');
    });

    it('assume o mês corrente quando o período chega nulo', function (): void {
        Carbon::setTestNow(Carbon::parse('2026-11-01 00:00:00', $this->clinic->timezone));

        $summary = $this->service->getSummary($this->clinic->id, null);

        expect($summary['period'])->toBe('2026-11');
    });

    it('assume o mês corrente do relógio da clínica, e não o do relógio UTC', function (): void {
        // Meia-noite UTC do dia 1º ainda é o dia 31 do mês anterior em UTC-3.
        Carbon::setTestNow(Carbon::parse('2026-11-01 00:00:00', 'UTC'));

        $summary = $this->service->getSummary($this->clinic->id, null);

        expect($summary['period'])->toBe('2026-10');
    });

    it('assume o mês corrente sem virar de mês no último dia', function (): void {
        Carbon::setTestNow('2026-01-31 23:59:59');

        $summary = $this->service->getSummary($this->clinic->id);

        expect($summary['period'])->toBe('2026-01');
    });

    it('resume apenas o período informado', function (): void {
        serviceCommission($this->clinic->id, $this->professional->id, '2026-03-10 09:00:00', 800.00, 120.00);
        serviceCommission($this->clinic->id, $this->professional->id, '2026-04-10 09:00:00', 999.00, 99.00);

        expect($this->service->getSummary($this->clinic->id, '2026-03'))->toBe([
            'period' => '2026-03',
            'gross_revenue' => 800.0,
            'total_commissions' => 120.0,
            'paid_commissions' => 0.0,
            'open_commissions' => 120.0,
            'net_profit' => 680.0,
            'uses_commission' => true,
        ]);
    });

    it('devolve totais zerados para período sem comissões', function (): void {
        expect($this->service->getSummary($this->clinic->id, '2019-02'))->toBe([
            'period' => '2019-02',
            'gross_revenue' => 0.0,
            'total_commissions' => 0.0,
            'paid_commissions' => 0.0,
            'open_commissions' => 0.0,
            'net_profit' => 0.0,
            'uses_commission' => true,
        ]);
    });

    it('não soma comissão de outra clínica', function (): void {
        $otherClinic = Clinic::factory()->create();

        serviceCommission(
            $otherClinic->id,
            User::factory()->create(['clinic_id' => $otherClinic->id])->id,
            '2026-03-10 09:00:00',
            5000.00,
            500.00,
        );

        expect($this->service->getSummary($this->clinic->id, '2026-03'))->toBe([
            'period' => '2026-03',
            'gross_revenue' => 0.0,
            'total_commissions' => 0.0,
            'paid_commissions' => 0.0,
            'open_commissions' => 0.0,
            'net_profit' => 0.0,
            'uses_commission' => true,
        ]);
    });

    it('fatura o atendimento concluído do mês na clínica que não gera comissão', function (): void {
        $clinicWithoutCommission = Clinic::factory()->create(['uses_commission' => false]);
        $professional = User::factory()->create(['clinic_id' => $clinicWithoutCommission->id]);

        serviceCompletedAppointment($clinicWithoutCommission->id, $professional->id, '2026-03-10 09:00:00', 640.00);

        expect(Commission::count())->toBe(0)
            ->and($this->service->getSummary($clinicWithoutCommission->id, '2026-03'))->toBe([
                'period' => '2026-03',
                'gross_revenue' => 640.0,
                'total_commissions' => 0.0,
                'paid_commissions' => 0.0,
                'open_commissions' => 0.0,
                'net_profit' => 640.0,
                'uses_commission' => false,
            ]);
    });

    it('separa as comissões pagas das em aberto sem alterar o total do período', function (): void {
        serviceCommission($this->clinic->id, $this->professional->id, '2026-03-10 09:00:00', 400.00, 40.00)
            ->update(['status' => CommissionStatus::Paid, 'paid_at' => CarbonImmutable::parse('2026-04-01 09:00:00')]);
        serviceCommission($this->clinic->id, $this->professional->id, '2026-03-11 09:00:00', 300.00, 30.00);

        $summary = $this->service->getSummary($this->clinic->id, '2026-03');

        expect($summary['total_commissions'])->toBe(70.0)
            ->and($summary['paid_commissions'])->toBe(40.0)
            ->and($summary['open_commissions'])->toBe(30.0);
    });

    it('recorta faturamento e comissões pelo profissional informado', function (): void {
        $colega = User::factory()->create(['clinic_id' => $this->clinic->id]);

        serviceCommission($this->clinic->id, $this->professional->id, '2026-03-10 09:00:00', 500.00, 50.00);
        serviceCommission($this->clinic->id, $colega->id, '2026-03-10 09:00:00', 900.00, 90.00);

        expect($this->service->getSummary($this->clinic->id, '2026-03', $this->professional->id))->toBe([
            'period' => '2026-03',
            'gross_revenue' => 500.0,
            'total_commissions' => 50.0,
            'paid_commissions' => 0.0,
            'open_commissions' => 50.0,
            'net_profit' => 450.0,
            'uses_commission' => true,
        ]);
    });

    it('descreve a clínica inteira quando nenhum profissional é informado', function (): void {
        $colega = User::factory()->create(['clinic_id' => $this->clinic->id]);

        serviceCommission($this->clinic->id, $this->professional->id, '2026-03-10 09:00:00', 500.00, 50.00);
        serviceCommission($this->clinic->id, $colega->id, '2026-03-10 09:00:00', 900.00, 90.00);

        $summary = $this->service->getSummary($this->clinic->id, '2026-03');

        expect($summary['gross_revenue'])->toBe(1400.0)
            ->and($summary['total_commissions'])->toBe(140.0)
            ->and($summary['net_profit'])->toBe(1260.0);
    });
});
