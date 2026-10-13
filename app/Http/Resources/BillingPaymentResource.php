<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class BillingPaymentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'paid_at' => $this->paid_at->toISOString(),
            'amount_cents' => $this->amount_cents,
            'method' => $this->method?->value,
            'receipt_url' => $this->receipt_url,
            'reversal' => $this->reversal?->value,
        ];
    }
}
