<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Models\Clinic;

interface ClinicRepositoryInterface
{
    public function find(string $id): ?Clinic;

    /**
     * Indica se a clínica existe e não foi removida. Diferente dos demais
     * recursos, não há tenant a escopar: a clínica é o próprio tenant.
     */
    public function exists(string $id): bool;

    public function findByDocument(string $document): ?Clinic;

    public function findByDocumentForUpdate(string $document): ?Clinic;

    /**
     * @return list<string>
     */
    public function activeIds(): array;

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): Clinic;

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(Clinic $clinic, array $data): Clinic;
}
