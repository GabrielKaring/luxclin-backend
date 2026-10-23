<?php

declare(strict_types=1);

use App\Enums\CommissionStatus;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\Commission;
use App\Models\Procedure;
use App\Models\User;
use App\Repositories\Contracts\CommissionRepositoryInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

/*
|--------------------------------------------------------------------------
| Extrato de comissões do período inteiro, sem paginar
|--------------------------------------------------------------------------
|
| A exportação do relatório financeiro descreve o PERÍODO, não a página de 20
| linhas que a tela mostra. O conjunto devolvido aqui recorta exatamente o
| mesmo extrato da listagem — mesmos filtros, mesmo isolamento por clínica,
| mesma ordem — e vem com os relacionamentos já carregados, porque percorrer o
| período inteiro em N+1 é o que derruba a exportação de um mês cheio.
|
| Período sem nenhuma comissão é resposta legítima: coleção vazia, não erro.
|
*/

uses(RefreshDatabase::class);

function allForPeriodMember(string $clinicId, string $role): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinicId);

    $user = User::factory()->create(['clinic_id' => $clinicId]);
    $user->assignRole($role);

    return $user;
}

/**
 * @param  array<string, mixed>  $attributes
 */
function allForPeriodCommission(
    Clinic $clinic,
    User $professional,
    string $createdAt = '2026-06-01 10:00:00',
    array $attributes = [],
): Commission {
    $procedure = Procedure::factory()->create(['clinic_id' => $clinic->id]);

    $appointment = Appointment::factory()->create([
        'clinic_id' => $clinic->id,
        'professional_id' => $professional->id,
        'procedure_id' => $procedure->id,
    ]);

    return Carbon::withTestNow(Carbon::parse($createdAt), fn (): Commission => Commission::factory()->create([
        'clinic_id' => $clinic->id,
        'professional_id' => $professional->id,
        'procedure_id' => $procedure->id,
        'appointment_id' => $appointment->id,
        'period' => '2026-05',
        ...$attributes,
    ]));
}

beforeEach(function (): void {
    $this->repository = app(CommissionRepositoryInterface::class);

    $this->clinic = Clinic::factory()->create();
    $this->admin = allForPeriodMember($this->clinic->id, 'admin');
    $this->professional = allForPeriodMember($this->clinic->id, 'professional');

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
});

// ─── Conjunto inteiro do período, e não a página ────────────────────────────

it('devolve todas as comissões do período, e não apenas as 20 da primeira página', function (): void {
    foreach (range(1, 25) as $minute) {
        allForPeriodCommission($this->clinic, $this->professional, '2026-06-01 10:'.str_pad((string) $minute, 2, '0', STR_PAD_LEFT).':00');
    }

    Passport::actingAs($this->admin);

    expect($this->repository->allForPeriod(null, '2026-05'))->toHaveCount(25);
});

// ─── Isolamento entre clínicas ──────────────────────────────────────────────

it('não devolve no período comissão de outra clínica', function (): void {
    $minha = allForPeriodCommission($this->clinic, $this->professional);

    $otherClinic = Clinic::factory()->create();
    $otherProfessional = allForPeriodMember($otherClinic->id, 'professional');
    allForPeriodCommission($otherClinic, $otherProfessional);

    Passport::actingAs($this->admin);

    expect($this->repository->allForPeriod(null, '2026-05')->pluck('id')->all())->toBe([$minha->id]);
});

// ─── Ordem idêntica à da listagem paginada ──────────────────────────────────

it('emenda o período na mesma sequência das páginas do extrato somadas', function (): void {
    foreach (range(1, 25) as $minute) {
        allForPeriodCommission($this->clinic, $this->professional, '2026-06-01 10:'.str_pad((string) $minute, 2, '0', STR_PAD_LEFT).':00');
    }

    Passport::actingAs($this->admin);

    $idsDaPagina = function (int $page): array {
        Paginator::currentPageResolver(fn (): int => $page);

        return collect($this->repository->paginate(null, '2026-05')->items())->pluck('id')->all();
    };

    $paginado = [...$idsDaPagina(1), ...$idsDaPagina(2)];

    Paginator::currentPageResolver(fn (): int => 1);

    expect($this->repository->allForPeriod(null, '2026-05')->pluck('id')->all())->toBe($paginado);
});

// ─── Filtros ────────────────────────────────────────────────────────────────

it('recorta o conjunto pelo período informado', function (): void {
    $deMaio = allForPeriodCommission($this->clinic, $this->professional, '2026-06-01 10:00:00', ['period' => '2026-05']);
    allForPeriodCommission($this->clinic, $this->professional, '2026-07-01 10:00:00', ['period' => '2026-06']);

    Passport::actingAs($this->admin);

    expect($this->repository->allForPeriod(null, '2026-05')->pluck('id')->all())->toBe([$deMaio->id]);
});

it('recorta o conjunto pelo profissional informado', function (): void {
    $colega = allForPeriodMember($this->clinic->id, 'professional');

    $minha = allForPeriodCommission($this->clinic, $this->professional);
    allForPeriodCommission($this->clinic, $colega);

    Passport::actingAs($this->admin);

    expect($this->repository->allForPeriod($this->professional->id, '2026-05')->pluck('id')->all())
        ->toBe([$minha->id]);
});

it('não recorta período nenhum quando os dois filtros vêm ausentes', function (): void {
    $colega = allForPeriodMember($this->clinic->id, 'professional');

    allForPeriodCommission($this->clinic, $this->professional, '2026-06-01 10:00:00', ['period' => '2026-05']);
    allForPeriodCommission($this->clinic, $colega, '2026-07-01 10:00:00', ['period' => '2026-06']);

    Passport::actingAs($this->admin);

    expect($this->repository->allForPeriod())->toHaveCount(2);
});

it('devolve a comissão paga e a aberta do período, sem recortar por situação', function (): void {
    allForPeriodCommission($this->clinic, $this->professional, '2026-06-01 10:00:00', [
        'status' => CommissionStatus::Paid,
        'paid_at' => Carbon::parse('2026-06-02 09:00:00'),
    ]);

    allForPeriodCommission($this->clinic, $this->professional, '2026-06-01 10:01:00', [
        'status' => CommissionStatus::Open,
    ]);

    Passport::actingAs($this->admin);

    expect($this->repository->allForPeriod(null, '2026-05')->pluck('status')->all())
        ->toEqualCanonicalizing([CommissionStatus::Paid, CommissionStatus::Open]);
});

// ─── Relacionamentos carregados (exportação sem N+1) ───────────────────────

it('não dispara consulta adicional ao percorrer o período lendo os dados dos relacionamentos', function (): void {
    foreach (range(1, 25) as $minute) {
        allForPeriodCommission($this->clinic, $this->professional, '2026-06-01 10:'.str_pad((string) $minute, 2, '0', STR_PAD_LEFT).':00');
    }

    Passport::actingAs($this->admin);

    $found = $this->repository->allForPeriod(null, '2026-05');

    $queries = 0;
    DB::listen(function () use (&$queries): void {
        $queries++;
    });

    $found->each(function (Commission $commission): void {
        expect($commission->professional?->name)->not->toBeNull()
            ->and($commission->procedure?->name)->not->toBeNull()
            ->and($commission->appointment?->starts_at)->not->toBeNull();
    });

    expect($queries)->toBe(0);
});

// ─── Registro removido: o período o identifica, a página segue como antes ───

it('entrega no período o procedimento já excluído do catálogo, com o nome que ele tinha', function (): void {
    $commission = allForPeriodCommission($this->clinic, $this->professional);
    $procedure = $commission->procedure;
    $procedure->delete();

    Passport::actingAs($this->admin);

    $found = $this->repository->allForPeriod(null, '2026-05')->first();

    expect($found->procedure)->not->toBeNull()
        ->and($found->procedure->name)->toBe($procedure->name)
        ->and($found->procedure->trashed())->toBeTrue();
});

it('entrega no período o profissional já desligado, com o nome que ele tinha', function (): void {
    $commission = allForPeriodCommission($this->clinic, $this->professional);
    $this->professional->delete();

    Passport::actingAs($this->admin);

    $found = $this->repository->allForPeriod(null, '2026-05')->first();

    expect($found->id)->toBe($commission->id)
        ->and($found->professional)->not->toBeNull()
        ->and($found->professional->name)->toBe($this->professional->name)
        ->and($found->professional->trashed())->toBeTrue();
});

it('mantém a página do extrato sem o procedimento excluído do catálogo e com o profissional desligado', function (): void {
    $commission = allForPeriodCommission($this->clinic, $this->professional);
    $commission->procedure->delete();
    $this->professional->delete();

    Passport::actingAs($this->admin);

    $daPagina = $this->repository->paginate(null, '2026-05')->items()[0];

    expect($daPagina->procedure)->toBeNull()
        ->and($daPagina->professional?->name)->toBe($this->professional->name);
});
