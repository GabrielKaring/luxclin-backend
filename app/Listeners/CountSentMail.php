<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Services\Mail\MailUsageCounter;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\Log;
use Throwable;

class CountSentMail
{
    public function __construct(private readonly MailUsageCounter $counter) {}

    public function handle(MessageSent $event): void
    {
        try {
            $this->counter->record();
        } catch (Throwable $e) {
            Log::error('Falha ao contar um e-mail enviado.', [
                'exception' => $e,
            ]);
        }
    }
}
