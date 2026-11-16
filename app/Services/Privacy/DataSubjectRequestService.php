<?php

declare(strict_types=1);

namespace App\Services\Privacy;

use App\Enums\DataSubjectRequestChannel;
use App\Enums\DataSubjectRequestOrigin;
use App\Enums\DataSubjectRequestStatus;
use App\Enums\DataSubjectRequestType;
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
use App\Repositories\Contracts\PortalLinkRequestRepositoryInterface;
use App\Repositories\Contracts\PrivacyAuditRepositoryInterface;
use App\Repositories\Contracts\TokenRepositoryInterface;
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
        private readonly TokenRepositoryInterface $tokens,
        private readonly PortalLinkRequestRepositoryInterface $linkRequests,
    ) {}

    /**
     * Registra a solicitação do titular sobre os próprios prontuários. A
     * execução (exportação ou anonimização) é feita depois por quem tem privacy.manage.
     */
    public function createForClient(User $client, DataSubjectRequestType $type): DataSubjectRequest
    {
        $this->ensureNoPendingOfType($client, $type);

        return $this->requests->create([
            'clinic_id' => $client->clinic_id,
            'client_id' => $client->id,
            'type' => $type,
            'status' => DataSubjectRequestStatus::Pending,
            'origin' => DataSubjectRequestOrigin::Subject,
        ]);
    }

    public function registerForClientAsStaff(
        User $actor,
        User $client,
        DataSubjectRequestType $type,
        DataSubjectRequestChannel $channel,
        ?string $notes,
    ): DataSubjectRequest {
        $this->clientService->find($actor, $client);
        $this->ensureNotAnonymized($client);
        $this->ensureNoPendingOfType($client, $type);

        return $this->requests->create([
            'clinic_id' => $client->clinic_id,
            'client_id' => $client->id,
            'type' => $type,
            'status' => DataSubjectRequestStatus::Pending,
            'origin' => DataSubjectRequestOrigin::Clinic,
            'registered_by' => $actor->id,
            'channel' => $channel,
            'notes' => $notes,
        ])->load('registeredBy');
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
     * @return Collection<int, DataSubjectRequest>
     */
    public function listForClientAsStaff(User $actor, User $client): Collection
    {
        $this->clientService->find($actor, $client);

        return $this->requests->listForClient($client->id);
    }

    /**
     * @return array{client: User, records: Collection<int, ClinicalRecord>, notes: Collection<int, ClientNote>, documents: Collection<int, ClientDocument>}
     *
     * @throws ValidationException|ResourceConflictException
     */
    public function executeExport(User $actor, DataSubjectRequest $request): array
    {
        $this->ensureExecutable($request, DataSubjectRequestType::Export);

        $client = $request->loadMissing('client')->client;
        $records = $this->records->allForClient($request->client_id);
        $notes = $this->notes->forClient($request->clinic_id, $request->client_id);
        $documents = $this->documents->forClient($request->clinic_id, $request->client_id);

        $this->requests->markExecuted($request, $actor->id);

        return ['client' => $client, 'records' => $records, 'notes' => $notes, 'documents' => $documents];
    }

    /**
     * @throws ValidationException|ResourceConflictException
     */
    public function executeAnonymization(User $actor, DataSubjectRequest $request): DataSubjectRequest
    {
        $this->ensureExecutable($request, DataSubjectRequestType::Deletion);

        $client = $request->loadMissing('client')->client;
        $photos = $this->records->photosForClient($request->client_id);
        $documents = $this->documents->forClient($request->clinic_id, $request->client_id);

        $executed = DB::transaction(function () use ($actor, $request, $client, $photos, $documents): DataSubjectRequest {
            $this->records->deletePhotos($photos);
            $this->documents->deleteMany($documents);
            $this->clients->anonymize($client);
            $this->tokens->revokeAllSessions($client->id);
            $this->requests->clearNotesForClient($client->id);
            $this->linkRequests->deleteForClient($client->id);
            $this->privacyAudit->recordAnonymization($client, $actor, $request);
            $this->privacyAudit->expungeSubjectPii($client);
            $this->featureSnapshots->purgeForClient($request->clinic_id, $request->client_id);

            return $this->requests->markExecuted($request->refresh(), $actor->id)->load(['executedBy', 'registeredBy']);
        });

        foreach ($photos as $photo) {
            Storage::disk($photo->disk)->delete(array_filter([$photo->path, $photo->thumbnail_path]));
        }

        foreach ($documents as $document) {
            Storage::disk($document->disk)->delete($document->path);
        }

        return $executed;
    }

    /**
     * @throws ResourceConflictException
     */
    private function ensureNotAnonymized(User $client): void
    {
        if ($client->anonymized_at !== null) {
            throw new ResourceConflictException('Este paciente já foi anonimizado.');
        }
    }

    /**
     * @throws ResourceConflictException
     */
    private function ensureNoPendingOfType(User $client, DataSubjectRequestType $type): void
    {
        if ($this->requests->hasPendingOfType($client->id, $type)) {
            throw new ResourceConflictException('Já existe uma solicitação pendente deste tipo para este paciente.');
        }
    }

    /**
     * Garante que a solicitação é do tipo esperado e ainda não foi executada.
     *
     * @throws ValidationException|ResourceConflictException
     */
    private function ensureExecutable(DataSubjectRequest $request, DataSubjectRequestType $expectedType): void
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
