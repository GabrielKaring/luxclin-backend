<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Models\ClientImport;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;

interface ClientImportRepositoryInterface
{
    /**
     * @param  array<string, mixed>  $data
     *
     * @throws UniqueConstraintViolationException
     */
    public function create(string $id, array $data): ClientImport;

    public function findInClinic(string $clinicId, string $id, bool $lock = false): ?ClientImport;

    public function findRequestedBy(string $requesterId, string $id): ?ClientImport;

    public function latestRequestedBy(string $requesterId, CarbonInterface $now): ?ClientImport;

    public function hasActiveInClinic(string $clinicId): bool;

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(ClientImport $import, array $data): ClientImport;
}
