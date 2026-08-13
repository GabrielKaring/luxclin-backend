<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Clinical;

use App\Http\Controllers\Controller;
use App\Http\Resources\AppliedProductResource;
use App\Services\Clinical\ClinicalRecordService;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;

#[Group('Prontuário', 'Registro da evolução clínica do paciente')]
class AppliedProductController extends Controller
{
    public function __construct(
        private readonly ClinicalRecordService $service,
    ) {}

    #[Endpoint('Vocabulário de produtos aplicados', 'Retorna os nomes de produto já registrados em prontuários da clínica, sem repetição e do mais usado ao menos usado. Alimenta o autocomplete do prontuário quando o paciente ainda não tem histórico')]
    #[Response(['data' => [
        ['name' => 'Ácido hialurônico', 'uses' => 12],
        ['name' => 'Vitamina C', 'uses' => 7],
    ]], status: 200)]
    public function __invoke(): AnonymousResourceCollection
    {
        return AppliedProductResource::collection($this->service->appliedProductVocabulary());
    }
}
