<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\DTOs\Client\ClientListItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ClientListItemResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        /** @var ClientListItem $item */
        $item = $this->resource;
        $entry = $item->entry;

        return [
            ...(new ClientResource($entry->client))->toArray($request),
            'completed_sessions' => $entry->completedSessions,
            'last_visit' => $entry->lastVisit?->toISOString(),
            'is_new' => $item->isNew,
        ];
    }
}
