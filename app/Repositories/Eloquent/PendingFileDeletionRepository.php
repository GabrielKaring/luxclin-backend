<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Models\PendingFileDeletion;
use App\Repositories\Contracts\PendingFileDeletionRepositoryInterface;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

class PendingFileDeletionRepository implements PendingFileDeletionRepositoryInterface
{
    private const INSERT_CHUNK = 500;

    public function add(array $files): void
    {
        $now = now();
        $model = new PendingFileDeletion;

        foreach (array_chunk($files, self::INSERT_CHUNK) as $chunk) {
            PendingFileDeletion::query()->insertOrIgnore(array_map(fn (array $file): array => [
                'id' => $model->newUniqueId(),
                'disk' => $file['disk'],
                'path' => $file['path'],
                'attempts' => 0,
                'last_attempted_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ], $chunk));
        }
    }

    public function nextBatch(int $limit): Collection
    {
        return PendingFileDeletion::query()
            ->orderBy('attempts')
            ->orderBy('created_at')
            ->orderBy('id')
            ->limit($limit)
            ->get();
    }

    public function remove(string $disk, string $path): void
    {
        PendingFileDeletion::query()
            ->where('disk', $disk)
            ->where('path', $path)
            ->delete();
    }

    public function recordFailedAttempt(string $disk, string $path, CarbonInterface $at): void
    {
        PendingFileDeletion::query()
            ->where('disk', $disk)
            ->where('path', $path)
            ->increment('attempts', 1, ['last_attempted_at' => $at]);
    }
}
