<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Models\ClinicalRecord;
use App\Models\ClinicalRecordAddendum;
use App\Models\ClinicalRecordPhoto;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;

interface ClinicalRecordRepositoryInterface
{
    public function create(array $data): ClinicalRecord;

    /**
     * @return Collection<int, ClinicalRecord>
     */
    public function allForClient(string $clientId): Collection;

    /**
     * @return Collection<int, ClinicalRecordPhoto>
     */
    public function photosForClient(string $clientId): Collection;

    /**
     * @param  Collection<int, ClinicalRecordPhoto>  $photos
     */
    public function deletePhotos(Collection $photos): void;

    public function find(string $id): ClinicalRecord;

    public function update(ClinicalRecord $record, array $data): ClinicalRecord;

    public function addPhoto(array $data): ClinicalRecordPhoto;

    public function addAddendum(array $data): ClinicalRecordAddendum;

    public function findByAppointment(string $appointmentId): ?ClinicalRecord;

    /**
     * @return LengthAwarePaginator<ClinicalRecord>
     */
    public function timeline(string $clientId, int $perPage = 15, ?string $appointmentId = null): LengthAwarePaginator;

    /**
     * Todos os prontuários do paciente, na mesma ordem e com os mesmos dados
     * de atendimento e adendos da linha do tempo, sem paginar e sem fotos.
     *
     * @return Collection<int, ClinicalRecord>
     */
    public function historyForClient(string $clientId): Collection;

    /**
     * @param  array<int, string>  $ids
     * @return Collection<int, ClinicalRecord>
     */
    public function findManyForClient(string $clientId, array $ids): Collection;

    /**
     * @return list<array{name: string, uses: int}>
     */
    public function appliedProductVocabulary(int $limit): array;

    public function professionalHasAttended(string $professionalId, string $clientId): bool;
}
