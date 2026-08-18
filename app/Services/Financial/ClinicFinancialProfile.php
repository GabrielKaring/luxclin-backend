<?php

declare(strict_types=1);

namespace App\Services\Financial;

use App\Repositories\Contracts\ClinicRepositoryInterface;
use App\Support\MonthPeriod;

/**
 * O que o financeiro precisa saber da clínica: em que fuso ela vive o mês e se
 * ela remunera por comissão. Resolvedor único de propósito — fuso decidido em
 * dois lugares diferentes é o caminho de volta para resumo e gráfico
 * discordarem sobre a que mês pertence um atendimento noturno.
 *
 * Memoiza por clinic_id: um request lê a mesma clínica mais de uma vez.
 */
class ClinicFinancialProfile
{
    /** @var array<string, array{timezone: string, uses_commission: bool}> */
    private array $resolved = [];

    public function __construct(
        private readonly ClinicRepositoryInterface $clinics,
    ) {}

    public function monthFor(string $clinicId, ?string $period): MonthPeriod
    {
        return MonthPeriod::fromValue($period, $this->timezoneOf($clinicId));
    }

    public function timezoneOf(string $clinicId): string
    {
        return $this->profileOf($clinicId)['timezone'];
    }

    public function usesCommission(string $clinicId): bool
    {
        return $this->profileOf($clinicId)['uses_commission'];
    }

    /**
     * Clínica ausente ou sem fuso cai no fuso da aplicação: relatório de
     * leitura degrada, não estoura.
     *
     * @return array{timezone: string, uses_commission: bool}
     */
    private function profileOf(string $clinicId): array
    {
        return $this->resolved[$clinicId] ??= (function () use ($clinicId): array {
            $clinic = $this->clinics->find($clinicId);

            return [
                'timezone' => $clinic?->timezone ?? config('app.timezone'),
                'uses_commission' => (bool) $clinic?->uses_commission,
            ];
        })();
    }
}
