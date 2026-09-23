<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\ClientNote;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ClientNoteResource extends JsonResource
{
    public function __construct(ClientNote $note, private readonly bool $canEdit)
    {
        parent::__construct($note);
    }

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'content' => $this->content,
            'author' => $this->author === null ? null : [
                'id' => $this->author->id,
                'name' => $this->author->name,
            ],
            'can_edit' => $this->canEdit,
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
