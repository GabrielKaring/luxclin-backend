<?php

declare(strict_types=1);

use App\Enums\CommissionStatus;
use App\Models\Clinic;
use App\Models\Commission;
use App\Models\User;
use App\Repositories\Contracts\CommissionRepositoryInterface;
use App\Repositories\Eloquent\CommissionRepository;
use App\Services\Financial\CommissionService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/*
 * O fechamento é "ler as comissões abertas, decidir, pagar". Duas requisições
 * simultâneas só se enxergam depois do commit, então estes testes precisam de
 * dados commitados e de uma segunda conexão real — a transação do
 * RefreshDatabase esconderia a corrida.
 */
uses(DatabaseTruncation::class);

/** Data de pagamento que só a requisição rival grava: se aparecer, ela pagou. */
const RIVAL_PAID_AT = '2001-01-01 00:00:00';

beforeEach(function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        $this->markTestSkipped('O FOR UPDATE só serializa de verdade no PostgreSQL.');
    }

    config(['database.connections.concurrent' => config('database.connections.pgsql')]);

    $this->service = app(CommissionService::class);
    $this->period = '2026-03';

    $this->clinic = Clinic::factory()->create(['uses_commission' => true]);

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    $this->professional = User::factory()->create(['clinic_id' => $this->clinic->id]);
    $this->professional->assignRole('professional');
});

afterEach(function (): void {
    if (DB::getDriverName() === 'pgsql') {
        $this->truncateTablesForAllConnections();
    }
});

function openCommission(float $amount): Commission
{
    /** @var TestCase $test */
    $test = test();

    return Commission::factory()->create([
        'clinic_id' => $test->clinic->id,
        'professional_id' => $test->professional->id,
        'amount' => $amount,
        'period' => $test->period,
        'status' => CommissionStatus::Open,
    ]);
}

/**
 * A requisição rival: o mesmo "ler‑decidir‑pagar" do fechamento, numa conexão e
 * transação próprias. O lock_timeout existe para que a espera pelo lock da
 * primeira transação vire erro em vez de travar o teste — sem ele, num teste
 * de processo único, as duas transações se esperariam para sempre.
 *
 * @return int quantas comissões a rival conseguiu pagar
 */
function rivalClosePeriod(): int
{
    /** @var TestCase $test */
    $test = test();

    $rival = DB::connection('concurrent');
    $rival->statement("SET lock_timeout = '500ms'");

    return $rival->transaction(function () use ($rival, $test): int {
        $ids = $rival->table('commissions')
            ->where('clinic_id', $test->clinic->id)
            ->where('period', $test->period)
            ->where('status', CommissionStatus::Open->value)
            ->lockForUpdate()
            ->pluck('id');

        if ($ids->isEmpty()) {
            return 0;
        }

        return $rival->table('commissions')
            ->whereIn('id', $ids)
            ->update(['status' => CommissionStatus::Paid->value, 'paid_at' => RIVAL_PAID_AT]);
    });
}

/**
 * Faz a rival tentar fechar o mesmo período depois de o fechamento em curso ter
 * lido as comissões abertas e antes de ele gravar — a janela em que um segundo
 * fechamento pagaria o mesmo conjunto de novo.
 *
 * O erro da rival é guardado, e não propagado, porque quem está sob teste é o
 * fechamento em curso: ele tem que terminar normalmente.
 */
function raceOnClose(object $rivalOutcome): void
{
    app()->bind(CommissionRepositoryInterface::class, fn () => new class($rivalOutcome) extends CommissionRepository
    {
        public function __construct(private readonly object $rivalOutcome) {}

        public function closeCommissions(Collection $commissions): void
        {
            try {
                $this->rivalOutcome->paid = rivalClosePeriod();
            } catch (Throwable $e) {
                $this->rivalOutcome->error = $e;
            }

            parent::closeCommissions($commissions);
        }
    });
}

it('impede que dois fechamentos simultâneos paguem o mesmo período duas vezes', function (): void {
    openCommission(50.00);
    openCommission(30.00);

    $rivalOutcome = new stdClass;
    $rivalOutcome->paid = null;
    $rivalOutcome->error = null;

    raceOnClose($rivalOutcome);

    // Resolvido depois do bind: o service recebe o repositório no construtor.
    $result = app(CommissionService::class)->closePeriod($this->clinic->id, $this->period);

    // A rival esbarra no lock da leitura e é recusada pelo banco. Sem o
    // lockForUpdate — ou com ele fora da transação do fechamento — ela passaria
    // direto e pagaria o mesmo conjunto.
    expect($rivalOutcome->error)->toBeInstanceOf(QueryException::class)
        ->and($rivalOutcome->paid)->toBeNull();

    expect($result['total_commissions'])->toBe(2)
        ->and($result['total_amount'])->toBe(80.0);

    $commissions = Commission::withoutGlobalScopes()->where('period', $this->period)->get();

    expect($commissions)->toHaveCount(2)
        ->and($commissions->pluck('status')->unique()->all())->toBe([CommissionStatus::Paid])
        ->and($commissions->filter(
            fn (Commission $c) => $c->paid_at->toDateTimeString() === RIVAL_PAID_AT
        ))->toBeEmpty();
});

it('recusa o segundo fechamento do período já pago sem mexer na data de pagamento', function (): void {
    $this->travelTo('2026-04-03 09:00:00');

    openCommission(50.00);

    $this->service->closePeriod($this->clinic->id, $this->period);

    $pagoEm = Commission::withoutGlobalScopes()->where('period', $this->period)->sole()->paid_at;

    $this->travelTo('2026-04-10 09:00:00');

    expect(fn () => $this->service->closePeriod($this->clinic->id, $this->period))
        ->toThrow(ValidationException::class, 'Não há comissão em aberto neste período.');

    $relida = Commission::withoutGlobalScopes()->where('period', $this->period)->sole();

    expect($relida->status)->toBe(CommissionStatus::Paid)
        ->and($relida->paid_at->equalTo($pagoEm))->toBeTrue();
});

it('não reescreve a data de pagamento de comissão que já constava paga na hora de gravar', function (): void {
    // Defesa em profundidade: mesmo recebendo para pagar uma comissão que já foi
    // paga por outra requisição, a gravação não pode reetiquetar o pagamento.
    $aberta = openCommission(40.00);

    $jaPaga = Commission::factory()->create([
        'clinic_id' => $this->clinic->id,
        'professional_id' => $this->professional->id,
        'amount' => 60.00,
        'period' => $this->period,
        'status' => CommissionStatus::Paid,
        'paid_at' => '2026-04-01 08:00:00',
    ]);

    $this->travelTo('2026-04-20 15:00:00');

    app(CommissionRepositoryInterface::class)->closeCommissions(collect([$aberta, $jaPaga]));

    expect($jaPaga->fresh()->paid_at->toDateTimeString())->toBe('2026-04-01 08:00:00')
        ->and($aberta->fresh()->status)->toBe(CommissionStatus::Paid)
        ->and($aberta->fresh()->paid_at->toDateTimeString())->toBe('2026-04-20 15:00:00');
});
