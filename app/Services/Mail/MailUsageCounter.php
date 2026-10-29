<?php

declare(strict_types=1);

namespace App\Services\Mail;

use App\Repositories\Contracts\MailUsageRepositoryInterface;
use Carbon\CarbonImmutable;

class MailUsageCounter
{
    private const TIMEZONE = 'America/Sao_Paulo';

    public function __construct(private readonly MailUsageRepositoryInterface $usage) {}

    public function record(): void
    {
        $this->usage->increment($this->today()->toDateString());
    }

    public function sentToday(): int
    {
        return $this->usage->sentOn($this->today()->toDateString());
    }

    public function sentThisMonth(): int
    {
        $today = $this->today();

        return $this->usage->sentBetween($today->startOfMonth()->toDateString(), $today->endOfMonth()->toDateString());
    }

    private function today(): CarbonImmutable
    {
        return CarbonImmutable::now(self::TIMEZONE);
    }
}
