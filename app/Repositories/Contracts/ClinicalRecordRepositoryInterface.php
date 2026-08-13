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
     * Fotos de todos os prontuários do cliente — usadas para apagar os
     * binários do storage na anonimização.
     *
     * @return Collection<int, ClinicalRecordPhoto>
     */
    public function photosForClient(string $clientId): Collection;

    /**
     * Remove as linhas de foto uma a uma (não em massa) para que o evento de
     * exclusão de cada foto seja auditado pelo LogsActivity — dado sensível de
     * saúde. A remoção dos binários do storage é responsabilidade do Service.
     *
     * @param  Collection<int, ClinicalRecordPhoto>  $photos
     */
    public function deletePhotos(Collection $photos): void;

    /**
     * Busca um prontuário da clínica ativa (escopo de tenant aplicado),
     * com o atendimento relacionado carregado.
     */
    public function find(string $id): ClinicalRecord;

    public function update(ClinicalRecord $record, array $data): ClinicalRecord;

    public function addPhoto(array $data): ClinicalRecordPhoto;

    public function addAddendum(array $data): ClinicalRecordAddendum;

    public function findByAppointment(string $appointmentId): ?ClinicalRecord;

    /**
     * Linha do tempo do paciente: prontuários ordenados do mais recente
     * para o mais antigo, com fotos e dados do atendimento carregados.
     *
     * Com $appointmentId a linha do tempo fica restrita àquele atendimento;
     * id de atendimento de outro paciente simplesmente não casa e devolve
     * página vazia.
     *
     * @return LengthAwarePaginator<ClinicalRecord>
     */
    public function timeline(string $clientId, int $perPage = 15, ?string $appointmentId = null): LengthAwarePaginator;

    /**
     * Prontuários do cliente entre os ids informados, com fotos e dados do
     * atendimento carregados. Registros de outro cliente simplesmente não
     * voltam — cabe ao Service tratar a ausência.
     *
     * @param  array<int, string>  $ids
     * @return Collection<int, ClinicalRecord>
     */
    public function findManyForClient(string $clientId, array $ids): Collection;

    /**
     * Nomes de produto já registrados em prontuários da clínica ativa, sem
     * repetição e do mais usado ao menos usado, com desempate alfabético.
     *
     * Variantes que diferem só por caixa ou por espaços nas pontas contam como
     * um produto só, e a grafia devolvida é a mais usada entre elas.
     *
     * @return list<array{name: string, uses: int}>
     */
    public function appliedProductVocabulary(int $limit): array;

    /**
     * Indica se o profissional já atendeu o cliente (base para a regra de
     * acesso: profissional só vê pacientes que atendeu).
     *
     * "Atendeu" é atendimento efetivo: agendamento apenas pendente,
     * confirmado, cancelado ou no-show não concede acesso ao histórico.
     */
    public function professionalHasAttended(string $professionalId, string $clientId): bool;
}
