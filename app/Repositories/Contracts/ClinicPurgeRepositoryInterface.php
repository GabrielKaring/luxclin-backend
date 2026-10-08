<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

interface ClinicPurgeRepositoryInterface
{
    /**
     * @return list<array{disk: string, path: string}>
     */
    public function storedFiles(string $clinicId): array;

    /**

     * @return array<string, int> contagem do que foi apagado
     */
    public function purge(string $clinicId): array;
}
