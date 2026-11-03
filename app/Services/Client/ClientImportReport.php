<?php

declare(strict_types=1);

namespace App\Services\Client;

use App\Exceptions\ClientImportStorageException;
use App\Models\ClientImport;
use App\Models\ClientImportRow;
use App\Repositories\Contracts\ClientImportRowRepositoryInterface;
use App\Services\Clinic\ClinicProfile;
use App\Support\ClientImportPath;
use App\Support\CsvDocument;
use App\Support\SignedCsvUrl;
use Illuminate\Support\Facades\Storage;

final class ClientImportReport
{
    private const MOTIVE_HEADER = 'Motivo';

    private const MOTIVE_SEPARATOR = '; ';

    public function __construct(
        private readonly ClientImportRowRepositoryInterface $rows,
        private readonly ClinicProfile $clinicProfile,
    ) {}

    public function store(ClientImport $import): void
    {
        $width = count($import->header);
        $document = (new CsvDocument)->row([...$import->header, self::MOTIVE_HEADER]);

        foreach ($this->rows->rejectedOf($import->id) as $row) {
            $document->row([...array_pad(array_slice($row->values, 0, $width), $width, ''), $this->motive($row)]);
        }

        $path = ClientImportPath::report($import->clinic_id, $import->id);

        if (! Storage::disk($import->disk)->put($path, $document->render(), ['ContentType' => SignedCsvUrl::CONTENT_TYPE])) {
            throw ClientImportStorageException::reportNotWritten();
        }
    }

    public function urlOf(ClientImport $import): string
    {
        return SignedCsvUrl::to(
            $import->disk,
            ClientImportPath::report($import->clinic_id, $import->id),
            $this->fileNameOf($import),
            'clinical.imports.report',
            ['import' => $import->id],
        );
    }

    public function fileNameOf(ClientImport $import): string
    {
        $requestedOn = $import->created_at->copy()->setTimezone($this->clinicProfile->timezoneOf($import->clinic_id));

        return 'pacientes-recusados-'.$requestedOn->format('Y-m-d').'.csv';
    }

    private function motive(ClientImportRow $row): string
    {
        return implode(self::MOTIVE_SEPARATOR, array_column($row->errors, 'message'));
    }
}
