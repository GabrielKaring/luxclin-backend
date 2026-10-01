<?php

declare(strict_types=1);

namespace App\Services\Financial;

use App\DTOs\Financial\FinancialExport;
use App\DTOs\Financial\FinancialScope;
use App\Enums\CommissionStatus;
use App\Enums\CommissionType;
use App\Models\Commission;
use App\Models\User;
use App\Repositories\Contracts\ClinicRepositoryInterface;
use App\Repositories\Contracts\CommissionRepositoryInterface;
use App\Services\Clinic\ClinicProfile;
use App\Services\Pdf\Contracts\PdfRendererInterface;
use App\Support\Money;
use App\Support\Percent;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class CommissionStatementService
{
    private const VIEW = 'pdf.commission-statement';

    private const DATE = 'd/m/Y';

    private const DATE_TIME = 'd/m/Y H:i';

    private const ALL_PROFESSIONALS = 'Todos os profissionais';

    private const UNKNOWN_PROFESSIONAL = 'Profissional não encontrado';

    public function __construct(
        private readonly CommissionService $commissionService,
        private readonly CommissionRepositoryInterface $commissions,
        private readonly ClinicRepositoryInterface $clinics,
        private readonly ClinicProfile $clinicProfile,
        private readonly PdfRendererInterface $renderer,
    ) {}

    public function export(User $actor, ?string $professionalId = null, ?string $period = null): FinancialExport
    {
        $clinicId = $actor->clinic_id;
        $scope = $this->commissionService->scopeFor($actor, $professionalId, $period);
        $timezone = $this->clinicProfile->timezoneOf($clinicId);
        $lines = $this->commissionService->extractForPeriod($actor, $scope->professionalId, $scope->period);
        $totals = $this->commissions->sumAmountsForPeriod($clinicId, $scope->period, $scope->professionalId);
        $professional = $this->professionalName($actor, $scope, $lines);

        $contents = $this->renderer->render(self::VIEW, [
            'clinic' => ['name' => $this->clinics->find($clinicId)?->name],
            'issued_at' => CarbonImmutable::now($timezone)->format(self::DATE_TIME),
            'professional' => ['name' => $professional],
            'period' => CarbonImmutable::createFromFormat('!Y-m', $scope->period)->format('m/Y'),
            'commissions' => $lines
                ->map(fn (Commission $commission): array => $this->line($commission, $timezone))
                ->all(),
            'totals' => [
                'total' => Money::brl($totals['total']),
                'paid' => Money::brl($totals['paid']),
                'open' => Money::brl($totals['open']),
            ],
        ]);

        return new FinancialExport(
            filename: 'extrato-comissoes-'.Str::slug($professional)."-{$scope->period}.pdf",
            contents: $contents,
        );
    }

    /**
     * @return array{date: ?string, procedure: ?string, price: string, agreed_commission: string, amount: string, status: string}
     */
    private function line(Commission $commission, string $timezone): array
    {
        return [
            'date' => $commission->appointment?->starts_at?->copy()->setTimezone($timezone)->format(self::DATE),
            'procedure' => $commission->procedure?->name,
            'price' => Money::brl((float) $commission->price),
            'agreed_commission' => $this->agreedCommission($commission),
            'amount' => Money::brl((float) $commission->amount),
            'status' => $this->status($commission, $timezone),
        ];
    }

    private function agreedCommission(Commission $commission): string
    {
        $value = (float) $commission->commission_value;

        return match ($commission->commission_type) {
            CommissionType::Percentage => Percent::format($value),
            CommissionType::Fixed => Money::brl($value),
        };
    }

    private function status(Commission $commission, string $timezone): string
    {
        return match ($commission->status) {
            CommissionStatus::Open => 'Em aberto',
            CommissionStatus::Paid => $commission->paid_at === null
                ? 'Pago'
                : 'Pago em '.$commission->paid_at->copy()->setTimezone($timezone)->format(self::DATE),
        };
    }

    /**
     * O nome vem das próprias comissões, que já passaram pelo isolamento de
     * tenant e trazem o profissional desligado: um professional_id de outra
     * clínica não tem linha, e o nome dele nunca chega ao documento.
     *
     * @param  Collection<int, Commission>  $lines
     */
    private function professionalName(User $actor, FinancialScope $scope, Collection $lines): string
    {
        if ($scope->professionalId === null) {
            return self::ALL_PROFESSIONALS;
        }

        return $lines->first()?->professional?->name
            ?? ($scope->professionalId === $actor->id ? $actor->name : self::UNKNOWN_PROFESSIONAL);
    }
}
