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
use App\Services\Pdf\Contracts\PdfRendererInterface;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\FakePdfRenderer;

uses(RefreshDatabase::class);

const STATEMENT_URL = '/api/v1/commissions/export';

const STATEMENT_PER_MINUTE = 5;

function statementMember(string $clinicId, string $role, string $name): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinicId);

    $user = User::factory()->create(['clinic_id' => $clinicId, 'name' => $name, 'is_active' => true]);
    $user->assignRole($role);

    return $user;
}

function statementCommission(Clinic $clinic, User $professional, Procedure $procedure, string $startsAtUtc, array $attributes = []): Commission
{
    $startsAt = CarbonImmutable::parse($startsAtUtc, 'UTC');

    $appointment = Appointment::factory()->create([
        'clinic_id' => $clinic->id,
        'professional_id' => $professional->id,
        'procedure_id' => $procedure->id,
        'starts_at' => $startsAt,
        'ends_at' => $startsAt->addMinutes(30),
        'status' => AppointmentStatus::Completed,
        'price' => $attributes['price'] ?? 100,
    ]);

    return Commission::factory()->create([
        'clinic_id' => $clinic->id,
        'appointment_id' => $appointment->id,
        'professional_id' => $professional->id,
        'procedure_id' => $procedure->id,
        'commission_type' => CommissionType::Percentage,
        'commission_value' => 10,
        'price' => 100,
        'amount' => 10,
        'period' => $startsAt->setTimezone($clinic->timezone)->format('Y-m'),
        ...$attributes,
    ]);
}

function statementFilename(TestResponse $response): ?string
{
    $disposition = $response->headers->get('Content-Disposition') ?? '';

    return preg_match('/filename="?([^";]+)"?/', $disposition, $matches) === 1 ? $matches[1] : null;
}

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-06-10 12:00:00', 'UTC'));

    $this->renderer = new FakePdfRenderer;
    $this->app->instance(PdfRendererInterface::class, $this->renderer);

    $this->clinic = Clinic::factory()->create(['name' => 'Clínica Aurora', 'timezone' => 'America/Sao_Paulo']);
    $this->otherClinic = Clinic::factory()->create(['name' => 'Clínica Distante', 'timezone' => 'America/Sao_Paulo']);

    $this->admin = statementMember($this->clinic->id, 'admin', 'Ana Gestora');
    $this->professional = statementMember($this->clinic->id, 'professional', 'Bruno Esteticista');
    $this->colleague = statementMember($this->clinic->id, 'professional', 'Carla Fisioterapeuta');
    $this->receptionist = statementMember($this->clinic->id, 'receptionist', 'Rita Recepção');
    $this->client = statementMember($this->clinic->id, 'client', 'Maria Cliente');
    $this->foreignProfessional = statementMember($this->otherClinic->id, 'professional', 'Zelda Forasteira');

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    $this->limpeza = Procedure::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Limpeza de Pele']);
    $this->massagem = Procedure::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Massagem Relaxante']);
});

describe('GET /api/v1/commissions/export — download', function (): void {
    it('entrega o extrato como anexo PDF nomeado pelo profissional e pela competência', function (): void {
        Passport::actingAs($this->professional);

        $response = $this->get(STATEMENT_URL.'?period=2026-05')->assertOk();

        expect($response->headers->get('Content-Type'))->toBe('application/pdf')
            ->and($response->headers->get('Content-Disposition'))->toStartWith('attachment')
            ->and(statementFilename($response))->toBe('extrato-comissoes-bruno-esteticista-2026-05.pdf')
            ->and($response->getContent())->toBe(FakePdfRenderer::CONTENTS);
    });

    it('assume o mês corrente no fuso da clínica quando nenhuma competência é pedida', function (): void {
        $this->travelTo(CarbonImmutable::parse('2026-06-01 01:00:00', 'UTC'));
        Passport::actingAs($this->professional);

        $response = $this->get(STATEMENT_URL)->assertOk();

        expect(statementFilename($response))->toBe('extrato-comissoes-bruno-esteticista-2026-05.pdf')
            ->and($this->renderer->lastData()['period'])->toBe('05/2026');
    });

    it('entrega um PDF de verdade pelo renderizador registrado, com e sem comissões no período', function (bool $withCommission): void {
        $this->app->forgetInstance(PdfRendererInterface::class);

        if ($withCommission) {
            statementCommission($this->clinic, $this->professional, $this->limpeza, '2026-05-10 15:00:00');
        }

        Passport::actingAs($this->professional);

        expect($this->get(STATEMENT_URL.'?period=2026-05')->assertOk()->getContent())->toStartWith('%PDF');
    })->with(['com comissões' => true, 'sem comissões' => false]);
});

describe('GET /api/v1/commissions/export — conteúdo do documento', function (): void {
    it('identifica clínica, profissional e competência e lista cada comissão com data local, valores e situação', function (): void {
        statementCommission($this->clinic, $this->professional, $this->limpeza, '2026-06-01 02:30:00', [
            'price' => 200,
            'commission_value' => 12.5,
            'amount' => 25,
            'status' => CommissionStatus::Paid,
            'paid_at' => CarbonImmutable::parse('2026-06-01 01:00:00', 'UTC'),
        ]);
        statementCommission($this->clinic, $this->professional, $this->massagem, '2026-05-10 15:00:00', [
            'price' => 150,
            'commission_type' => CommissionType::Fixed,
            'commission_value' => 30,
            'amount' => 30,
        ]);

        Passport::actingAs($this->professional);

        $this->get(STATEMENT_URL.'?period=2026-05')->assertOk();

        $data = $this->renderer->lastData();
        $lines = collect($data['commissions'])->keyBy('procedure');

        expect($data['clinic']['name'])->toBe('Clínica Aurora')
            ->and($data['professional']['name'])->toBe('Bruno Esteticista')
            ->and($data['period'])->toBe('05/2026')
            ->and($lines)->toHaveCount(2)
            ->and($lines['Limpeza de Pele'])->toMatchArray([
                'date' => '31/05/2026',
                'price' => 'R$ 200,00',
                'agreed_commission' => '12,5%',
                'amount' => 'R$ 25,00',
                'status' => 'Pago em 31/05/2026',
            ])
            ->and($lines['Massagem Relaxante'])->toMatchArray([
                'date' => '10/05/2026',
                'price' => 'R$ 150,00',
                'agreed_commission' => 'R$ 30,00',
                'amount' => 'R$ 30,00',
                'status' => 'Em aberto',
            ]);
    });

    it('fecha o rodapé com o mesmo total da listagem do período, somando pago e em aberto', function (): void {
        statementCommission($this->clinic, $this->professional, $this->limpeza, '2026-05-05 15:00:00', [
            'amount' => 15,
            'status' => CommissionStatus::Paid,
            'paid_at' => CarbonImmutable::parse('2026-05-30 15:00:00', 'UTC'),
        ]);
        statementCommission($this->clinic, $this->professional, $this->massagem, '2026-05-06 15:00:00', ['amount' => 25.5]);
        statementCommission($this->clinic, $this->colleague, $this->massagem, '2026-05-07 15:00:00', ['amount' => 99]);
        statementCommission($this->clinic, $this->professional, $this->massagem, '2026-04-07 15:00:00', ['amount' => 77]);

        Passport::actingAs($this->admin);

        $listed = $this->getJson("/api/v1/commissions?period=2026-05&professional_id={$this->professional->id}")
            ->assertOk()
            ->json('meta.total_amount');

        $this->get(STATEMENT_URL."?period=2026-05&professional_id={$this->professional->id}")->assertOk();

        expect($this->renderer->lastData()['totals'])->toBe([
            'total' => Money::brl((float) $listed),
            'paid' => 'R$ 15,00',
            'open' => 'R$ 25,50',
        ])
            ->and(Money::brl((float) $listed))->toBe('R$ 40,50');
    });
});

describe('GET /api/v1/commissions/export — recorte', function (): void {
    it('entrega ao profissional o próprio extrato mesmo quando ele pede o de um colega', function (): void {
        statementCommission($this->clinic, $this->professional, $this->limpeza, '2026-05-05 15:00:00', ['amount' => 10]);
        statementCommission($this->clinic, $this->colleague, $this->massagem, '2026-05-06 15:00:00', ['amount' => 90]);

        Passport::actingAs($this->professional);

        $response = $this->get(STATEMENT_URL."?period=2026-05&professional_id={$this->colleague->id}")->assertOk();
        $data = $this->renderer->lastData();

        expect(statementFilename($response))->toBe('extrato-comissoes-bruno-esteticista-2026-05.pdf')
            ->and($data['professional']['name'])->toBe('Bruno Esteticista')
            ->and(collect($data['commissions'])->pluck('procedure')->all())->toBe(['Limpeza de Pele'])
            ->and($data['totals']['total'])->toBe('R$ 10,00');
    });

    it('não traz comissão nem o nome do profissional de outra clínica', function (): void {
        $foreignProcedure = Procedure::factory()->create(['clinic_id' => $this->otherClinic->id, 'name' => 'Procedimento Alheio']);
        statementCommission($this->otherClinic, $this->foreignProfessional, $foreignProcedure, '2026-05-05 15:00:00', ['amount' => 500]);

        Passport::actingAs($this->admin);

        $response = $this->get(STATEMENT_URL."?period=2026-05&professional_id={$this->foreignProfessional->id}")->assertOk();
        $data = $this->renderer->lastData();

        expect($data['commissions'])->toBe([])
            ->and($data['totals']['total'])->toBe('R$ 0,00')
            ->and($data['professional']['name'])->not->toContain('Zelda')
            ->and(statementFilename($response))->not->toContain('zelda');
    });
});

describe('GET /api/v1/commissions/export — acesso e entrada', function (): void {
    it('exige autenticação', function (): void {
        $this->getJson(STATEMENT_URL)->assertUnauthorized()->assertJsonPath('code', 'UNAUTHENTICATED');

        expect($this->renderer->renders())->toBe([]);
    });

    it('recusa papel sem acesso às comissões', function (string $actor): void {
        Passport::actingAs($this->{$actor});

        $this->getJson(STATEMENT_URL.'?period=2026-05')->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');

        expect($this->renderer->renders())->toBe([]);
    })->with(['receptionist', 'client']);

    it('recusa competência fora do formato YYYY-MM', function (): void {
        Passport::actingAs($this->professional);

        $this->getJson(STATEMENT_URL.'?period=2026-5')
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_ERROR')
            ->assertJsonStructure(['details' => ['period']]);
    });

    it('recusa com 429 o download além do limite por minuto do usuário', function (): void {
        Passport::actingAs($this->professional);

        foreach (range(1, STATEMENT_PER_MINUTE) as $_) {
            $this->get(STATEMENT_URL.'?period=2026-05')->assertOk();
        }

        $this->getJson(STATEMENT_URL.'?period=2026-05')->assertStatus(429)->assertJsonPath('code', 'TOO_MANY_REQUESTS');

        expect($this->renderer->renders())->toHaveCount(STATEMENT_PER_MINUTE);
    });
});
