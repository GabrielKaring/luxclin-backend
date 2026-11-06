<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Repositories\Contracts\FailedJobRepositoryInterface;
use Illuminate\Support\Facades\DB;

class FailedJobRepository implements FailedJobRepositoryInterface
{
    private const TABLE = 'failed_jobs';

    public function exceptions(): iterable
    {
        foreach (DB::table(self::TABLE)->select(['id', 'exception'])->lazyById() as $row) {
            yield (int) $row->id => (string) $row->exception;
        }
    }

    public function updateException(int $id, string $exception): void
    {
        DB::table(self::TABLE)->where('id', $id)->update(['exception' => $exception]);
    }
}
