<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\DTOs\Client\ClientSummaryData;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ClientSummaryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        /** @var ClientSummaryData $data */
        $data = $this->resource;

        return [
            'completed_sessions' => $data->completedSessions,
            'first_visit' => $data->firstVisit?->toISOString(),
            'last_visit' => $data->lastVisit?->toISOString(),
            'next_appointment' => $data->nextAppointment?->toISOString(),
            'total_investment' => $data->totalInvestment,
        ];
    }
}
