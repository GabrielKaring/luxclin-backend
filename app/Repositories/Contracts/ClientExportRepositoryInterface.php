<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Models\ClientExport;
use Carbon\CarbonInterface;
use Illuminate\Support\LazyCollection;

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
     * Pedidos de todas as clínicas com o prazo vencido que ainda não foram marcados como expirados.
     *
     * @return LazyCollection<int, ClientExport>
     */
    public function dueForExpiry(CarbonInterface $now): LazyCollection;

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(ClientExport $export, array $data): ClientExport;
}
