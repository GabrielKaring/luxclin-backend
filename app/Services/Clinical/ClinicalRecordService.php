<?php

declare(strict_types=1);

namespace App\Services\Clinical;

use App\DTOs\Clinical\FinalizedRecord;
use App\DTOs\Financial\LaunchedCommission;
use App\Enums\AppointmentStatus;
use App\Enums\ClinicalRecordPhotoType;
use App\Enums\ClinicalRecordStatus;
use App\Enums\PermissionName;
use App\Exceptions\ResourceConflictException;
use App\Models\Appointment;
use App\Models\ClinicalRecord;
use App\Models\ClinicalRecordAddendum;
use App\Models\ClinicalRecordPhoto;
use App\Models\Commission;
use App\Models\User;
use App\Repositories\Contracts\AppointmentRepositoryInterface;
use App\Repositories\Contracts\ClinicalRecordRepositoryInterface;
use App\Services\Financial\CommissionService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class ClinicalRecordService
{
    private const APPLIED_PRODUCT_VOCABULARY_LIMIT = 50;

    public function __construct(
        private readonly ClinicalRecordRepositoryInterface $records,
        private readonly AppointmentRepositoryInterface $appointments,
        private readonly PhotoStorageService $photos,
        private readonly CommissionService $commissions,
    ) {}

    /**
     * Cria o prontuário de um atendimento (apenas com status in_progress
     * ou completed). Cada atendimento tem no máximo um prontuário.
     *
     * @param  array{notes?: string|null, skin_observations?: array, applied_products?: array}  $data
     */
    public function createForAppointment(User $actor, Appointment $appointment, array $data): ClinicalRecord
    {
        $this->ensureCanWriteAppointment($actor, $appointment);

        if (! $appointment->allowsClinicalRecord()) {
            throw ValidationException::withMessages([
                'appointment' => ['O prontuário só pode ser criado com o atendimento em andamento ou concluído.'],
            ]);
        }

        $this->ensureHasNoRecord($appointment);

        try {
            $record = $this->records->create([
                'clinic_id' => $actor->clinic_id,
                'appointment_id' => $appointment->id,
                'client_id' => $appointment->client_id,
                'professional_id' => $appointment->professional_id,
                'notes' => $data['notes'] ?? null,
                'skin_observations' => $data['skin_observations'] ?? null,
                'applied_products' => $data['applied_products'] ?? null,
                'status' => ClinicalRecordStatus::Draft,
            ]);
        } catch (QueryException $e) {
            if (ResourceConflictException::isDuplicateClinicalRecord($e)) {
                $this->ensureHasNoRecord($appointment);
            }

            throw $e;
        }

        return $record->load(['photos', 'addenda']);
    }

    /**
     * Atualiza um prontuário em rascunho. Registros finalizados são imutáveis
     * e retornam conflito — a forma de complementá-los é o adendo.
     *
     * @param  array{notes?: string|null, skin_observations?: array, applied_products?: array}  $data
     */
    public function update(User $actor, string $recordId, array $data): ClinicalRecord
    {
        $this->ensureCanWriteRecord($actor, $this->records->find($recordId));

        return DB::transaction(function () use ($recordId, $data): ClinicalRecord {
            $record = $this->records->findForUpdate($recordId);
            $this->ensureNotFinalized($record);

            return $this->records->update($record, [
                'notes' => $data['notes'] ?? null,
                'skin_observations' => $data['skin_observations'] ?? null,
                'applied_products' => $data['applied_products'] ?? null,
            ])->load(['photos', 'addenda']);
        });
    }

    /**
     * Anexa fotos before/after ao prontuário. Registros finalizados são
     * imutáveis. O lote é atômico: falha em qualquer arquivo reverte o
     * banco e remove do storage as imagens já gravadas.
     *
     * @param  array<int, UploadedFile>  $files
     */
    public function attachPhotos(User $actor, ClinicalRecord $record, array $files, ClinicalRecordPhotoType $type): ClinicalRecord
    {
        $this->ensureCanWriteRecord($actor, $record);
        $this->ensureNotFinalized($record);

        return DB::transaction(function () use ($record, $files, $type): ClinicalRecord {
            $stored = [];

            try {
                foreach ($files as $file) {
                    $stored[] = $this->photos->store($record, $file, $type);
                }
            } catch (\Throwable $e) {
                foreach ($stored as $photo) {
                    Storage::disk($photo->disk)->delete(array_filter([$photo->path, $photo->thumbnail_path]));
                }

                throw $e;
            }

            return $record->fresh(['photos', 'addenda']);
        });
    }

    /**
     * Finaliza o prontuário: torna-o imutável, conclui o atendimento e, quando a
     * clínica remunera por comissão, gera a comissão do profissional. Exige a
     * evolução da sessão, que o rascunho pode deixar em branco.
     */
    public function finalize(User $actor, string $recordId): FinalizedRecord
    {
        $this->ensureCanWriteRecord($actor, $this->records->find($recordId));

        return DB::transaction(function () use ($actor, $recordId): FinalizedRecord {
            $record = $this->records->findForUpdate($recordId);
            $this->ensureNotFinalized($record);

            if (blank($record->notes)) {
                throw ValidationException::withMessages([
                    'notes' => ['Registre a evolução da sessão antes de finalizar.'],
                ]);
            }

            $this->records->update($record, [
                'status' => ClinicalRecordStatus::Finalized,
                'finalized_at' => now(),
            ]);

            $appointment = $record->appointment;
            $commission = null;

            if ($appointment) {
                $appointment = $this->appointments->update($appointment, ['status' => AppointmentStatus::Completed]);

                if ($this->commissions->generatesCommissionFor($appointment)) {
                    $commission = $this->commissions->generateForAppointment($appointment);
                }
            }

            return new FinalizedRecord(
                record: $record->fresh(['photos', 'addenda']),
                commission: $commission ? $this->launchedCommission($actor, $commission) : null,
            );
        });
    }

    private function launchedCommission(User $actor, Commission $commission): LaunchedCommission
    {
        return new LaunchedCommission(
            professionalId: $commission->professional_id,
            professionalName: $commission->professional->name,
            amount: $this->commissions->visibleAmountFor($actor, $commission),
        );
    }

    /**
     * Adiciona um adendo a um prontuário finalizado — a forma de
     * complementar um registro imutável.
     */
    public function addAddendum(User $actor, string $recordId, string $notes): ClinicalRecordAddendum
    {
        $record = $this->records->find($recordId);
        $this->ensureCanWriteRecord($actor, $record);

        if (! $record->isFinalized()) {
            throw ValidationException::withMessages([
                'record' => ['Adendos só podem ser adicionados a prontuários finalizados.'],
            ]);
        }

        return $this->records->addAddendum([
            'clinic_id' => $record->clinic_id,
            'clinical_record_id' => $record->id,
            'author_id' => $actor->id,
            'notes' => $notes,
        ]);
    }

    /**
     * Linha do tempo clínica do paciente.
     *
     * Quem passa por ensureCanAccessClient() lê o histórico completo, mesmo o
     * redigido por colegas: profissionais têm especialidades distintas e quem
     * atende hoje precisa da sessão anterior para não repetir ativo nem ignorar
     * reação registrada. A escrita continua restrita ao autor.
     *
     * @return LengthAwarePaginator<ClinicalRecord>
     */
    public function timelineForClient(User $actor, User $client, int $perPage = 15, ?string $appointmentId = null): LengthAwarePaginator
    {
        $this->ensureCanAccessClient($actor, $client);

        return $this->records->timeline($client->id, $perPage, $appointmentId);
    }

    /**
     * Vocabulário de produtos aplicados da clínica, do mais usado ao menos.
     *
     * É a única leitura do módulo que não passa por ensureCanAccessClient():
     * o retorno agrega a clínica inteira, mas sem vínculo com paciente, data
     * ou autor — trafega vocabulário, não histórico.
     *
     * @return list<array{name: string, uses: int}>
     */
    public function appliedProductVocabulary(): array
    {
        return $this->records->appliedProductVocabulary(self::APPLIED_PRODUCT_VOCABULARY_LIMIT);
    }

    /**
     * Duas sessões do mesmo paciente lado a lado, com as fotos separadas em
     * before e after — base do modal de comparação da evolução clínica.
     *
     * Sessão que não pertence ao cliente informado é indistinguível de sessão
     * inexistente: ambas resultam em 404, para não revelar que o registro
     * existe em outro prontuário.
     *
     * @return array{session_a: array{record: ClinicalRecord, before: Collection<int, ClinicalRecordPhoto>, after: Collection<int, ClinicalRecordPhoto>}, session_b: array{record: ClinicalRecord, before: Collection<int, ClinicalRecordPhoto>, after: Collection<int, ClinicalRecordPhoto>}}
     */
    public function compareSessions(User $actor, User $client, string $sessionA, string $sessionB): array
    {
        $this->ensureCanAccessClient($actor, $client);

        $records = $this->records->findManyForClient($client->id, [$sessionA, $sessionB])->keyBy('id');

        $a = $records->get($sessionA);
        $b = $records->get($sessionB);

        if ($a === null || $b === null) {
            throw new NotFoundHttpException;
        }

        return [
            'session_a' => $this->splitPhotosByType($a),
            'session_b' => $this->splitPhotosByType($b),
        ];
    }

    /**
     * @return array{record: ClinicalRecord, before: Collection<int, ClinicalRecordPhoto>, after: Collection<int, ClinicalRecordPhoto>}
     */
    private function splitPhotosByType(ClinicalRecord $record): array
    {
        return [
            'record' => $record,
            'before' => $record->photos->where('type', ClinicalRecordPhotoType::Before)->values(),
            'after' => $record->photos->where('type', ClinicalRecordPhotoType::After)->values(),
        ];
    }

    private function ensureCanWriteAppointment(User $actor, Appointment $appointment): void
    {
        if ($this->hasFullAccess($actor)) {
            return;
        }

        if ($appointment->professional_id !== $actor->id) {
            throw new NotFoundHttpException;
        }
    }

    public function canAddPhotos(User $actor, ClinicalRecord $record): bool
    {
        return ! $record->isFinalized() && $this->canWriteRecord($actor, $record);
    }

    private function canWriteRecord(User $actor, ClinicalRecord $record): bool
    {
        if ($record->clinic_id !== $actor->clinic_id) {
            return false;
        }

        return $this->hasFullAccess($actor) || $record->professional_id === $actor->id;
    }

    private function ensureCanWriteRecord(User $actor, ClinicalRecord $record): void
    {
        if (! $this->canWriteRecord($actor, $record)) {
            throw new NotFoundHttpException;
        }
    }

    private function ensureCanAccessClient(User $actor, User $client): void
    {
        if ($client->clinic_id !== $actor->clinic_id || ! $client->hasRole('client')) {
            throw new NotFoundHttpException;
        }

        if ($this->hasFullAccess($actor)) {
            return;
        }

        if (! $this->records->professionalHasAttended($actor->id, $client->id)) {
            throw new NotFoundHttpException;
        }
    }

    private function ensureHasNoRecord(Appointment $appointment): void
    {
        $existing = $this->records->findByAppointment($appointment->id);

        if ($existing === null) {
            return;
        }

        throw new ResourceConflictException($existing->isFinalized()
            ? 'Este atendimento já possui prontuário finalizado; adicione um adendo.'
            : 'Este atendimento já possui prontuário em rascunho; edite o registro existente.');
    }

    private function ensureNotFinalized(ClinicalRecord $record): void
    {
        if ($record->isFinalized()) {
            throw new ResourceConflictException('Prontuário finalizado é imutável; adicione um adendo.');
        }
    }

    private function hasFullAccess(User $actor): bool
    {
        return $actor->can(PermissionName::MedicalRecordsFullAccess->value);
    }
}
