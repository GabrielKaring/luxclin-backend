<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Clinical;

use App\Http\Controllers\Controller;
use App\Http\Resources\TimelineEntryResource;
use App\Models\User;
use App\Services\Clinical\ClinicalRecordService;
use Illuminate\Http\Request;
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

    #[Endpoint('Linha do tempo do paciente', 'Retorna os prontuários do paciente do mais recente ao mais antigo, com thumbnails')]
    #[Response(['data' => []], status: 200)]
    public function show(Request $request, User $client): AnonymousResourceCollection
    {
        $perPage = max(1, min((int) $request->integer('per_page', 15), 20));

        $timeline = $this->service->timelineForClient($request->user(), $client, $perPage);

        return TimelineEntryResource::collection($timeline);
    }
}
