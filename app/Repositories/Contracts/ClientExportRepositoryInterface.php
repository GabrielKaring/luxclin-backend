<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Models\ClientExport;
use Carbon\CarbonInterface;

interface ClientExportRepositoryInterface
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): ClientExport;

    public function findInClinic(string $clinicId, string $id): ?ClientExport;

    public function findRequestedBy(string $requesterId, string $id): ?ClientExport;

    public function latestRequestedBy(string $requesterId, CarbonInterface $since): ?ClientExport;

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(ClientExport $export, array $data): ClientExport;
}
