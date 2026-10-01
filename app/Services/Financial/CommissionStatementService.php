<?php

declare(strict_types=1);

namespace App\Services\Financial;

use App\DTOs\Financial\FinancialExport;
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
use App\Support\RemovedRecordLabel;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CommissionStatementService
{
    private const VIEW = 'pdf.commission-statement';

    private const DATE = 'd/m/Y';

    private const DATE_TIME = 'd/m/Y H:i';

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

        if (! $this->clinicProfile->usesCommission($clinicId)) {
            throw ValidationException::withMessages(['period' => 'Esta clínica não trabalha com comissão.']);
        }

        $scope = $this->commissionService->scopeFor($actor, $professionalId, $period);

        if ($scope->professionalId === null) {
            throw ValidationException::withMessages(['professional_id' => 'Informe o profissional do extrato.']);
        }

        $lines = $this->linesOf($actor, $scope->professionalId, $scope->period);

        if ($lines->isEmpty()) {
            throw ValidationException::withMessages(['period' => 'Não há comissão deste profissional neste período.']);
        }

        $timezone = $this->clinicProfile->timezoneOf($clinicId);
        $totals = $this->commissions->sumAmountsForPeriod($clinicId, $scope->period, $scope->professionalId);
        $professional = $lines->first()->professional;

        $contents = $this->renderer->render(self::VIEW, [
            'clinic' => ['name' => $this->clinics->find($clinicId)?->name],
            'issued_at' => CarbonImmutable::now($timezone)->format(self::DATE_TIME),
            'professional' => ['name' => RemovedRecordLabel::professional($professional)],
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
            filename: 'extrato-comissoes-'.Str::slug((string) $professional?->name)."-{$scope->period}.pdf",
            contents: $contents,
        );
    }

    /**
     * Um professional_id de outra clínica não tem linha pelo isolamento de tenant e cai no período vazio.
     *
     * @return Collection<int, Commission>
     */
    private function linesOf(User $actor, string $professionalId, string $period): Collection
    {
        return $this->commissionService->extractForPeriod($actor, $professionalId, $period)
            ->sortBy(fn (Commission $commission): ?int => $commission->appointment?->starts_at?->getTimestamp())
            ->values();
    }

    /**
     * @return array{date: ?string, procedure: ?string, price: string, agreed_commission: string, amount: string, status: string}
     */
    private function line(Commission $commission, string $timezone): array
    {
        return [
            'date' => $commission->appointment?->starts_at?->copy()->setTimezone($timezone)->format(self::DATE),
            'procedure' => RemovedRecordLabel::procedure($commission->procedure),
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
}
