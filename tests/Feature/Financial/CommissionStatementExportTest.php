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
        statementCommission($this->clinic, $this->professional, $this->limpeza, '2026-05-10 15:00:00');
        Passport::actingAs($this->professional);

        $response = $this->get(STATEMENT_URL.'?period=2026-05')->assertOk();

        expect($response->headers->get('Content-Type'))->toBe('application/pdf')
            ->and($response->headers->get('Content-Disposition'))->toStartWith('attachment')
            ->and(statementFilename($response))->toBe('extrato-comissoes-bruno-esteticista-2026-05.pdf')
            ->and($response->getContent())->toBe(FakePdfRenderer::CONTENTS);
    });

    it('assume o mês corrente no fuso da clínica quando nenhuma competência é pedida', function (): void {
        $this->travelTo(CarbonImmutable::parse('2026-06-01 01:00:00', 'UTC'));
        statementCommission($this->clinic, $this->professional, $this->limpeza, '2026-05-31 23:30:00');
        Passport::actingAs($this->professional);

        $response = $this->get(STATEMENT_URL)->assertOk();

        expect(statementFilename($response))->toBe('extrato-comissoes-bruno-esteticista-2026-05.pdf')
            ->and($this->renderer->lastData()['period'])->toBe('05/2026');
    });

    it('entrega um PDF de verdade pelo renderizador registrado', function (): void {
        $this->app->forgetInstance(PdfRendererInterface::class);
        statementCommission($this->clinic, $this->professional, $this->limpeza, '2026-05-10 15:00:00');

        Passport::actingAs($this->professional);

        expect($this->get(STATEMENT_URL.'?period=2026-05')->assertOk()->getContent())->toStartWith('%PDF');
    });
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

    it('ordena as linhas pela data do atendimento, da mais antiga para a mais recente, independente da ordem de lançamento', function (): void {
        statementCommission($this->clinic, $this->professional, $this->limpeza, '2026-05-12 15:00:00', ['created_at' => '2026-05-01 10:00:00']);
        statementCommission($this->clinic, $this->professional, $this->limpeza, '2026-05-20 15:00:00', ['created_at' => '2026-05-02 10:00:00']);
        statementCommission($this->clinic, $this->professional, $this->limpeza, '2026-05-03 15:00:00', ['created_at' => '2026-05-03 10:00:00']);

        Passport::actingAs($this->professional);

        $this->get(STATEMENT_URL.'?period=2026-05')->assertOk();

        expect(collect($this->renderer->lastData()['commissions'])->pluck('date')->all())
            ->toBe(['03/05/2026', '12/05/2026', '20/05/2026']);
    });

    it('marca o profissional desligado e o procedimento excluído do catálogo, sem levar a marca ao nome do arquivo', function (): void {
        statementCommission($this->clinic, $this->professional, $this->limpeza, '2026-05-10 15:00:00');
        $this->limpeza->delete();
        $this->professional->delete();

        Passport::actingAs($this->admin);

        $response = $this->get(STATEMENT_URL."?period=2026-05&professional_id={$this->professional->id}")->assertOk();
        $data = $this->renderer->lastData();

        expect($data['professional']['name'])->toBe('Bruno Esteticista (desligado)')
            ->and(collect($data['commissions'])->pluck('procedure')->all())->toBe(['Limpeza de Pele (excluído do catálogo)'])
            ->and(statementFilename($response))->toBe('extrato-comissoes-bruno-esteticista-2026-05.pdf');
    });
});

describe('GET /api/v1/commissions/export — recusas', function (): void {
    it('recusa com 422 em period a clínica que não trabalha com comissão no mês sem comissão gravada, antes de cobrar o profissional da gestão', function (): void {
        $this->clinic->update(['uses_commission' => false]);
        statementCommission($this->clinic, $this->professional, $this->limpeza, '2026-04-10 15:00:00');
        statementCommission($this->otherClinic, $this->foreignProfessional, Procedure::factory()->create(['clinic_id' => $this->otherClinic->id]), '2026-05-10 15:00:00');

        Passport::actingAs($this->admin);

        $this->getJson(STATEMENT_URL.'?period=2026-05')
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_ERROR')
            ->assertJsonPath('details.period.0', 'Esta clínica não trabalha com comissão.')
            ->assertJsonMissingPath('details.professional_id');

        expect($this->renderer->renders())->toBe([]);
    });

    it('recusa com 422 em professional_id a gestão que não informa o profissional, antes de olhar o período vazio', function (string $role): void {
        $manager = statementMember($this->clinic->id, $role, 'Gestão da Clínica');
        statementCommission($this->clinic, $this->professional, $this->limpeza, '2026-04-10 15:00:00');

        Passport::actingAs($manager);

        $this->getJson(STATEMENT_URL.'?period=2026-05')
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_ERROR')
            ->assertJsonPath('details.professional_id.0', 'Informe o profissional do extrato.')
            ->assertJsonMissingPath('details.period');

        expect($this->renderer->renders())->toBe([]);
    })->with(['admin', 'owner']);

    it('recusa com 422 em period o período sem comissão do profissional, mesmo com comissão dele em outro mês e de colega no mesmo mês', function (): void {
        statementCommission($this->clinic, $this->professional, $this->limpeza, '2026-04-10 15:00:00');
        statementCommission($this->clinic, $this->colleague, $this->limpeza, '2026-05-10 15:00:00');

        Passport::actingAs($this->professional);

        $this->getJson(STATEMENT_URL.'?period=2026-05')
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_ERROR')
            ->assertJsonPath('details.period.0', 'Não há comissão deste profissional neste período.');

        expect($this->renderer->renders())->toBe([]);
    });
});

describe('GET /api/v1/commissions/export — clínica que não trabalha com comissão, no mês com comissão gravada', function (): void {
    beforeEach(function (): void {
        statementCommission($this->clinic, $this->professional, $this->limpeza, '2026-05-05 15:00:00', ['amount' => 10]);
        statementCommission($this->clinic, $this->colleague, $this->massagem, '2026-05-06 15:00:00', ['amount' => 90]);
        $this->clinic->update(['uses_commission' => false]);
    });

    it('entrega o extrato do profissional ao próprio profissional e à gestão que o informa', function (string $actor, string $requested): void {
        Passport::actingAs($this->{$actor});

        $response = $this->get(STATEMENT_URL."?period=2026-05&professional_id={$this->{$requested}->id}")->assertOk();
        $data = $this->renderer->lastData();

        expect(statementFilename($response))->toBe('extrato-comissoes-bruno-esteticista-2026-05.pdf')
            ->and($data['professional']['name'])->toBe('Bruno Esteticista')
            ->and(collect($data['commissions'])->pluck('procedure')->all())->toBe(['Limpeza de Pele'])
            ->and($data['totals']['total'])->toBe('R$ 10,00');
    })->with([
        'profissional pedindo o de um colega' => ['professional', 'colleague'],
        'gestão informando o profissional' => ['admin', 'professional'],
    ]);

    it('recusa com 422 em period o profissional sem comissão no mês, sem tratar a clínica como sem comissão', function (): void {
        $semComissao = statementMember($this->clinic->id, 'professional', 'Dora Sem Comissão');

        Passport::actingAs($semComissao);

        $this->getJson(STATEMENT_URL.'?period=2026-05')
            ->assertUnprocessable()
            ->assertJsonPath('details.period.0', 'Não há comissão deste profissional neste período.');

        expect($this->renderer->renders())->toBe([]);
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

    it('trata o profissional de outra clínica como período sem comissão, sem gerar documento nem revelar o nome', function (): void {
        $foreignProcedure = Procedure::factory()->create(['clinic_id' => $this->otherClinic->id, 'name' => 'Procedimento Alheio']);
        statementCommission($this->otherClinic, $this->foreignProfessional, $foreignProcedure, '2026-05-05 15:00:00', ['amount' => 500]);

        Passport::actingAs($this->admin);

        $response = $this->getJson(STATEMENT_URL."?period=2026-05&professional_id={$this->foreignProfessional->id}")
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_ERROR')
            ->assertJsonPath('details.period.0', 'Não há comissão deste profissional neste período.');

        expect($this->renderer->renders())->toBe([])
            ->and($response->getContent())->not->toContain('Zelda');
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
        statementCommission($this->clinic, $this->professional, $this->limpeza, '2026-05-10 15:00:00');
        Passport::actingAs($this->professional);

        foreach (range(1, STATEMENT_PER_MINUTE) as $_) {
            $this->get(STATEMENT_URL.'?period=2026-05')->assertOk();
        }

        $this->getJson(STATEMENT_URL.'?period=2026-05')->assertStatus(429)->assertJsonPath('code', 'TOO_MANY_REQUESTS');

        expect($this->renderer->renders())->toHaveCount(STATEMENT_PER_MINUTE);
    });
});
