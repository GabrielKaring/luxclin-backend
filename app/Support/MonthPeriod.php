<?php

declare(strict_types=1);

namespace App\Support;

use Carbon\CarbonImmutable;

final readonly class MonthPeriod
{
    private function __construct(
        public string $value,
        public CarbonImmutable $start,
    ) {}

    public static function fromValue(?string $period): self
    {
        $value = $period ?? now()->format('Y-m');

        return new self($value, CarbonImmutable::createFromFormat('!Y-m', $value));
    }

    public function end(): CarbonImmutable
    {
        return $this->start->addMonth();
    }

    /**
     * Todos os dias do mês em Y-m-d, inclusive os sem movimento — é o eixo
     * completo que o gráfico diário preenche com zero.
     *
     * @return list<string>
     */
    public function days(): array
    {
        return array_map(
            fn (int $day): string => $this->start->addDays($day - 1)->format('Y-m-d'),
            range(1, $this->start->daysInMonth),
        );
    }
}
