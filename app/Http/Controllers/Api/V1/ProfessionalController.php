<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\DTOs\Professional\ProfessionalData;
use App\Http\Controllers\Controller;
use App\Http\Requests\Professional\StoreProfessionalRequest;
use App\Http\Requests\Professional\UpdateProfessionalRequest;
use App\Http\Resources\ProfessionalResource;
use App\Models\User;
use App\Services\Professional\ProfessionalService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Knuckles\Scribe\Attributes\BodyParam;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;
use Knuckles\Scribe\Attributes\ResponseField;

#[Group('Profissionais', 'Quem atende na clínica, decidido pelo perfil profissional e não pelo papel: listagem (também usada nos filtros de agenda e financeiro), cadastro com convite, edição, desativação e ausências')]
class ProfessionalController extends Controller
{
    private const EXAMPLE = [
        'id' => 'uuid',
        'name' => 'Ana Lima',
        'email' => 'ana@example.com',
        'role' => 'professional',
        'is_owner' => false,
        'is_active' => true,
        'pending_activation' => false,
        'job_title' => 'Biomédica esteta',
        'council_registration' => 'CRBM 12345',
        'specialties' => [['value' => 'facial', 'label' => 'Facial'], ['value' => 'injectable', 'label' => 'Injetáveis']],
        'procedure_ids' => ['uuid'],
        'upcoming_appointments_count' => 3,
        'current_absence' => ['id' => 'uuid', 'starts_at' => '2026-09-28T03:00:00.000000Z', 'ends_at' => '2026-09-30T03:00:00.000000Z', 'reason' => 'Atestado'],
        'next_absence' => ['id' => 'uuid', 'starts_at' => '2026-10-05T03:00:00.000000Z', 'ends_at' => '2026-10-10T03:00:00.000000Z', 'reason' => 'Férias'],
    ];

    public function __construct(
        private readonly ProfessionalService $professionalService,
    ) {}

    #[Endpoint('Listar profissionais', 'Lista quem tem perfil profissional na clínica autenticada, qualquer que seja o papel, incluindo inativos, ordenados por nome')]
    #[Response(['data' => [self::EXAMPLE]], status: 200)]
    #[ResponseField('data.email', 'string', 'E-mail de acesso')]
    #[ResponseField('data.role', 'string', 'Papel na clínica (owner, admin, professional ou receptionist); decide as permissões, não quem atende')]
    #[ResponseField('data.is_owner', 'boolean', 'Tem o papel owner na clínica')]
    #[ResponseField('data.is_active', 'boolean', 'Conta ativa; a listagem inclui inativos')]
    #[ResponseField('data.pending_activation', 'boolean', 'Convite ainda não aceito (e-mail não verificado)')]
    #[ResponseField('data.job_title', 'string', 'Função; null quando o perfil não tem função', nullable: true)]
    #[ResponseField('data.council_registration', 'string', 'Registro no conselho de classe; null sem registro', nullable: true)]
    #[ResponseField('data.specialties', 'object[]', 'Categorias distintas dos procedimentos ativos vinculados, na ordem das categorias; procedimento sem categoria não entra')]
    #[ResponseField('data.procedure_ids', 'string[]', 'Procedimentos ativos vinculados ao profissional')]
    #[ResponseField('data.upcoming_appointments_count', 'integer', 'Agendamentos pendentes ou confirmados que ainda vão começar')]
    #[ResponseField('data.current_absence', 'object', 'Ausência em curso agora; null quando não há', nullable: true)]
    #[ResponseField('data.next_absence', 'object', 'Ausência mais próxima que ainda não começou; null quando não há', nullable: true)]
    public function index(Request $request): AnonymousResourceCollection
    {
        return ProfessionalResource::collection(
            $this->professionalService->list($request->user())
        );
    }

    #[Endpoint('Cadastrar profissional', 'Cria o usuário com o papel informado em role (professional quando omitido), o perfil profissional com função e registro e os vínculos com procedimentos, e envia o convite para definir a senha. Papel diferente de professional exige users.manage e, sem ela, dá 403 sem criar nada. role owner ou desconhecido dá 422. O papel decide só as permissões: uma recepcionista que atende aparece na agenda, mas não abre prontuário nem vê a própria comissão até a clínica liberar essas permissões para o papel. E-mail já usado, inclusive por conta removida, dá 422')]
    #[Response(['data' => [...self::EXAMPLE, 'pending_activation' => true, 'upcoming_appointments_count' => 0]], status: 201)]
    #[Response(['error' => true, 'code' => 'FORBIDDEN', 'message' => 'Acesso negado.'], status: 403, description: 'papel diferente de professional sem users.manage')]
    #[Response(['error' => true, 'code' => 'TOO_MANY_REQUESTS', 'message' => 'Muitas tentativas. Aguarde alguns instantes e tente de novo.'], status: 429, description: 'Teto de 50 convites por dia por clínica, somados este cadastro e o de usuários; nada é criado. O cabeçalho Retry-After diz quantos segundos esperar.')]
    #[BodyParam('role', 'string', 'Papel na clínica. Omitido ou nulo vale professional; papel diferente de professional exige a permissão users.manage.', required: false, example: 'professional', enum: ['admin', 'professional', 'receptionist'], nullable: true)]
    public function store(StoreProfessionalRequest $request): JsonResponse
    {
        $role = $request->role();

        $this->authorize('create-professional', $role);

        $professional = $this->professionalService->create(
            admin: $request->user(),
            email: $request->validated('email'),
            role: $role,
            data: ProfessionalData::fromRequest($request),
        );

        return response()->json(['data' => new ProfessionalResource($professional)], 201);
    }

    #[Endpoint('Editar profissional', 'Atualiza nome, função, registro, vínculos com procedimentos e status de quem atende na clínica, inclusive do próprio usuário. O e-mail não é editável. procedure_ids substitui os vínculos com procedimentos ativos (omitido remove todos) e preserva os vínculos com procedimentos inativos. is_active omitido mantém o status. Um corpo só com is_active muda apenas o status e preserva nome, função, registro e vínculos; com qualquer outro campo junto, a edição substitui todos os dados. Mudar o status do owner ou o próprio dá 403, e reenviar o status atual não conta como mudança. Editar o owner exige users.manage, além de professionals.manage: sem ela, 403 sem gravar nada. Desativar o último admin ativo da clínica dá 422 em is_active. Desativar encerra todas as sessões do usuário: o access token e o refresh token já emitidos deixam de valer, e reativar não os devolve. Desativar também manda para revisão os agendamentos pendentes ou confirmados que ainda vão começar: voltam para pendente com o motivo em review_reason, e flagged_for_review diz quantos foram marcados. Reativar não os devolve. Usuário de outra clínica ou sem perfil profissional dá 404')]
    #[Response(['data' => self::EXAMPLE], status: 200, description: 'sem desativação')]
    #[Response(['data' => [...self::EXAMPLE, 'is_active' => false, 'flagged_for_review' => 3]], status: 200, description: 'desativação')]
    #[Response(['error' => true, 'code' => 'FORBIDDEN', 'message' => 'Acesso negado.'], status: 403, description: 'mudança de status do owner ou do próprio usuário, ou edição do owner sem users.manage')]
    #[Response(['error' => true, 'code' => 'VALIDATION_ERROR', 'message' => 'Os dados fornecidos são inválidos.', 'details' => ['is_active' => ['A clínica deve ter ao menos 1 admin ativo.']]], status: 422, description: 'desativação do último admin ativo')]
    #[ResponseField('data.flagged_for_review', 'integer', 'Quantos agendamentos foram para revisão; só vem quando a chamada desativou')]
    public function update(UpdateProfessionalRequest $request, User $professional): JsonResponse
    {
        $isActive = $request->has('is_active') ? $request->boolean('is_active') : null;

        if ($isActive !== null) {
            $this->authorize('change-professional-activation', [$professional, $isActive]);
        }

        $result = $request->carriesOnlyActivation()
            ? $this->professionalService->changeActivation($professional, $request->boolean('is_active'))
            : $this->professionalService->update(
                professional: $professional,
                data: ProfessionalData::fromRequest($request),
                isActive: $isActive,
            );

        return response()->json([
            'data' => (new ProfessionalResource($result->professional))->withFlaggedForReview($result->flaggedForReview),
        ]);
    }
}
