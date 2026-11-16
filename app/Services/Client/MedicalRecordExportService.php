<?php

declare(strict_types=1);

namespace App\Services\Client;

use App\DTOs\Client\ClientSummaryData;
use App\DTOs\Client\MedicalRecordExport;
use App\Models\ClientAlert;
use App\Models\ClientNote;
use App\Models\ClinicalRecord;
use App\Models\ClinicalRecordAddendum;
use App\Models\User;
use App\Repositories\Contracts\ClientAlertRepositoryInterface;
use App\Repositories\Contracts\ClientNoteRepositoryInterface;
use App\Repositories\Contracts\ClientRepositoryInterface;
use App\Repositories\Contracts\ClinicalRecordRepositoryInterface;
use App\Repositories\Contracts\ClinicRepositoryInterface;
use App\Repositories\Contracts\MedicalRecordAuditRepositoryInterface;
use App\Services\Clinic\ClinicProfile;
use App\Services\Clinical\ClinicalAccess;
use App\Services\Pdf\Contracts\PdfRendererInterface;
use App\Support\Cpf;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

class MedicalRecordExportService
{
    private const VIEW = 'pdf.medical-record';

    private const DATE = 'd/m/Y';

    private const DATE_TIME = 'd/m/Y H:i';

    public function __construct(
        private readonly ClinicalAccess $access,
        private readonly ClientRepositoryInterface $clients,
        private readonly ClinicalRecordRepositoryInterface $records,
        private readonly ClientAlertRepositoryInterface $alerts,
        private readonly ClientNoteRepositoryInterface $notes,
        private readonly ClinicRepositoryInterface $clinics,
        private readonly ClinicProfile $clinicProfile,
        private readonly PdfRendererInterface $renderer,
        private readonly MedicalRecordAuditRepositoryInterface $audit,
    ) {}

    public function export(User $actor, User $client): MedicalRecordExport
    {
        $this->access->ensureCanAccessClient($actor, $client);

        $clinicId = $actor->clinic_id;
        $timezone = $this->clinicProfile->timezoneOf($clinicId);
        $now = CarbonImmutable::now('UTC');
        $issuedAt = $now->setTimezone($timezone);

        $data = [
            'clinic' => ['name' => $this->clinics->find($clinicId)?->name],
            'issued_at' => $issuedAt->format(self::DATE_TIME),
            'patient' => $this->patient($actor, $client),
            'summary' => $this->summary($actor, $this->clients->summarizeAppointments($client, $now), $timezone),
            'alerts' => $this->alerts->forClient($clinicId, $client->id)
                ->map(fn (ClientAlert $alert): array => [
                    'type' => $alert->type->label(),
                    'description' => $alert->description,
                ])
                ->all(),
            'sessions' => $this->records->historyForClient($client->id)
                ->map(fn (ClinicalRecord $record): array => $this->session($record, $timezone))
                ->all(),
            'notes' => $this->notes->forClient($clinicId, $client->id)
                ->map(fn (ClientNote $note): array => [
                    'author' => $note->author?->name,
                    'date' => $this->local($note->created_at, $timezone, self::DATE_TIME),
                    'content' => $note->content,
                ])
                ->all(),
        ];

        $contents = $this->renderer->render(self::VIEW, $data);

        $this->audit->recordExport(
            $client,
            $actor,
            sessions: count($data['sessions']),
            alerts: count($data['alerts']),
            notes: count($data['notes']),
        );

        return new MedicalRecordExport(
            filename: 'prontuario-'.$issuedAt->format('Y-m-d').'.pdf',
            contents: $contents,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function patient(User $actor, User $client): array
    {
        $fullIdentity = $actor->seesFullPatientIdentity();

        return [
            'name' => $client->name,
            'age' => $client->birth_date?->age,
            'birth_date' => $fullIdentity ? $client->birth_date?->format(self::DATE) : null,
            'gender' => $client->gender?->label(),
            'phone' => $client->phone,
            'email' => $client->email,
            'cpf' => $fullIdentity ? Cpf::format($client->cpf) : Cpf::partial($client->cpf),
            'is_vip' => $client->is_vip,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(User $actor, ClientSummaryData $summary, string $timezone): array
    {
        return [
            'completed_sessions' => $summary->completedSessions,
            'first_visit' => $this->local($summary->firstVisit, $timezone, self::DATE),
            'last_visit' => $this->local($summary->lastVisit, $timezone, self::DATE),
            'next_appointment' => $this->local($summary->nextAppointment, $timezone, self::DATE_TIME),
            'total_investment' => $actor->seesAppointmentPrice() ? Money::brl($summary->totalInvestment) : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function session(ClinicalRecord $record, string $timezone): array
    {
        return [
            'date' => $this->local($record->appointment?->starts_at ?? $record->created_at, $timezone, self::DATE_TIME),
            'procedure' => $record->appointment?->procedure?->name,
            'professional' => $record->professional?->name,
            'finalized' => $record->isFinalized(),
            'status' => $record->isFinalized() ? 'Finalizado' : 'Em aberto',
            'notes' => $record->notes,
            'skin_observations' => $record->skin_observations ?? [],
            'applied_products' => $record->applied_products ?? [],
            'addenda' => $record->addenda
                ->map(fn (ClinicalRecordAddendum $addendum): array => [
                    'author' => $addendum->author?->name,
                    'date' => $this->local($addendum->created_at, $timezone, self::DATE_TIME),
                    'notes' => $addendum->notes,
                ])
                ->all(),
        ];
    }

    private function local(?CarbonInterface $moment, string $timezone, string $format): ?string
    {
        return $moment?->copy()->setTimezone($timezone)->format($format);
    }
}
