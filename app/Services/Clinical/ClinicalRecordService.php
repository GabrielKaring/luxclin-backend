<?php

declare(strict_types=1);

namespace App\Services\Clinical;

use App\Exceptions\ResourceConflictException;
use App\Models\Appointment;
use App\Models\ClinicalRecord;
use App\Models\ClinicalRecordAddendum;
use App\Models\User;
use App\Repositories\Contracts\ClinicalRecordRepositoryInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class ClinicalRecordService
{
    /** Papéis com acesso irrestrito aos prontuários da clínica. */
    private const FULL_ACCESS_ROLES = ['admin', 'owner'];

    public function __construct(
        private readonly ClinicalRecordRepositoryInterface $records,
        private readonly PhotoStorageService $photos,
    ) {}

    /**
     * Cria o prontuário de um atendimento (RN01: apenas com status
     * in_progress ou completed).
     *
     * @param  array{notes: string, skin_observations?: array, applied_products?: array}  $data
     */
    public function createForAppointment(User $actor, Appointment $appointment, array $data): ClinicalRecord
    {
        $this->ensureCanWriteAppointment($actor, $appointment);

        if (! $appointment->allowsClinicalRecord()) {
            throw ValidationException::withMessages([
                'appointment' => ['O prontuário só pode ser criado com o atendimento em andamento ou concluído.'],
            ]);
        }

        return $this->records->create([
            'clinic_id' => $actor->clinic_id,
            'appointment_id' => $appointment->id,
            'client_id' => $appointment->client_id,
            'professional_id' => $appointment->professional_id,
            'notes' => $data['notes'],
            'skin_observations' => $data['skin_observations'] ?? null,
            'applied_products' => $data['applied_products'] ?? null,
            'status' => ClinicalRecord::STATUS_DRAFT,
        ])->load(['photos', 'addenda']);
    }

    /**
     * Atualiza um prontuário em rascunho. Registros finalizados são imutáveis
     * e retornam conflito — a forma de complementá-los é o adendo.
     *
     * @param  array{notes: string, skin_observations?: array, applied_products?: array}  $data
     */
    public function update(User $actor, string $recordId, array $data): ClinicalRecord
    {
        $record = $this->records->find($recordId);
        $this->ensureCanWriteRecord($actor, $record);

        if ($record->isFinalized()) {
            throw new ResourceConflictException('Prontuário finalizado é imutável; adicione um adendo.');
        }

        return $this->records->update($record, [
            'notes' => $data['notes'],
            'skin_observations' => $data['skin_observations'] ?? null,
            'applied_products' => $data['applied_products'] ?? null,
        ])->load(['photos', 'addenda']);
    }

    /**
     * Anexa fotos before/after ao prontuário. Registros finalizados são
     * imutáveis (CA05). O lote é atômico: falha em qualquer arquivo reverte o
     * banco e remove do storage as imagens já gravadas.
     *
     * @param  array<int, UploadedFile>  $files
     */
    public function attachPhotos(User $actor, ClinicalRecord $record, array $files, string $type): ClinicalRecord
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
     * Finaliza o prontuário: torna-o imutável e conclui o atendimento (CA06 UI).
     */
    public function finalize(User $actor, string $recordId): ClinicalRecord
    {
        $record = $this->records->find($recordId);
        $this->ensureCanWriteRecord($actor, $record);
        $this->ensureNotFinalized($record);

        return DB::transaction(function () use ($record): ClinicalRecord {
            $record->update([
                'status' => ClinicalRecord::STATUS_FINALIZED,
                'finalized_at' => now(),
            ]);

            $record->appointment?->update(['status' => Appointment::STATUS_COMPLETED]);

            return $record->fresh(['photos', 'addenda']);
        });
    }

    /**
     * Adiciona um adendo a um prontuário finalizado (CA05: a forma de
     * complementar um registro imutável).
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
     * Linha do tempo clínica do paciente (CA03).
     *
     * @return LengthAwarePaginator<ClinicalRecord>
     */
    public function timelineForClient(User $actor, User $client, int $perPage = 15): LengthAwarePaginator
    {
        $this->ensureCanAccessClient($actor, $client);

        // LGPD: admin/owner enxergam o histórico completo; o profissional só vê
        // os prontuários que ele próprio redigiu.
        $professionalId = $this->hasFullAccess($actor) ? null : $actor->id;

        return $this->records->timeline($client->id, $perPage, $professionalId);
    }

    /**
     * Garante que o ator pode escrever no prontuário de um atendimento:
     * admin/owner sempre; profissional apenas no atendimento que conduziu.
     */
    private function ensureCanWriteAppointment(User $actor, Appointment $appointment): void
    {
        if ($this->hasFullAccess($actor)) {
            return;
        }

        if ($appointment->professional_id !== $actor->id) {
            throw new NotFoundHttpException('Atendimento não encontrado.');
        }
    }

    private function ensureCanWriteRecord(User $actor, ClinicalRecord $record): void
    {
        if ($this->hasFullAccess($actor)) {
            return;
        }

        if ($record->professional_id !== $actor->id) {
            throw new NotFoundHttpException('Prontuário não encontrado.');
        }
    }

    /**
     * Regra de acesso à linha do tempo (CA04): admin/owner irrestrito;
     * profissional apenas de pacientes que atendeu.
     */
    private function ensureCanAccessClient(User $actor, User $client): void
    {
        if ($client->clinic_id !== $actor->clinic_id || ! $client->hasRole('client')) {
            throw new NotFoundHttpException('Cliente não encontrado.');
        }

        if ($this->hasFullAccess($actor)) {
            return;
        }

        if (! $this->records->professionalHasAttended($actor->id, $client->id)) {
            throw new NotFoundHttpException('Cliente não encontrado.');
        }
    }

    private function ensureNotFinalized(ClinicalRecord $record): void
    {
        if ($record->isFinalized()) {
            throw ValidationException::withMessages([
                'record' => ['Prontuário finalizado é imutável; adicione um adendo.'],
            ]);
        }
    }

    private function hasFullAccess(User $actor): bool
    {
        return $actor->hasAnyRole(self::FULL_ACCESS_ROLES);
    }
}
