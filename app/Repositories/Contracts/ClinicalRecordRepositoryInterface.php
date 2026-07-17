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
     * Todos os prontuários de um cliente com adendos e fotos carregados —
     * base do pacote de exportação (portabilidade LGPD).
     *
     * @return Collection<int, ClinicalRecord>
     */
    public function allForClient(string $clientId): Collection;

    /**
     * Busca um prontuário da clínica ativa (escopo de tenant aplicado),
     * com o atendimento relacionado carregado.
     */
    public function find(string $id): ClinicalRecord;

    public function update(ClinicalRecord $record, array $data): ClinicalRecord;

    public function addPhoto(array $data): ClinicalRecordPhoto;

    public function addAddendum(array $data): ClinicalRecordAddendum;

    /**
     * Linha do tempo do paciente: prontuários ordenados do mais recente
     * para o mais antigo, com fotos e dados do atendimento carregados.
     *
     * Quando $professionalId é informado, restringe aos prontuários daquele
     * profissional (LGPD: profissional só vê os registros de sua autoria).
     *
     * @return LengthAwarePaginator<ClinicalRecord>
     */
    public function timeline(string $clientId, int $perPage = 15, ?string $professionalId = null): LengthAwarePaginator;

    /**
     * Indica se o profissional já atendeu o cliente (base para a regra de
     * acesso: profissional só vê pacientes que atendeu).
     */
    public function professionalHasAttended(string $professionalId, string $clientId): bool;
}
