<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Client;

use App\Enums\ClientImportRowStatus;
use App\Enums\Gender;
use App\Http\Controllers\Controller;
use App\Http\Requests\Client\IndexClientImportRowsRequest;
use App\Http\Requests\Client\PreviewClientImportRequest;
use App\Http\Requests\Client\StoreClientImportRequest;
use App\Http\Resources\ClientImportResource;
use App\Http\Resources\ClientImportRowResource;
use App\Models\User;
use App\Services\Client\ClientImportService;
use App\Support\ClientImportTemplate;
use App\Support\SignedCsvUrl;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response as HttpResponse;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;
use Knuckles\Scribe\Attributes\ResponseField;
use Knuckles\Scribe\Attributes\UrlParam;
use Symfony\Component\HttpFoundation\HeaderUtils;

#[Group('Clientes', 'Cadastro e gestão de clientes/pacientes da clínica')]
class ClientImportController extends Controller
{
    private const EXAMPLE_ID = '5b1f7a0e-3c2d-4e8f-9a61-0d4c2b7e8f13';

    private const EXAMPLE = [
        'id' => self::EXAMPLE_ID,
        'status' => 'analyzed',
        'progress' => ['processed' => 120, 'total' => 120],
        'columns' => [
            ['index' => 0, 'header' => 'Paciente', 'field' => 'full_name'],
            ['index' => 1, 'header' => 'CPF', 'field' => 'cpf'],
            ['index' => 2, 'header' => 'Nascimento', 'field' => 'birth_date'],
            ['index' => 3, 'header' => 'Celular', 'field' => 'phone'],
            ['index' => 4, 'header' => 'Situação', 'field' => null],
        ],
        'mapping' => ['full_name' => 0, 'cpf' => 1, 'birth_date' => 2, 'phone' => 3],
        'default_gender' => 'female',
        'totals' => ['rows' => 120, 'valid' => 114, 'duplicated' => 4, 'rejected' => 2],
        'result' => null,
        'report_url' => null,
        'created_at' => '2026-11-03T18:00:00.000000Z',
        'expires_at' => '2026-11-04T18:00:00.000000Z',
    ];

    private const NOT_FOUND = ['error' => true, 'code' => 'NOT_FOUND', 'message' => 'Recurso não encontrado.'];

    private const NOT_FOUND_DESCRIPTION = 'Pedido que não existe ou que foi feito por outra pessoa, da mesma clínica ou de outra.';

    private const EXPIRED = ['error' => true, 'code' => 'RESOURCE_CONFLICT', 'message' => 'Esta importação venceu. Envie o arquivo de novo para importar.'];

    private const FORBIDDEN = ['error' => true, 'code' => 'FORBIDDEN', 'message' => 'Acesso negado.'];

    private const FORBIDDEN_DESCRIPTION = 'Sem settings.manage-clinic ou sem patients.create.';

    public function __construct(
        private readonly ClientImportService $imports,
    ) {}

    #[Endpoint('Baixar o modelo da importação de pacientes', 'Planilha com as colunas que a importação associa sozinha, nos nomes e na ordem da exportação da lista de pacientes, mais Observações, e três linhas de exemplo: adulto completo, menor com responsável e paciente sem e-mail. Reenviadas sem apagar, as linhas de exemplo saem recusadas na prévia')]
    #[Response(
        content: "Nome completo;CPF;Data de nascimento;Telefone;E-mail;Gênero;Responsável;CPF do responsável;Observações\r\n",
        status: 200,
        description: 'text/csv; charset=utf-8, com BOM UTF-8 e ponto e vírgula como separador, entregue como anexo em modelo-importacao-pacientes.csv',
    )]
    #[Response(self::FORBIDDEN, status: 403, description: self::FORBIDDEN_DESCRIPTION)]
    public function template(): HttpResponse
    {
        return response(ClientImportTemplate::render(), 200, [
            'Content-Type' => SignedCsvUrl::CONTENT_TYPE,
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, ClientImportTemplate::FILE_NAME),
        ]);
    }

    #[Endpoint('Pedir importação de pacientes por CSV', 'Valida o arquivo, guarda-o por 24 horas e agenda a análise em lotes na fila. Nenhum paciente é criado nesta etapa. Só um pedido em andamento por clínica. Teto de 10 pedidos por minuto por usuário')]
    #[Response(['data' => [...self::EXAMPLE, 'status' => 'analyzing', 'progress' => ['processed' => 0, 'total' => 120], 'totals' => null]], status: 202)]
    #[Response(['error' => true, 'code' => 'VALIDATION_ERROR', 'message' => 'Os dados fornecidos são inválidos.', 'details' => ['file' => ['Divida em arquivos de até 2.000 linhas.']]], status: 422, description: 'Arquivo ausente, fora de .csv, acima de 2 MB, sem cabeçalho, sem linhas ou com mais de 2.000 linhas; associação enviada sem Nome completo, CPF, Data de nascimento ou Telefone, com coluna inexistente ou repetida; gênero padrão inválido.')]
    #[Response(['error' => true, 'code' => 'RESOURCE_CONFLICT', 'message' => 'Já existe uma importação de pacientes em andamento nesta clínica. Aguarde terminar.'], status: 409, description: 'Outro pedido da clínica ainda em análise ou em importação.')]
    #[Response(self::FORBIDDEN, status: 403, description: self::FORBIDDEN_DESCRIPTION)]
    public function store(StoreClientImportRequest $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $state = $this->imports->request(
            $actor,
            $request->sheet(),
            $request->validated('mapping'),
            $request->enum('default_gender', Gender::class),
        );

        return response()->json(['data' => new ClientImportResource($state)], 202);
    }

    #[Endpoint('Última importação de pacientes', 'O pedido mais recente de quem chama que ainda não expirou, no mesmo formato da consulta por id; null quando não há')]
    #[Response(['data' => self::EXAMPLE], status: 200)]
    #[Response(self::FORBIDDEN, status: 403, description: self::FORBIDDEN_DESCRIPTION)]
    public function latest(Request $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $state = $this->imports->latest($actor);

        return response()->json(['data' => $state !== null ? new ClientImportResource($state) : null]);
    }

    #[Endpoint('Consultar importação de pacientes', 'Situação de um pedido feito por quem chama. status é analyzing, analyzed, analysis_failed, importing, completed, import_failed ou expired; o pedido com mais de 24 horas conta como expired. Datas em ISO 8601 UTC')]
    #[UrlParam('id', 'string', 'Id do pedido de importação', example: self::EXAMPLE_ID)]
    #[Response(['data' => self::EXAMPLE], status: 200)]
    #[ResponseField('data.progress.total', 'integer', 'Linhas não vazias do arquivo')]
    #[ResponseField('data.totals', 'object', 'Contagem da prévia; null até a primeira análise terminar', nullable: true)]
    #[ResponseField('data.result', 'object', 'Contagem da importação; null antes dela', nullable: true)]
    #[ResponseField('data.report_url', 'string', 'Link do relatório das linhas recusadas, válido por 15 minutos; null fora de completed ou sem recusadas', nullable: true)]
    #[Response(self::FORBIDDEN, status: 403, description: self::FORBIDDEN_DESCRIPTION)]
    #[Response(self::NOT_FOUND, status: 404, description: self::NOT_FOUND_DESCRIPTION)]
    public function show(Request $request, string $id): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        return response()->json(['data' => new ClientImportResource($this->imports->find($actor, $id))]);
    }

    #[Endpoint('Prévia da importação de pacientes', 'Linhas analisadas de um pedido feito por quem chama, pela ordem do arquivo, paginadas. A linha 1 é o cabeçalho. Cada problema traz a coluna, o cabeçalho, o campo e o valor da célula; o problema da linha inteira vem com esses nulos')]
    #[UrlParam('id', 'string', 'Id do pedido de importação', example: self::EXAMPLE_ID)]
    #[Response(['data' => [[
        'line' => 3,
        'status' => 'rejected',
        'values' => ['Ana Souza', '123.456', '20/05/1990', '(48) 99999-8888'],
        'errors' => [['column' => 1, 'header' => 'CPF', 'field' => 'cpf', 'value' => '123.456', 'message' => 'CPF: CPF inválido (123.456)']],
        'warnings' => [],
    ]]], status: 200)]
    #[Response(self::EXPIRED, status: 409, description: 'Pedido vencido: as linhas, com dado de paciente, não são mais servidas.')]
    #[Response(self::FORBIDDEN, status: 403, description: self::FORBIDDEN_DESCRIPTION)]
    #[Response(self::NOT_FOUND, status: 404, description: self::NOT_FOUND_DESCRIPTION)]
    public function rows(IndexClientImportRowsRequest $request, string $id): AnonymousResourceCollection
    {
        /** @var User $actor */
        $actor = $request->user();

        $rows = $this->imports->rows($actor, $id, $request->enum('status', ClientImportRowStatus::class), $request->perPage());

        return ClientImportRowResource::collection($rows);
    }

    #[Endpoint('Refazer a análise da importação de pacientes', 'Troca a associação de colunas e o gênero padrão e agenda a análise de novo sobre o arquivo já enviado, sem novo upload. As linhas da análise anterior são descartadas. Só a partir de analyzed ou analysis_failed, e sem outro pedido em andamento na clínica')]
    #[UrlParam('id', 'string', 'Id do pedido de importação', example: self::EXAMPLE_ID)]
    #[Response(['data' => [...self::EXAMPLE, 'status' => 'analyzing', 'progress' => ['processed' => 0, 'total' => 120], 'totals' => null]], status: 202)]
    #[Response(['error' => true, 'code' => 'VALIDATION_ERROR', 'message' => 'Os dados fornecidos são inválidos.', 'details' => ['mapping' => ['Associe uma coluna a Telefone.']]], status: 422, description: 'Associação enviada sem Nome completo, CPF, Data de nascimento ou Telefone, com coluna inexistente ou repetida; gênero padrão inválido.')]
    #[Response(['error' => true, 'code' => 'RESOURCE_CONFLICT', 'message' => 'Esta importação não aceita nova análise agora. Só a prévia pronta ou com a análise falha pode ser refeita.'], status: 409, description: 'Pedido fora de analyzed e analysis_failed, ou outro pedido da clínica em andamento.')]
    #[Response(self::EXPIRED, status: 409, description: 'Pedido vencido.')]
    #[Response(self::FORBIDDEN, status: 403, description: self::FORBIDDEN_DESCRIPTION)]
    #[Response(self::NOT_FOUND, status: 404, description: self::NOT_FOUND_DESCRIPTION)]
    public function preview(PreviewClientImportRequest $request, string $id): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $state = $this->imports->reanalyze(
            $actor,
            $id,
            $request->validated('mapping'),
            $request->enum('default_gender', Gender::class),
        );

        return response()->json(['data' => new ClientImportResource($state)], 202);
    }

    #[Endpoint('Confirmar importação de pacientes', 'Agenda a gravação das linhas válidas da prévia, em lotes na fila, sem corpo. Cada lote revalida CPF já cadastrado e e-mail em uso. Nenhum e-mail ou notificação sai para os pacientes. Também retoma a importação que falhou, só com as linhas ainda válidas. Só a partir de analyzed ou import_failed, e sem outro pedido em andamento na clínica')]
    #[UrlParam('id', 'string', 'Id do pedido de importação', example: self::EXAMPLE_ID)]
    #[Response(['data' => [...self::EXAMPLE, 'status' => 'importing', 'progress' => ['processed' => 6, 'total' => 120], 'result' => ['imported' => 0, 'duplicated' => 4, 'rejected' => 2]]], status: 202)]
    #[Response(['error' => true, 'code' => 'RESOURCE_CONFLICT', 'message' => 'Esta importação não pode ser confirmada agora. Só a prévia pronta ou a importação que falhou pode ser confirmada.'], status: 409, description: 'Pedido fora de analyzed e import_failed, ou outro pedido da clínica em andamento.')]
    #[Response(self::EXPIRED, status: 409, description: 'Pedido vencido.')]
    #[Response(self::FORBIDDEN, status: 403, description: self::FORBIDDEN_DESCRIPTION)]
    #[Response(self::NOT_FOUND, status: 404, description: self::NOT_FOUND_DESCRIPTION)]
    public function confirm(Request $request, string $id): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        return response()->json(['data' => new ClientImportResource($this->imports->confirm($actor, $id))], 202);
    }
}
