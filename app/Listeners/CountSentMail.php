<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Services\Mail\MailUsageCounter;
use Illuminate\Mail\Events\MessageSent;

class CountSentMail
{
    public function __construct(private readonly MailUsageCounter $counter) {}

    public function handle(MessageSent $event): void
    {
        $this->counter->record();
    }
}
