<?php

declare(strict_types=1);

namespace App\Services\Privacy;

use App\Exceptions\ResourceConflictException;
use App\Models\ClientDocument;
use App\Models\ClientNote;
use App\Models\ClinicalRecord;
use App\Models\DataSubjectRequest;
use App\Models\User;
use App\Repositories\Contracts\ClientDocumentRepositoryInterface;
use App\Repositories\Contracts\ClientNoteRepositoryInterface;
use App\Repositories\Contracts\ClientRepositoryInterface;
use App\Repositories\Contracts\ClinicalRecordRepositoryInterface;
use App\Repositories\Contracts\DataSubjectRequestRepositoryInterface;
use App\Repositories\Contracts\FeatureSnapshotRepositoryInterface;
use App\Repositories\Contracts\PrivacyAuditRepositoryInterface;
use App\Services\Client\ClientService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class DataSubjectRequestService
{
    public function __construct(
        private readonly DataSubjectRequestRepositoryInterface $requests,
        private readonly ClinicalRecordRepositoryInterface $records,
        private readonly ClientRepositoryInterface $clients,
        private readonly ClientService $clientService,
        private readonly FeatureSnapshotRepositoryInterface $featureSnapshots,
        private readonly ClientDocumentRepositoryInterface $documents,
        private readonly ClientNoteRepositoryInterface $notes,
        private readonly PrivacyAuditRepositoryInterface $privacyAudit,
    ) {}

    /**
     * Registra a solicitação do titular sobre os próprios prontuários. A
     * execução (exportação ou anonimização) é feita depois por admin/owner.
     *
     * @param  array{type: string}  $data
     */
    public function createForClient(User $client, array $data): DataSubjectRequest
    {
        return $this->requests->create([
            'clinic_id' => $client->clinic_id,
            'client_id' => $client->id,
            'type' => $data['type'],
            'status' => DataSubjectRequest::STATUS_PENDING,
        ]);
    }

    /**
     * Lista as próprias solicitações do titular autenticado. O isolamento por
     * clínica é garantido pelo tenant scope do model.
     *
     * @return Collection<int, DataSubjectRequest>
     */
    public function listForSubject(string $clientId): Collection
    {
        return $this->requests->listForClient($clientId);
    }

    /**
     * Lista as solicitações de um titular específico a pedido de admin/owner.
     * Valida que o titular pertence à clínica ativa e é de fato um cliente
     * antes de listar — sem isso, o binding aceitaria um id de outra clínica
     * como oráculo de existência.
     *
     * @return Collection<int, DataSubjectRequest>
     */
    public function listForClientAsStaff(User $actor, User $client): Collection
    {
        $this->clientService->find($actor, $client);

        return $this->requests->listForClient($client->id);
    }

    /**
     * Executa uma solicitação de exportação (portabilidade): reúne os
     * prontuários, as anotações e os documentos do titular e conclui a
     * solicitação. Admin/owner executa — a autorização de papel é garantida
     * na rota.
     *
     * @return array{client: User, records: Collection<int, ClinicalRecord>, notes: Collection<int, ClientNote>, documents: Collection<int, ClientDocument>}
     *
     * @throws ValidationException|ResourceConflictException
     */
    public function executeExport(User $actor, DataSubjectRequest $request): array
    {
        $this->ensureExecutable($request, DataSubjectRequest::TYPE_EXPORT);

        $client = $request->loadMissing('client')->client;
        $records = $this->records->allForClient($request->client_id);
        $notes = $this->notes->forClient($request->clinic_id, $request->client_id);
        $documents = $this->documents->forClient($request->clinic_id, $request->client_id);

        $this->requests->markExecuted($request, $actor->id);

        return ['client' => $client, 'records' => $records, 'notes' => $notes, 'documents' => $documents];
    }

    /**
     * Executa uma solicitação de exclusão anonimizando o titular: apaga a PII
     * do cliente e remove os binários de foto do storage, preservando os
     * registros clínicos (retenção legal — sem hard delete). Admin/owner
     * executa — a autorização de papel é garantida na rota.
     *
     * A feature store, ao contrário do prontuário, é apagada de vez: snapshot
     * é dado derivado e não tem retenção legal própria. Os dois regimes
     * convivem neste método de propósito — o que a lei manda guardar fica, o
     * que é subproduto some.
     *
     * A purga é necessária porque o filtro do job de materialização só impede
     * **gerar** vetor novo: sem apagar o que já está gravado, o último snapshot
     * anterior à exclusão continuaria sendo servido pela rota interna por tempo
     * indeterminado, já que nada reprocessa data passada automaticamente.
     *
     * @throws ValidationException|ResourceConflictException
     */
    public function executeAnonymization(User $actor, DataSubjectRequest $request): DataSubjectRequest
    {
        $this->ensureExecutable($request, DataSubjectRequest::TYPE_DELETION);

        $client = $request->loadMissing('client')->client;
        $photos = $this->records->photosForClient($request->client_id);
        $documents = $this->documents->forClient($request->clinic_id, $request->client_id);

        $executed = DB::transaction(function () use ($actor, $request, $client, $photos, $documents): DataSubjectRequest {
            $this->records->deletePhotos($photos);
            $this->documents->deleteMany($documents);
            $this->clients->anonymize($client);
            $this->privacyAudit->recordAnonymization($client, $actor, $request);
            $this->featureSnapshots->purgeForClient($request->clinic_id, $request->client_id);

            return $this->requests->markExecuted($request, $actor->id)->load('executedBy');
        });

        // Binários fora da transação: storage não é transacional, então removê-los
        // só após o commit evita linhas órfãs apontando para arquivos já apagados
        // caso a transação falhe. O resíduo possível é o inverso (arquivo órfão,
        // sem vínculo em banco), retryável e sem PII referenciável.
        foreach ($photos as $photo) {
            Storage::disk($photo->disk)->delete(array_filter([$photo->path, $photo->thumbnail_path]));
        }

        foreach ($documents as $document) {
            Storage::disk($document->disk)->delete($document->path);
        }

        return $executed;
    }

    /**
     * Garante que a solicitação é do tipo esperado e ainda não foi executada.
     *
     * @throws ValidationException|ResourceConflictException
     */
    private function ensureExecutable(DataSubjectRequest $request, string $expectedType): void
    {
        if ($request->type !== $expectedType) {
            throw ValidationException::withMessages([
                'type' => ['A solicitação não corresponde a esta operação.'],
            ]);
        }

        if ($request->isCompleted()) {
            throw new ResourceConflictException('Solicitação já executada.');
        }
    }
}
