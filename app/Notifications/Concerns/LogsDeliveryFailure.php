<?php

declare(strict_types=1);

namespace App\Notifications\Concerns;

use Illuminate\Support\Facades\Log;
use Throwable;

trait LogsDeliveryFailure
{
    public function failed(Throwable $e): void
    {
        Log::error('Falha ao entregar e-mail transacional.', [
            'notification' => static::class,
            'exception' => $e,
            ...$this->deliveryContext(),
        ]);
    }

    /**
     * @return array<string, string>
     */
    abstract protected function deliveryContext(): array;
}
