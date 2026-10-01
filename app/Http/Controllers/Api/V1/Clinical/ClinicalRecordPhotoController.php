<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Clinical;

use App\Enums\ClinicalRecordPhotoType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Clinical\StorePhotosRequest;
use App\Http\Resources\ClinicalRecordResource;
use App\Models\Appointment;
use App\Models\ClinicalRecord;
use App\Services\Clinical\ClinicalRecordService;
use Illuminate\Http\JsonResponse;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;

#[Group('Prontuário', 'Registro da evolução clínica do paciente')]
class ClinicalRecordPhotoController extends Controller
{
    public function __construct(
        private readonly ClinicalRecordService $service,
    ) {}

    #[Endpoint('Enviar fotos', 'Anexa fotos before/after ao prontuário (até 10 imagens, JPEG/PNG, 5MB cada)')]
    #[Response(['data' => []], status: 201)]
    public function store(StorePhotosRequest $request, Appointment $appointment, ClinicalRecord $record): JsonResponse
    {
        abort_unless($record->appointment_id === $appointment->id, 404);

        $data = $request->validated();

        $updated = $this->service->attachPhotos(
            $request->user(),
            $record,
            $data['photos'],
            $request->enum('type', ClinicalRecordPhotoType::class),
        );

        return response()->json(['data' => new ClinicalRecordResource($updated)], 201);
    }
}
