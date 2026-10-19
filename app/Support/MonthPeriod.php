<?php

declare(strict_types=1);

namespace App\Support;

use Carbon\CarbonImmutable;

/**
 * Competência mensal do módulo financeiro (YYYY-MM), no fuso da clínica.
 *
 * O mês é o do calendário de quem opera a clínica, não o do relógio do
 * servidor: `starts_at` é gravado em UTC, então maio de uma clínica em
 * America/Sao_Paulo começa às 03:00 UTC do dia 1º.
 */
final readonly class MonthPeriod
{
    private function __construct(
        public string $value,
        public string $timezone,
        public CarbonImmutable $start,
    ) {}

    public static function fromValue(?string $period, string $timezone): self
    {
        $value = $period ?? CarbonImmutable::now($timezone)->format('Y-m');

        $start = CarbonImmutable::createFromFormat('!Y-m', $value, $timezone);

        return new self($value, $timezone, $start->utc());
    }

    public function competence(): string
    {
        return $this->local()->format('m/Y');
    }

    public function end(): CarbonImmutable
    {
        return $this->local()->addMonth()->utc();
    }

    public function previous(): self
    {
        return self::fromValue($this->local()->subMonthNoOverflow()->format('Y-m'), $this->timezone);
    }

    public function endOfDay(int $day): CarbonImmutable
    {
        $local = $this->local();

        return $local->addDays(min($day, $local->daysInMonth))->utc();
    }

    /**
     * Todos os dias do mês em Y-m-d, inclusive os sem movimento — é o eixo
     * completo que o gráfico diário preenche com zero.
     *
     * @return list<string>
     */
    public function days(): array
    {
        $local = $this->local();

        return array_map(
            fn (int $day): string => $local->addDays($day - 1)->format('Y-m-d'),
            range(1, $local->daysInMonth),
        );
    }

    private function local(): CarbonImmutable
    {
        return $this->start->setTimezone($this->timezone);
    }
}
