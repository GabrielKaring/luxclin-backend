<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

interface MailUsageRepositoryInterface
{
    public function increment(string $day): void;

    public function sentOn(string $day): int;

    public function sentBetween(string $firstDay, string $lastDay): int;
}
