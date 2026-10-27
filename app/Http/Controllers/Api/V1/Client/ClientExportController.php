<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Client;

use App\Http\Controllers\Controller;
use App\Http\Resources\ClientExportResource;
use App\Models\User;
use App\Services\Client\ClientExportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;
use Knuckles\Scribe\Attributes\ResponseField;
use Knuckles\Scribe\Attributes\UrlParam;

#[Group('Clientes', 'Cadastro e gestão de clientes/pacientes da clínica')]
class ClientExportController extends Controller
{
    private const EXAMPLE_ID = '9d3c1f52-6a1e-4c4b-9a43-2f0b8f1d7e10';

    private const EXAMPLE = [
        'id' => self::EXAMPLE_ID,
        'status' => 'ready',
        'row_count' => 128,
        'created_at' => '2026-10-23T18:00:00.000000Z',
        'expires_at' => '2026-10-24T18:00:00.000000Z',
        'download_url' => 'https://arquivos.exemplo/clinics/uuid/exports/clients/uuid.csv?assinatura',
    ];

    private const FORBIDDEN = ['error' => true, 'code' => 'FORBIDDEN', 'message' => 'Acesso negado.'];

    private const FORBIDDEN_DESCRIPTION = 'Sem patients.export.';

    private const NOT_FOUND = ['error' => true, 'code' => 'NOT_FOUND', 'message' => 'Recurso não encontrado.'];

    public function __construct(
        private readonly ClientExportService $exports,
    ) {}

    #[Endpoint('Pedir exportação da lista de pacientes', 'Agenda a geração do CSV com todos os pacientes da clínica, ativos e inativos; anonimizados e excluídos ficam de fora. O arquivo é gerado na fila e o pedido vale 24 horas. Funciona também com a clínica bloqueada, suspensa ou com o teste vencido. Teto de 5 pedidos por minuto e 30 por hora por usuário')]
    #[Response(['data' => ['id' => self::EXAMPLE_ID, 'status' => 'pending']], status: 202)]
    #[Response(self::FORBIDDEN, status: 403, description: self::FORBIDDEN_DESCRIPTION)]
    #[Response(['error' => true, 'code' => 'TOO_MANY_REQUESTS', 'message' => 'Muitas exportações seguidas. Tente de novo em alguns minutos.'], status: 429, description: 'Teto de pedidos estourado; o cabeçalho Retry-After diz em quantos segundos tentar de novo.')]
    public function store(Request $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $export = $this->exports->request($actor);

        return response()->json(['data' => ['id' => $export->id, 'status' => $export->status->value]], 202);
    }

    #[Endpoint('Consultar exportação da lista de pacientes', 'Situação de um pedido feito por quem chama. status é pending, processing, ready, failed ou expired; o pedido com mais de 24 horas conta como expired. download_url só vem com ready, é gerada a cada consulta e vale 15 minutos; o arquivo chega como text/csv; charset=utf-8, anexo pacientes-AAAA-MM-DD.csv, com a data do pedido no fuso da clínica. Datas em ISO 8601 UTC')]
    #[UrlParam('id', 'string', 'Id do pedido de exportação', example: self::EXAMPLE_ID)]
    #[Response(['data' => self::EXAMPLE], status: 200)]
    #[ResponseField('data.row_count', 'integer', 'Quantidade de pacientes no arquivo; null antes de ficar pronto', nullable: true)]
    #[ResponseField('data.download_url', 'string', 'Link de 15 minutos para baixar o CSV; null fora de ready', nullable: true)]
    #[Response(self::FORBIDDEN, status: 403, description: self::FORBIDDEN_DESCRIPTION)]
    #[Response(self::NOT_FOUND, status: 404, description: 'Pedido que não existe ou que foi feito por outra pessoa, da mesma clínica ou de outra.')]
    public function show(Request $request, string $id): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        return response()->json(['data' => new ClientExportResource($this->exports->find($actor, $id))]);
    }

    #[Endpoint('Última exportação da lista de pacientes', 'O pedido mais recente de quem chama nas últimas 24 horas, no mesmo formato da consulta por id. Sem pedido nesse prazo, 204 sem corpo')]
    #[Response(['data' => self::EXAMPLE], status: 200)]
    #[Response([], status: 204, description: 'Nenhum pedido de quem chama nas últimas 24 horas.')]
    #[Response(self::FORBIDDEN, status: 403, description: self::FORBIDDEN_DESCRIPTION)]
    public function latest(Request $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $state = $this->exports->latest($actor);

        if ($state === null) {
            return response()->json(null, 204);
        }

        return response()->json(['data' => new ClientExportResource($state)]);
    }
}
