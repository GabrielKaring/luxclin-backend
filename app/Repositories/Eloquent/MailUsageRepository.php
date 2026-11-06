<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Repositories\Contracts\MailUsageRepositoryInterface;
use Illuminate\Support\Facades\DB;

class MailUsageRepository implements MailUsageRepositoryInterface
{
    private const TABLE = 'mail_daily_usage';

    public function increment(string $day): void
    {
        DB::table(self::TABLE)->upsert(
            [['day' => $day, 'sent' => 1]],
            ['day'],
            ['sent' => DB::raw(self::TABLE.'.sent + 1')],
        );
    }

    public function sentOn(string $day): int
    {
        return (int) DB::table(self::TABLE)->where('day', $day)->value('sent');
    }

    public function sentBetween(string $firstDay, string $lastDay): int
    {
        return (int) DB::table(self::TABLE)->whereBetween('day', [$firstDay, $lastDay])->sum('sent');
    }
}
