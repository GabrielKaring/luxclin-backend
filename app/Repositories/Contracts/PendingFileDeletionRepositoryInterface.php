<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Models\PendingFileDeletion;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

interface PendingFileDeletionRepositoryInterface
{
    /**
     * Arquivo que já está pendente continua com a contagem de tentativas que tinha.
     *
     * @param  list<array{disk: string, path: string}>  $files
     */
    public function add(array $files): void;

    /**
     * As menos tentadas primeiro: arquivo que falha sempre não toma a vez dos outros.
     *
     * @return Collection<int, PendingFileDeletion>
     */
    public function nextBatch(int $limit): Collection;

    public function remove(string $disk, string $path): void;

    public function recordFailedAttempt(string $disk, string $path, CarbonInterface $at): void;
}
