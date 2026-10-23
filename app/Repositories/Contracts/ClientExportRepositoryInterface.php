<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Models\ClientExport;

interface ClientExportRepositoryInterface
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): ClientExport;

    public function findInClinic(string $clinicId, string $id): ?ClientExport;

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(ClientExport $export, array $data): ClientExport;
}
