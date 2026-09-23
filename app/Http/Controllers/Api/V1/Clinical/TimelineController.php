<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Clinical;

use App\Http\Controllers\Controller;
use App\Http\Requests\Clinical\TimelineRequest;
use App\Http\Resources\TimelineEntryResource;
use App\Models\ClinicalRecord;
use App\Models\User;
use App\Services\Clinical\ClinicalRecordService;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;

#[Group('Prontuário', 'Registro da evolução clínica do paciente')]
class TimelineController extends Controller
{
    public function __construct(
        private readonly ClinicalRecordService $service,
    ) {}

    #[Endpoint('Linha do tempo do paciente', 'Retorna os prontuários do paciente do mais recente ao mais antigo, com thumbnails. Com appointment_id, devolve apenas o prontuário daquele atendimento')]
    #[Response(['data' => []], status: 200)]
    public function show(TimelineRequest $request, User $client): AnonymousResourceCollection
    {
        $perPage = max(1, min((int) $request->integer('per_page', 15), 20));
        $appointmentId = $request->validated('appointment_id');

        $timeline = $this->service->timelineForClient(
            $request->user(),
            $client,
            $perPage,
            is_string($appointmentId) ? $appointmentId : null,
        );

        $actor = $request->user();

        return TimelineEntryResource::collection($timeline->through(
            fn (ClinicalRecord $record): TimelineEntryResource => new TimelineEntryResource(
                $record,
                $this->service->canAddPhotos($actor, $record),
            ),
        ));
    }
}
