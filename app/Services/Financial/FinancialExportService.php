<?php

declare(strict_types=1);

namespace App\Services\Financial;

use App\DTOs\Financial\FinancialExport;
use App\DTOs\Financial\FinancialScope;
use App\Enums\CommissionType;
use App\Models\Commission;
use App\Models\Procedure;
use App\Models\User;
use App\Repositories\Contracts\UserRepositoryInterface;
use App\Services\Clinic\ClinicProfile;
use App\Support\CsvDocument;
use App\Support\CsvValue;
use Carbon\CarbonImmutable;

/**
 * Exportação do relatório financeiro do período em planilha.
 *
 * Nenhum número nasce aqui: resumo, extrato e as duas leituras analíticas vêm
 * dos mesmos serviços que alimentam o painel. Recalcular por conta própria é o
 * caminho para o arquivo do contador discordar da tela do gestor.
 */
class FinancialExportService
{
    private const REMOVED_FROM_CATALOG = 'excluído do catálogo';

    public function __construct(
        private readonly CommissionService $commissions,
        private readonly FinancialReportService $reports,
        private readonly ClinicProfile $clinic,
        private readonly UserRepositoryInterface $users,
    ) {}

    public function exportPeriod(User $actor, ?string $professionalId = null, ?string $period = null): FinancialExport
    {
        $clinicId = $actor->clinic_id;
        $scope = $this->commissions->scopeFor($actor, $professionalId, $period);
        $month = $this->clinic->monthFor($clinicId, $scope->period);

        $procedures = $this->reports->getRevenueByProcedure($clinicId, $scope->period, $scope->professionalId);
        $hasMovement = $this->appointmentsIn($procedures) > 0;

        $document = new CsvDocument;

        $this->writeSummary($document, $clinicId, $scope->period, $scope->professionalId, $hasMovement);
        $this->writeCommissions($document, $actor, $scope, $month->timezone);
        $this->writeDailyRevenue($document, $clinicId, $scope->period, $scope->professionalId, $hasMovement);
        $this->writeProcedureRevenue($document, $procedures);

        return new FinancialExport(
            filename: "relatorio-financeiro-{$scope->period}.csv",
            contents: $document->render(),
        );
    }

    private function writeSummary(CsvDocument $document, string $clinicId, string $period, ?string $professionalId, bool $hasMovement): void
    {
        $summary = $this->commissions->getSummary($clinicId, $period, $professionalId);

        $document
            ->row(['Relatório financeiro'])
            ->row(['Competência', $this->competence($period)])
            ->row(['Profissional', $this->professionalLabel($clinicId, $professionalId)]);

        if (! $hasMovement) {
            $document->row(['Observação', 'Nenhum atendimento concluído neste período.']);
        }

        $document
            ->blankRow()
            ->row(['Faturamento bruto', CsvValue::money($summary['gross_revenue'])])
            ->row(['Comissões do período', CsvValue::money($summary['total_commissions'])])
            ->row(['Comissões pagas', CsvValue::money($summary['paid_commissions'])])
            ->row(['Comissões em aberto', CsvValue::money($summary['open_commissions'])])
            ->row(['Resultado líquido', CsvValue::money($summary['net_profit'])]);
    }

    private function writeCommissions(CsvDocument $document, User $actor, FinancialScope $scope, string $timezone): void
    {
        $document
            ->blankRow()
            ->row(['Extrato de comissões'])
            ->row(['Data', 'Procedimento', 'Profissional', 'Valor cobrado', 'Comissão combinada', 'Valor creditado']);

        foreach ($this->commissions->extractForPeriod($actor, $scope->professionalId, $scope->period) as $commission) {
            $document->row([
                $this->appointmentDate($commission, $timezone),
                $this->procedureName($commission->procedure),
                $this->professionalName($commission->professional),
                CsvValue::money((float) $commission->price),
                $this->agreedCommission($commission),
                CsvValue::money((float) $commission->amount),
            ]);
        }
    }

    private function writeDailyRevenue(CsvDocument $document, string $clinicId, string $period, ?string $professionalId, bool $hasMovement): void
    {
        $document
            ->blankRow()
            ->row(['Faturamento por dia'])
            ->row(['Data', 'Faturamento']);

        if (! $hasMovement) {
            return;
        }

        foreach ($this->reports->getDailyRevenue($clinicId, $period, $professionalId) as $day) {
            $document->row([
                CsvValue::date(CarbonImmutable::createFromFormat('!Y-m-d', $day['date'])),
                CsvValue::money($day['revenue']),
            ]);
        }
    }

    /**
     * @param  list<array{procedure_id: string, name: string, is_deleted: bool, revenue: float, appointments_count: int}>  $procedures
     */
    private function writeProcedureRevenue(CsvDocument $document, array $procedures): void
    {
        $document
            ->blankRow()
            ->row(['Faturamento por procedimento'])
            ->row(['Procedimento', 'Faturamento', 'Atendimentos']);

        foreach ($procedures as $procedure) {
            $document->row([
                $this->label($procedure['name'], $procedure['is_deleted'], self::REMOVED_FROM_CATALOG),
                CsvValue::money($procedure['revenue']),
                $procedure['appointments_count'],
            ]);
        }
    }

    /**
     * A comissão combinada é percentual ou valor fixo — o mesmo que a coluna da
     * tela mostra, e não o valor já creditado.
     */
    private function agreedCommission(Commission $commission): CsvValue
    {
        $value = (float) $commission->commission_value;

        return match ($commission->commission_type) {
            CommissionType::Percentage => CsvValue::percent($value),
            CommissionType::Fixed => CsvValue::money($value),
        };
    }

    /** A data do atendimento é a do calendário da clínica, não a do relógio UTC. */
    private function appointmentDate(Commission $commission, string $timezone): ?CsvValue
    {
        $startsAt = $commission->appointment?->starts_at;

        return $startsAt === null
            ? null
            : CsvValue::date($startsAt->setTimezone($timezone));
    }

    private function procedureName(?Procedure $procedure): string
    {
        return $this->label($procedure?->name, (bool) $procedure?->trashed(), self::REMOVED_FROM_CATALOG);
    }

    private function professionalName(?User $professional): string
    {
        return $this->label($professional?->name, (bool) $professional?->trashed(), 'desligado');
    }

    /**
     * Registro removido continua no relatório para o total fechar, e o arquivo
     * diz que ele foi removido em vez de mostrar a célula vazia — o contador
     * precisa entender por que a linha existe sem o nome no catálogo atual.
     */
    private function label(?string $name, bool $isDeleted, string $mark): string
    {
        if ($name === null) {
            return '';
        }

        return $isDeleted ? "{$name} ({$mark})" : $name;
    }

    /**
     * Sem o profissional no cabeçalho, arquivo filtrado de período vazio fica
     * indistinguível do arquivo da clínica inteira.
     *
     * A busca é confinada à clínica do ator: sem isso, o uuid de alguém de outra
     * clínica devolveria o nome dela no cabeçalho, ainda que o extrato viesse
     * vazio pelo isolamento das comissões.
     */
    private function professionalLabel(string $clinicId, ?string $professionalId): string
    {
        if ($professionalId === null) {
            return 'Todos';
        }

        if (! $this->users->existsInClinic($professionalId, $clinicId)) {
            return 'Profissional não encontrado';
        }

        return $this->users->find($professionalId)?->name ?? 'Profissional não encontrado';
    }

    /**
     * Movimento é atendimento concluído, não faturamento: procedimento gratuito
     * soma zero e ainda assim é movimento.
     *
     * @param  list<array{appointments_count: int}>  $procedures
     */
    private function appointmentsIn(array $procedures): int
    {
        $total = 0;

        foreach ($procedures as $procedure) {
            $total += $procedure['appointments_count'];
        }

        return $total;
    }

    private function competence(string $period): string
    {
        return CarbonImmutable::createFromFormat('!Y-m', $period)->format('m/Y');
    }
}
