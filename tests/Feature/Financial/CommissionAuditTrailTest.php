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
use Illuminate\Support\Carbon;
use Laravel\Passport\Passport;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Carbon::setTestNow('2026-05-20 14:30:00');

    $this->service = app(CommissionService::class);
    $this->closeUrl = '/api/v1/commissions/close';
    $this->period = '2026-05';

    $this->clinic = Clinic::factory()->create();

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    $this->admin = User::factory()->create(['clinic_id' => $this->clinic->id]);
    $this->admin->assignRole('admin');

    $this->professional = User::factory()->create(['clinic_id' => $this->clinic->id]);
    $this->professional->assignRole('professional');

    $this->client = User::factory()->create(['clinic_id' => $this->clinic->id]);
    $this->client->assignRole('client');
});

function commissionActivities(Commission $commission, string $event): array
{
    return Activity::query()
        ->where('subject_type', $commission->getMorphClass())
        ->where('subject_id', $commission->id)
        ->where('event', $event)
        ->orderBy('id')
        ->get()
        ->all();
}

describe('trilha de auditoria da comissão', function (): void {
    it('registra o pagamento com status e paid_at antigos e novos ao fechar o período', function (): void {
        $commission = Commission::factory()->create([
            'clinic_id' => $this->clinic->id,
            'professional_id' => $this->professional->id,
            'period' => $this->period,
            'status' => CommissionStatus::Open,
            'paid_at' => null,
        ]);

        Passport::actingAs($this->admin);

        $this->postJson($this->closeUrl, ['period' => $this->period])->assertOk();

        $activities = commissionActivities($commission, 'updated');

        expect($activities)->toHaveCount(1);

        $properties = $activities[0]->properties->toArray();

        expect($properties['old']['status'])->toBe(CommissionStatus::Open->value)
            ->and($properties['attributes']['status'])->toBe(CommissionStatus::Paid->value)
            ->and($properties['old']['paid_at'])->toBeNull()
            ->and(Carbon::parse($properties['attributes']['paid_at'])->toDateTimeString())
            ->toBe('2026-05-20 14:30:00');
    });

    it('atribui o fechamento ao usuário autenticado que o disparou', function (): void {
        $commission = Commission::factory()->create([
            'clinic_id' => $this->clinic->id,
            'professional_id' => $this->professional->id,
            'period' => $this->period,
            'status' => CommissionStatus::Open,
            'paid_at' => null,
        ]);

        Passport::actingAs($this->admin);

        $this->postJson($this->closeUrl, ['period' => $this->period])->assertOk();

        expect(commissionActivities($commission, 'updated')[0]->causer_id)->toBe($this->admin->id);
    });

    it('registra profissional, procedimento, período, tipo, valor da comissão, preço e valor apurado ao gerar a comissão', function (): void {
        $procedure = Procedure::factory()->create([
            'clinic_id' => $this->clinic->id,
            'price' => 300.00,
            'commission_type' => CommissionType::Percentage,
            'commission_value' => 15,
        ]);

        $appointment = Appointment::factory()->create([
            'clinic_id' => $this->clinic->id,
            'professional_id' => $this->professional->id,
            'client_id' => $this->client->id,
            'procedure_id' => $procedure->id,
            'price' => 300.00,
            'status' => AppointmentStatus::Completed,
            'starts_at' => now()->subHour(),
            'ends_at' => now(),
        ]);

        $commission = $this->service->generateForAppointment($appointment);

        $activities = commissionActivities($commission, 'created');

        expect($activities)->toHaveCount(1);

        $attributes = $activities[0]->properties->toArray()['attributes'];

        expect($attributes['professional_id'])->toBe($this->professional->id)
            ->and($attributes['procedure_id'])->toBe($procedure->id)
            ->and($attributes['period'])->toBe($commission->period)
            ->and($attributes['commission_type'])->toBe(CommissionType::Percentage->value)
            ->and((float) $attributes['commission_value'])->toBe(15.0)
            ->and((float) $attributes['price'])->toBe(300.00)
            ->and((float) $attributes['amount'])->toBe(45.00);
    });

    it('registra uma entrada por comissão com um único instante de pagamento, ainda que o relógio avance durante o fechamento', function (): void {
        $outroProfissional = User::factory()->create(['clinic_id' => $this->clinic->id]);
        $outroProfissional->assignRole('professional');

        $commissions = collect([$this->professional, $this->professional, $outroProfissional])
            ->map(fn (User $professional): Commission => Commission::factory()->create([
                'clinic_id' => $this->clinic->id,
                'professional_id' => $professional->id,
                'period' => $this->period,
                'status' => CommissionStatus::Open,
                'paid_at' => null,
            ]));

        Passport::actingAs($this->admin);

        $inicioDoFechamento = Carbon::now();
        $leituras = 0;

        Carbon::setTestNow(function () use ($inicioDoFechamento, &$leituras): Carbon {
            return $inicioDoFechamento->copy()->addSeconds($leituras++);
        });

        $this->postJson($this->closeUrl, ['period' => $this->period])->assertOk();

        Carbon::setTestNow($inicioDoFechamento);

        $registros = $commissions->map(function (Commission $commission): array {
            $activities = commissionActivities($commission, 'updated');

            expect($activities)->toHaveCount(1);

            return [
                'paid_at' => Carbon::parse($activities[0]->properties->toArray()['attributes']['paid_at'])
                    ->toDateTimeString(),
                'gravado_em' => $activities[0]->created_at->toDateTimeString(),
            ];
        });

        expect($registros->pluck('gravado_em')->unique())->toHaveCount(3)
            ->and($registros->pluck('paid_at')->unique())->toHaveCount(1);
    });

    it('não acrescenta entrada de trilha quando o mesmo período é fechado uma segunda vez', function (): void {
        $commission = Commission::factory()->create([
            'clinic_id' => $this->clinic->id,
            'professional_id' => $this->professional->id,
            'period' => $this->period,
            'status' => CommissionStatus::Open,
            'paid_at' => null,
        ]);

        Passport::actingAs($this->admin);

        $this->postJson($this->closeUrl, ['period' => $this->period])->assertOk();

        $this->postJson($this->closeUrl, ['period' => $this->period])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_ERROR')
            ->assertJsonPath('details.period', ['Não há comissão em aberto neste período.']);

        expect(commissionActivities($commission, 'updated'))->toHaveCount(1)
            ->and($commission->fresh()->paid_at->toDateTimeString())->toBe('2026-05-20 14:30:00');
    });
});
