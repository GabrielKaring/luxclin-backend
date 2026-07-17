<?php

declare(strict_types=1);

namespace App\Services\Privacy;

use App\Exceptions\ResourceConflictException;
use App\Models\ClinicalRecord;
use App\Models\DataSubjectRequest;
use App\Models\User;
use App\Repositories\Contracts\ClinicalRecordRepositoryInterface;
use App\Repositories\Contracts\DataSubjectRequestRepositoryInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;

class DataSubjectRequestService
{
    public function __construct(
        private readonly DataSubjectRequestRepositoryInterface $requests,
        private readonly ClinicalRecordRepositoryInterface $records,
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
     * Executa uma solicitação de exportação (portabilidade): reúne os
     * prontuários do titular e conclui a solicitação. Admin/owner executa —
     * a autorização de papel é garantida na rota.
     *
     * @return array{client: User, records: Collection<int, ClinicalRecord>}
     *
     * @throws ValidationException|ResourceConflictException
     */
    public function executeExport(User $actor, DataSubjectRequest $request): array
    {
        $this->ensureExecutable($request, DataSubjectRequest::TYPE_EXPORT);

        $client = $request->loadMissing('client')->client;
        $records = $this->records->allForClient($request->client_id);

        $this->requests->markExecuted($request, $actor->id);

        return ['client' => $client, 'records' => $records];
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
