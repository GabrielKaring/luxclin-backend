<?php

declare(strict_types=1);

namespace App\Services\Clinic;

use App\Repositories\Contracts\ClinicRepositoryInterface;
use App\Support\MonthPeriod;

/**
 * O que o resto da aplicação precisa saber da clínica para ler dados dela: em
 * que fuso ela vive o dia e o mês, e se ela remunera por comissão.
 *
 * Resolvedor único de propósito. Fuso decidido em dois lugares diferentes é o
 * caminho de volta para resumo, gráfico e painel discordarem sobre a que dia ou
 * mês pertence um atendimento noturno.
 *
 * Memoiza por clinic_id: um request lê a mesma clínica mais de uma vez.
 */
class ClinicProfile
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
