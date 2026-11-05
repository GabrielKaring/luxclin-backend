<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

interface FailedJobRepositoryInterface
{
    /**
     * @return iterable<int, string>
     */
    public function exceptions(): iterable;

    public function updateException(int $id, string $exception): void;
}
