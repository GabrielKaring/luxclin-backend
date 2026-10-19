<?php

declare(strict_types=1);

namespace App\Support;

use Carbon\CarbonImmutable;

/**
 * Um dia do calendário da clínica, com os limites já em UTC.
 *
 * Mesmo motivo do MonthPeriod: `starts_at` é gravado em UTC, então o "hoje" de
 * uma clínica em America/Sao_Paulo começa às 03:00 UTC. Contar o dia no relógio
 * do servidor faria o painel e o financeiro discordarem sobre a que dia
 * pertence um atendimento noturno.
 */
final readonly class DayPeriod
{
    private function __construct(
        public string $value,
        public string $timezone,
        public CarbonImmutable $start,
    ) {}

    public static function on(string $date, string $timezone): self
    {
        $local = CarbonImmutable::parse($date, $timezone)->startOfDay();

        return new self($local->format('Y-m-d'), $timezone, $local->utc());
    }

    public static function today(string $timezone): self
    {
        return self::on(CarbonImmutable::now($timezone)->format('Y-m-d'), $timezone);
    }

    public function end(): CarbonImmutable
    {
        return $this->local()->addDay()->utc();
    }

    public function previous(): self
    {
        return self::on($this->local()->subDay()->format('Y-m-d'), $this->timezone);
    }

    public function dayOfMonth(): int
    {
        return $this->local()->day;
    }

    private function local(): CarbonImmutable
    {
        return $this->start->setTimezone($this->timezone);
    }
}
