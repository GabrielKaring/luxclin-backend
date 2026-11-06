<?php

declare(strict_types=1);

namespace App\Services\Mail;

class ReminderBudget
{
    public function __construct(private readonly MailUsageCounter $counter) {}

    public function allowsAnother(): bool
    {
        return $this->counter->sentToday() < config('mail.reminder_budget.daily_limit')
            && $this->counter->sentThisMonth() < config('mail.reminder_budget.monthly_limit');
    }
}
