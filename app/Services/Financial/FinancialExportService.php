<?php

declare(strict_types=1);

namespace App\Services\Financial;

use App\DTOs\Financial\FinancialExport;
use App\DTOs\Financial\FinancialReport;
use App\DTOs\Financial\FinancialScope;
use App\Enums\CommissionType;
use App\Enums\ExportFormat;
use App\Models\Appointment;
use App\Models\Commission;
use App\Models\User;
use App\Repositories\Contracts\AppointmentRepositoryInterface;
use App\Repositories\Contracts\ClinicRepositoryInterface;
use App\Repositories\Contracts\UserRepositoryInterface;
use App\Services\Clinic\ClinicProfile;
use App\Services\Pdf\Contracts\PdfRendererInterface;
use App\Support\CsvDocument;
use App\Support\CsvValue;
use App\Support\Money;
use App\Support\Percent;
use App\Support\RemovedRecordLabel;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Validation\ValidationException;

/**
 * Exportação do relatório financeiro do período, em CSV ou em PDF.
 *
 * Resumo, extrato e as duas leituras analíticas vêm dos mesmos serviços do painel; a lista de
 * atendimentos vem do repositório, na mesma janela que o faturamento bruto soma.
 */
class FinancialExportService
{
    private const VIEW = 'pdf.financial-report';

    private const DATE = 'd/m/Y';

    private const DATE_TIME = 'd/m/Y H:i';

    private const NO_MOVEMENT = 'Nenhum atendimento concluído neste período.';

    public function __construct(
        private readonly CommissionService $commissions,
        private readonly FinancialReportService $reports,
        private readonly ClinicProfile $clinic,
        private readonly UserRepositoryInterface $users,
        private readonly AppointmentRepositoryInterface $appointments,
        private readonly ClinicRepositoryInterface $clinics,
        private readonly PdfRendererInterface $renderer,
    ) {}

    public function exportPeriod(User $actor, ?string $professionalId = null, ?string $period = null, ExportFormat $format = ExportFormat::Csv): FinancialExport
    {
        $clinicId = $actor->clinic_id;

        if ($format === ExportFormat::Pdf && $this->clinic->usesCommission($clinicId)) {
            throw ValidationException::withMessages(['format' => 'O relatório em PDF está disponível apenas para clínica que não trabalha com comissão.']);
        }

        $scope = $this->commissions->scopeFor($actor, $professionalId, $period);
        $report = $this->reportFor($actor, $scope);

        return new FinancialExport(
            filename: "relatorio-financeiro-{$scope->period}.{$format->value}",
            contents: match ($format) {
                ExportFormat::Csv => $this->csv($report),
                ExportFormat::Pdf => $this->pdf($report, $clinicId),
            },
        );
    }

    private function reportFor(User $actor, FinancialScope $scope): FinancialReport
    {
        $clinicId = $actor->clinic_id;
        $month = $this->clinic->monthFor($clinicId, $scope->period);
        $procedures = $this->reports->getRevenueByProcedure($clinicId, $scope->period, $scope->professionalId);
        $hasMovement = $this->appointmentsIn($procedures) > 0;
        $tracksCommission = $this->commissions->tracksCommissionIn($clinicId, $scope->period);

        $commissions = $tracksCommission
            ? $this->commissions->extractForPeriod($actor, $scope->professionalId, $scope->period)
                ->map(fn (Commission $commission): array => [
                    'date' => $this->localDate($commission->appointment?->starts_at, $month->timezone),
                    'procedure' => RemovedRecordLabel::procedure($commission->procedure),
                    'professional' => RemovedRecordLabel::professional($commission->professional),
                    'price' => (float) $commission->price,
                    'commission_type' => $commission->commission_type,
                    'commission_value' => (float) $commission->commission_value,
                    'amount' => (float) $commission->amount,
                ])
                ->values()
                ->all()
            : [];

        $appointments = $tracksCommission
            ? []
            : $this->appointments->completedBetween($clinicId, $month->start, $month->end(), $scope->professionalId)
                ->map(fn (Appointment $appointment): array => [
                    'date' => $this->localDate($appointment->starts_at, $month->timezone),
                    'procedure' => RemovedRecordLabel::procedure($appointment->procedure),
                    'professional' => RemovedRecordLabel::professional($appointment->professional),
                    'price' => (float) $appointment->price,
                ])
                ->values()
                ->all();

        $dailyRevenue = $hasMovement
            ? array_map(
                fn (array $day): array => [
                    'date' => CarbonImmutable::createFromFormat('!Y-m-d', $day['date']),
                    'revenue' => $day['revenue'],
                ],
                $this->reports->getDailyRevenue($clinicId, $scope->period, $scope->professionalId),
            )
            : [];

        return new FinancialReport(
            month: $month,
            professional: $this->professionalLabel($clinicId, $scope->professionalId),
            hasMovement: $hasMovement,
            tracksCommission: $tracksCommission,
            summary: $this->commissions->getSummary($clinicId, $scope->period, $scope->professionalId),
            commissions: $commissions,
            appointments: $appointments,
            dailyRevenue: $dailyRevenue,
            procedures: array_map(
                fn (array $procedure): array => [
                    'name' => RemovedRecordLabel::of($procedure['name'], $procedure['is_deleted'], RemovedRecordLabel::REMOVED_FROM_CATALOG),
                    'revenue' => $procedure['revenue'],
                    'appointments_count' => $procedure['appointments_count'],
                ],
                $procedures,
            ),
        );
    }

    private function csv(FinancialReport $report): string
    {
        $document = new CsvDocument;

        $this->writeSummary($document, $report);

        if ($report->tracksCommission) {
            $this->writeCommissions($document, $report);
        } else {
            $this->writeAppointments($document, $report);
        }

        $this->writeDailyRevenue($document, $report);
        $this->writeProcedureRevenue($document, $report);

        return $document->render();
    }

    private function pdf(FinancialReport $report, string $clinicId): string
    {
        return $this->renderer->render(self::VIEW, [
            'clinic' => ['name' => $this->clinics->find($clinicId)?->name],
            'issued_at' => CarbonImmutable::now($report->month->timezone)->format(self::DATE_TIME),
            'period' => $report->month->competence(),
            'professional' => $report->professional,
            'notice' => $report->hasMovement ? null : self::NO_MOVEMENT,
            'tracks_commission' => $report->tracksCommission,
            'summary' => [
                'gross_revenue' => Money::brl($report->summary['gross_revenue']),
                'total_commissions' => Money::brl($report->summary['total_commissions']),
                'paid_commissions' => Money::brl($report->summary['paid_commissions']),
                'open_commissions' => Money::brl($report->summary['open_commissions']),
                'net_profit' => Money::brl($report->summary['net_profit']),
            ],
            'commissions' => array_map(
                fn (array $commission): array => [
                    'date' => $commission['date']?->format(self::DATE),
                    'procedure' => $commission['procedure'],
                    'professional' => $commission['professional'],
                    'price' => Money::brl($commission['price']),
                    'agreed_commission' => $this->agreedCommission($commission, Percent::format(...), Money::brl(...)),
                    'amount' => Money::brl($commission['amount']),
                ],
                $report->commissions,
            ),
            'appointments' => array_map(
                fn (array $appointment): array => [
                    'date' => $appointment['date']?->format(self::DATE),
                    'procedure' => $appointment['procedure'],
                    'professional' => $appointment['professional'],
                    'price' => Money::brl($appointment['price']),
                ],
                $report->appointments,
            ),
            'daily_revenue' => array_map(
                fn (array $day): array => [
                    'date' => $day['date']->format(self::DATE),
                    'revenue' => Money::brl($day['revenue']),
                ],
                $report->dailyRevenue,
            ),
            'procedures' => array_map(
                fn (array $procedure): array => [
                    'name' => $procedure['name'],
                    'revenue' => Money::brl($procedure['revenue']),
                    'appointments_count' => $procedure['appointments_count'],
                ],
                $report->procedures,
            ),
        ]);
    }

    private function writeSummary(CsvDocument $document, FinancialReport $report): void
    {
        $summary = $report->summary;

        $document
            ->row(['Relatório financeiro'])
            ->row(['Competência', $report->month->competence()])
            ->row(['Profissional', $report->professional]);

        if (! $report->hasMovement) {
            $document->row(['Observação', self::NO_MOVEMENT]);
        }

        $document
            ->blankRow()
            ->row(['Faturamento bruto', CsvValue::money($summary['gross_revenue'])]);

        if ($report->tracksCommission) {
            $document
                ->row(['Comissões do período', CsvValue::money($summary['total_commissions'])])
                ->row(['Comissões pagas', CsvValue::money($summary['paid_commissions'])])
                ->row(['Comissões em aberto', CsvValue::money($summary['open_commissions'])]);
        }

        $document->row(['Resultado líquido', CsvValue::money($summary['net_profit'])]);
    }

    private function writeCommissions(CsvDocument $document, FinancialReport $report): void
    {
        $document
            ->blankRow()
            ->row(['Extrato de comissões'])
            ->row(['Data', 'Procedimento', 'Profissional', 'Valor cobrado', 'Comissão combinada', 'Valor creditado']);

        foreach ($report->commissions as $commission) {
            $document->row([
                $this->csvDate($commission['date']),
                $commission['procedure'] ?? '',
                $commission['professional'] ?? '',
                CsvValue::money($commission['price']),
                $this->agreedCommission($commission, CsvValue::percent(...), CsvValue::money(...)),
                CsvValue::money($commission['amount']),
            ]);
        }
    }

    private function writeAppointments(CsvDocument $document, FinancialReport $report): void
    {
        $document
            ->blankRow()
            ->row(['Atendimentos do período'])
            ->row(['Data', 'Procedimento', 'Profissional', 'Valor cobrado']);

        foreach ($report->appointments as $appointment) {
            $document->row([
                $this->csvDate($appointment['date']),
                $appointment['procedure'] ?? '',
                $appointment['professional'] ?? '',
                CsvValue::money($appointment['price']),
            ]);
        }
    }

    private function writeDailyRevenue(CsvDocument $document, FinancialReport $report): void
    {
        $document
            ->blankRow()
            ->row(['Faturamento por dia'])
            ->row(['Data', 'Faturamento']);

        foreach ($report->dailyRevenue as $day) {
            $document->row([
                CsvValue::date($day['date']),
                CsvValue::money($day['revenue']),
            ]);
        }
    }

    private function writeProcedureRevenue(CsvDocument $document, FinancialReport $report): void
    {
        $document
            ->blankRow()
            ->row(['Faturamento por procedimento'])
            ->row(['Procedimento', 'Faturamento', 'Atendimentos']);

        foreach ($report->procedures as $procedure) {
            $document->row([
                $procedure['name'] ?? '',
                CsvValue::money($procedure['revenue']),
                $procedure['appointments_count'],
            ]);
        }
    }

    /**
     * O mesmo que a coluna da tela mostra, e não o valor já creditado.
     *
     * @template T
     *
     * @param  array{commission_type: CommissionType, commission_value: float}  $commission
     * @param  callable(float): T  $percent
     * @param  callable(float): T  $money
     * @return T
     */
    private function agreedCommission(array $commission, callable $percent, callable $money): mixed
    {
        return $commission['commission_type']->present($commission['commission_value'], $percent, $money);
    }

    /** A data do atendimento é a do calendário da clínica, não a do relógio UTC. */
    private function localDate(?CarbonInterface $startsAt, string $timezone): ?CarbonImmutable
    {
        return $startsAt === null
            ? null
            : CarbonImmutable::instance($startsAt)->setTimezone($timezone);
    }

    private function csvDate(?CarbonImmutable $date): ?CsvValue
    {
        return $date === null ? null : CsvValue::date($date);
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
}
