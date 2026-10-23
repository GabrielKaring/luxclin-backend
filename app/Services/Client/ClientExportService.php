<?php

declare(strict_types=1);

namespace App\Services\Client;

use App\DTOs\Client\ClientExportExpiry;
use App\DTOs\Client\ClientExportState;
use App\DTOs\Client\ClientListEntry;
use App\Enums\ClientExportStatus;
use App\Events\ClientExportFinished;
use App\Jobs\GenerateClientExport;
use App\Models\ClientExport;
use App\Models\User;
use App\Repositories\Contracts\ClientExportAuditRepositoryInterface;
use App\Repositories\Contracts\ClientExportRepositoryInterface;
use App\Repositories\Contracts\ClientRepositoryInterface;
use App\Services\Clinic\ClinicProfile;
use App\Support\ClientExportPath;
use App\Support\ClientExportUrl;
use App\Support\Cpf;
use App\Support\CsvDocument;
use App\Support\CsvValue;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use LogicException;
use RuntimeException;
use Throwable;

/**
 * Exportação da lista de pacientes em CSV, gerada na fila.
 *
 * O job roda sem usuário autenticado e o escopo de tenant não filtra ali: toda leitura recebe o
 * clinic_id do pedido. A máscara de identidade vem do que o ator via no momento do pedido.
 */
class ClientExportService
{
    private const TTL_HOURS = 24;

    private const HEADER = [
        'Nome completo',
        'CPF',
        'Data de nascimento',
        'Telefone',
        'E-mail',
        'Gênero',
        'Responsável',
        'CPF do responsável',
        'VIP',
        'Situação',
        'Cadastrado em',
        'Primeiro atendimento',
        'Último atendimento',
        'Atendimentos concluídos',
    ];

    public function __construct(
        private readonly ClientExportRepositoryInterface $exports,
        private readonly ClientRepositoryInterface $clients,
        private readonly ClientExportAuditRepositoryInterface $audit,
        private readonly ClinicProfile $clinicProfile,
    ) {}

    public function request(User $actor): ClientExport
    {
        return DB::transaction(function () use ($actor): ClientExport {
            $export = $this->exports->create([
                'clinic_id' => $actor->clinic_id,
                'requested_by' => $actor->id,
                'status' => ClientExportStatus::Pending,
                'full_identity' => $actor->seesFullPatientIdentity(),
                'disk' => (string) config('clinical.disk'),
                'expires_at' => now()->addHours(self::TTL_HOURS),
            ]);

            $this->audit->recordRequested($export);

            GenerateClientExport::dispatch($export->clinic_id, $export->id)->afterCommit();

            return $export;
        });
    }

    /**
     * @throws ModelNotFoundException
     */
    public function find(User $actor, string $id): ClientExportState
    {
        $export = $this->exports->findRequestedBy($actor->id, $id);

        if ($export === null) {
            throw new ModelNotFoundException;
        }

        return $this->stateOf($export);
    }

    public function latest(User $actor): ?ClientExportState
    {
        $export = $this->exports->latestRequestedBy($actor->id, now()->subHours(self::TTL_HOURS));

        return $export !== null ? $this->stateOf($export) : null;
    }

    public function fileNameOf(ClientExport $export): string
    {
        $requestedOn = $export->created_at->copy()->setTimezone($this->clinicProfile->timezoneOf($export->clinic_id));

        return 'pacientes-'.$requestedOn->format('Y-m-d').'.csv';
    }

    public function generate(string $clinicId, string $exportId): void
    {
        $export = $this->exports->findInClinic($clinicId, $exportId);

        if ($export?->status !== ClientExportStatus::Pending) {
            return;
        }

        $export = $this->exports->update($export, ['status' => ClientExportStatus::Processing]);

        [$contents, $rowCount] = $this->csv($export);
        $path = ClientExportPath::of($export->clinic_id, $export->id);

        if (! Storage::disk($export->disk)->put($path, $contents, ['ContentType' => ClientExportUrl::CONTENT_TYPE])) {
            throw new RuntimeException('O arquivo da exportação não foi gravado no disco.');
        }

        // A eliminação da clínica pode ter levado o pedido enquanto o arquivo era gerado.
        if ($this->exports->findInClinic($clinicId, $exportId) === null) {
            Storage::disk($export->disk)->delete($path);

            return;
        }

        $this->finish($export, ClientExportStatus::Ready, ['path' => $path, 'row_count' => $rowCount]);
    }

    public function fail(string $clinicId, string $exportId, Throwable $e): void
    {
        Log::error('A exportação de pacientes falhou.', [
            'client_export_id' => $exportId,
            'clinic_id' => $clinicId,
            'exception' => $e,
        ]);

        $export = $this->exports->findInClinic($clinicId, $exportId);

        // Sem o pedido, que a eliminação da clínica levou, o disco é o que o pedido teria gravado.
        Storage::disk($export->disk ?? (string) config('clinical.disk'))
            ->delete(ClientExportPath::of($clinicId, $exportId));

        if ($export !== null) {
            $this->finish($export, ClientExportStatus::Failed, ['path' => null, 'row_count' => null]);
        }
    }

    // Pelo caminho derivado, não pelo `path`: o job interrompido deixa arquivo com `path` nulo.
    public function expireDue(): ClientExportExpiry
    {
        $expired = 0;
        $failed = 0;

        foreach ($this->exports->dueForExpiry(now()) as $export) {
            try {
                Storage::disk($export->disk)->delete(ClientExportPath::of($export->clinic_id, $export->id));
            } catch (Throwable $e) {
                report($e);
                $failed++;

                continue;
            }

            $this->exports->update($export, ['status' => ClientExportStatus::Expired, 'path' => null]);
            $expired++;
        }

        return new ClientExportExpiry($expired, $failed);
    }

    /**
     * O prazo vale na hora da consulta, sem esperar a rotina que apaga o arquivo vencido.
     */
    private function stateOf(ClientExport $export): ClientExportState
    {
        $status = $export->expires_at->isPast() ? ClientExportStatus::Expired : $export->status;

        return new ClientExportState(
            export: $export,
            status: $status,
            downloadUrl: $status === ClientExportStatus::Ready
                ? ClientExportUrl::signed($export, $this->fileNameOf($export))
                : null,
        );
    }

    /**
     * Único ponto em que o pedido chega ao desfecho, pronto ou falho. O aviso em tempo real não
     * desfaz o desfecho se o servidor de WebSocket estiver fora: a tela ainda o vê pela consulta.
     *
     * @param  array{path: ?string, row_count: ?int}  $attributes
     */
    private function finish(ClientExport $export, ClientExportStatus $outcome, array $attributes): void
    {
        $export = $this->exports->update($export, ['status' => $outcome, ...$attributes]);

        match ($outcome) {
            ClientExportStatus::Ready => $this->audit->recordCompleted($export),
            ClientExportStatus::Failed => $this->audit->recordFailed($export),
            ClientExportStatus::Pending,
            ClientExportStatus::Processing,
            ClientExportStatus::Expired => throw new LogicException("A exportação não termina em {$outcome->value}."),
        };

        rescue(static fn () => ClientExportFinished::dispatch($export->id, $export->requested_by, $export->status));
    }

    /**
     * @return array{0: string, 1: int}
     */
    private function csv(ClientExport $export): array
    {
        $timezone = $this->clinicProfile->timezoneOf($export->clinic_id);
        $document = (new CsvDocument)->row(self::HEADER);
        $rowCount = 0;

        foreach ($this->clients->exportEntries($export->clinic_id) as $entry) {
            $document->row($this->row($entry, $export->full_identity, $timezone));
            $rowCount++;
        }

        return [$document->render(), $rowCount];
    }

    /**
     * @return list<string|int|CsvValue|null>
     */
    private function row(ClientListEntry $entry, bool $fullIdentity, string $timezone): array
    {
        $client = $entry->client;

        return [
            $client->name,
            $this->cpf($client->cpf, $fullIdentity),
            $fullIdentity ? $this->date($client->birth_date) : null,
            $client->phone,
            $client->email,
            $client->gender?->label(),
            $client->guardian_name,
            $this->cpf($client->guardian_cpf, $fullIdentity),
            $client->is_vip ? 'Sim' : 'Não',
            $client->is_active ? 'Ativo' : 'Inativo',
            $this->date($client->created_at?->copy()->setTimezone($timezone)),
            $this->date($entry->firstVisit?->setTimezone($timezone)),
            $this->date($entry->lastVisit?->setTimezone($timezone)),
            $entry->completedSessions,
        ];
    }

    private function cpf(?string $cpf, bool $fullIdentity): ?string
    {
        return $fullIdentity ? Cpf::format($cpf) : Cpf::partial($cpf);
    }

    private function date(?CarbonInterface $date): ?CsvValue
    {
        return $date !== null ? CsvValue::date($date) : null;
    }
}
