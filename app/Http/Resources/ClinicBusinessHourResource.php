<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\ClinicBusinessHour;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Um dia da grade semanal de funcionamento.
 *
 * @mixin ClinicBusinessHour
 */
class ClinicBusinessHourResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'weekday' => $this->weekday->value,
            'is_open' => $this->is_open,
            'opening_time' => $this->time($this->opening_time),
            'closing_time' => $this->time($this->closing_time),
        ];
    }

    /**
     * Horário em `H:i`, como o formulário o edita — dia não atendido não tem
     * janela e devolve nulo.
     */
    private function time(?string $value): ?string
    {
        return $value === null ? null : substr($value, 0, 5);
    }
}
