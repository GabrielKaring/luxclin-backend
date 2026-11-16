<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\DTOs\Professional\ProfessionalData;
use App\Enums\ClinicRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\User\CreateUserRequest;
use App\Http\Requests\User\UpdateUserRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Services\Mail\DeliverabilityGuard;
use App\Services\Professional\ProfessionalService;
use App\Services\User\UserService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Knuckles\Scribe\Attributes\BodyParam;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;
use Knuckles\Scribe\Attributes\ResponseField;

#[Group('Usuários', 'Gestão de usuários da clínica (RBAC)')]
class UserController extends Controller
{
    private const IS_PROFESSIONAL_DESCRIPTION = 'Tem perfil profissional, ou seja, atende na clínica';

    private const INVALID_DATA = 'Os dados fornecidos são inválidos.';

    private const ACCESS_DENIED = 'Acesso negado.';

    private const EXAMPLE = [
        'id' => '01900000-0000-7000-8000-000000000002',
        'name' => 'Ana Lima',
        'email' => 'ana@luxclin.app.br',
        'pending_email' => null,
        'clinic_id' => '01900000-0000-7000-8000-000000000010',
        'roles' => ['professional'],
        'permissions' => ['appointments.check-in', 'appointments.view-own', 'medical-records.view'],
        'is_active' => true,
        'is_professional' => true,
        'pending_activation' => true,
        'email_verified_at' => null,
        'created_at' => '2026-10-21T12:00:00.000000Z',
        'setup_tour_completed_at' => null,
    ];

    public function __construct(
        private readonly UserService $userService,
        private readonly ProfessionalService $professionalService,
    ) {}

    #[Endpoint('Listar usuários', 'Lista a equipe da clínica (owner, admin, profissional e recepção, ativos e inativos), com paginação (15/pág) e busca opcional por nome ou e-mail. Clientes do portal não entram')]
    #[Response(['data' => [self::EXAMPLE]], status: 200)]
    #[ResponseField('data.is_professional', 'boolean', self::IS_PROFESSIONAL_DESCRIPTION)]
    public function index(Request $request): AnonymousResourceCollection
    {
        $users = $this->userService->list(
            admin: $request->user(),
            search: $request->query('search'),
        );

        return UserResource::collection($users);
    }

    #[Endpoint('Criar usuário', 'Cria usuário e envia e-mail de convite para definição de senha. Com role professional, ou owner com is_professional verdadeiro, cria na mesma transação o perfil profissional (função e registro) e os vínculos com procedimentos, com as mesmas regras do cadastro de profissional: a pessoa passa a aparecer em Profissionais, na agenda e nos procedimentos. Com admin ou receptionist, job_title, council_registration, procedure_ids e is_professional são ignorados e nenhum perfil é criado. Convidar owner sem ser owner dá 403')]
    #[Response(['data' => self::EXAMPLE], status: 201)]
    #[Response(['error' => true, 'code' => 'VALIDATION_ERROR', 'message' => self::INVALID_DATA, 'details' => ['job_title' => ['A função é obrigatória.']]], status: 422, description: 'role professional, ou owner com is_professional, sem job_title; nada é criado')]
    #[Response(['error' => true, 'code' => 'FORBIDDEN', 'message' => self::ACCESS_DENIED], status: 403, description: 'convite de owner por quem não é owner')]
    #[Response(['error' => true, 'code' => 'TOO_MANY_REQUESTS', 'message' => 'Muitas tentativas. Aguarde alguns instantes e tente de novo.'], status: 429, description: 'Teto de 50 convites por dia por clínica, somados este cadastro e o de profissionais; nada é criado. O cabeçalho Retry-After diz quantos segundos esperar.')]
    #[ResponseField('data.is_professional', 'boolean', self::IS_PROFESSIONAL_DESCRIPTION)]
    #[BodyParam('job_title', 'string', 'Função exibida na equipe (até 80 caracteres). Obrigatória com role professional, ou owner com is_professional verdadeiro; ignorada nos outros casos.', required: false, example: 'Biomédica esteta')]
    public function store(CreateUserRequest $request): JsonResponse
    {
        $this->authorize('create', [User::class, $request->input('role')]);

        $user = $request->invitesProfessional()
            ? $this->professionalService->create(
                admin: $request->user(),
                email: $request->input('email'),
                role: ClinicRole::from($request->input('role')),
                data: ProfessionalData::fromRequest($request),
            )
            : $this->userService->create(
                admin: $request->user(),
                name: $request->input('name'),
                email: $request->input('email'),
                role: $request->input('role'),
            );

        return response()->json(['data' => new UserResource($user)], 201);
    }

    #[Endpoint('Editar usuário', 'Atualiza nome, papel e/ou status (ativo/inativo) do usuário. Desativar encerra todas as sessões do usuário: o access token e o refresh token já emitidos deixam de valer, e reativar não os devolve. Desativar também manda para revisão os agendamentos pendentes ou confirmados do usuário que ainda vão começar: voltam para pendente com o motivo em review_reason. Reativar não os devolve. Com role professional, ou owner com is_professional verdadeiro, quem ainda não tem perfil profissional ganha o perfil (função e registro) e os vínculos com procedimentos na mesma transação, com as mesmas regras do cadastro de profissional; sem job_title responde 422 e nada é alterado. Quem já tem perfil não o tem alterado por aqui: job_title, council_registration e procedure_ids enviados são validados e ignorados. Com admin ou receptionist, esses campos e is_professional são ignorados sem validação. Rebaixar quem tem perfil mantém o perfil. O papel de um owner não pode ser alterado: enviar outro papel para um owner responde 403. O último admin ativo da clínica não perde o admin: desativá-lo responde 422 em is_active, e rebaixá-lo a receptionist ou professional responde 422 em role, sem alterar nada; promovê-lo a owner é permitido. Usuário de outra clínica ou cliente do portal responde 404')]
    #[Response(['data' => self::EXAMPLE], status: 200)]
    #[Response(['error' => true, 'code' => 'VALIDATION_ERROR', 'message' => self::INVALID_DATA, 'details' => ['job_title' => ['A função é obrigatória.']]], status: 422, description: 'role professional, ou owner com is_professional, para quem não tem perfil profissional, sem job_title; nada é alterado')]
    #[Response(['error' => true, 'code' => 'VALIDATION_ERROR', 'message' => self::INVALID_DATA, 'details' => ['role' => ['A clínica deve ter ao menos 1 admin ativo.']]], status: 422, description: 'rebaixamento do último admin ativo a receptionist ou professional; desativá-lo responde o mesmo em is_active; nada é alterado')]
    #[ResponseField('data.is_professional', 'boolean', self::IS_PROFESSIONAL_DESCRIPTION)]
    #[BodyParam('job_title', 'string', 'Função exibida na equipe (até 80 caracteres). Obrigatória com role professional, ou owner com is_professional verdadeiro, quando o usuário ainda não tem perfil profissional; ignorada nos outros casos.', required: false, example: 'Biomédica esteta')]
    public function update(UpdateUserRequest $request, User $user): JsonResponse
    {
        $this->authorize('update', [$user, $request->input('role')]);

        $profile = $request->validated('job_title') === null ? null : ProfessionalData::fromRequest($request);

        $updated = $request->assignsAttendingRole()
            ? $this->professionalService->updateAttendingMember(
                admin: $request->user(),
                member: $user,
                name: $request->input('name'),
                role: ClinicRole::from($request->input('role')),
                isActive: (bool) $request->input('is_active'),
                data: $profile,
            )
            : $this->userService->update(
                admin: $request->user(),
                user: $user,
                name: $request->input('name'),
                role: $request->input('role'),
                isActive: (bool) $request->input('is_active'),
            );

        return response()->json(['data' => new UserResource($updated)]);
    }

    #[Endpoint('Reenviar o convite', 'Gera um link novo de definição de senha para quem ainda não ativou a conta e reenvia o e-mail de convite, com quem reenviou como remetente e a clínica e o papel do convidado. O link anterior deixa de valer. Cada reenvio entra na trilha de auditoria do convidado. Usuário de outra clínica ou cliente do portal responde 404; convite de owner reenviado por quem não é owner responde 403')]
    #[Response(['data' => self::EXAMPLE], status: 200)]
    #[Response(['error' => true, 'code' => 'FORBIDDEN', 'message' => self::ACCESS_DENIED], status: 403, description: 'convidado owner e quem reenvia não é owner')]
    #[Response(['error' => true, 'code' => 'NOT_FOUND', 'message' => 'Recurso não encontrado.'], status: 404, description: 'usuário de outra clínica, inexistente ou cliente do portal')]
    #[Response(['error' => true, 'code' => 'RESOURCE_CONFLICT', 'message' => 'Este usuário já ativou a conta.'], status: 409, description: 'o convidado já definiu a senha')]
    #[Response(['error' => true, 'code' => 'RESOURCE_CONFLICT', 'message' => 'Reative o usuário antes de reenviar o convite.'], status: 409, description: 'o convidado está inativo')]
    #[Response(['error' => true, 'code' => 'VALIDATION_ERROR', 'message' => self::INVALID_DATA, 'details' => ['email' => [DeliverabilityGuard::BLOCKED_ADDRESS_MESSAGE]]], status: 422, description: 'o e-mail do convidado foi devolvido pelo provedor; nenhum link novo é gerado e o anterior continua valendo')]
    #[Response(['error' => true, 'code' => 'TOO_MANY_REQUESTS', 'message' => 'Muitas tentativas. Aguarde alguns instantes e tente de novo.'], status: 429, description: 'Teto de 3 por hora por convidado e 20 por hora por quem reenvia. O cabeçalho Retry-After diz quantos segundos esperar.')]
    #[ResponseField('data.is_professional', 'boolean', self::IS_PROFESSIONAL_DESCRIPTION)]
    public function resendInvite(Request $request, User $user): JsonResponse
    {
        $this->authorize('resendInvite', $user);

        $invitee = $this->userService->resendInvite(
            author: $request->user(),
            invitee: $user,
        );

        return response()->json(['data' => new UserResource($invitee)]);
    }

    #[Endpoint('Excluir usuário', 'Exclusão lógica de quem já foi desativado: a pessoa sai de Usuários, Profissionais, da agenda e dos seletores, não entra mais (o login responde INVALID_CREDENTIALS) e tem as sessões e os links pendentes revogados. Agendamentos, comissões, prontuários e a trilha de auditoria continuam com o nome dela. O e-mail não volta a ficar livre para outro cadastro. Owner e o próprio usuário não são excluídos (403); usuário de outra clínica, inexistente ou cliente do portal responde 404')]
    #[Response([], status: 204)]
    #[Response(['error' => true, 'code' => 'FORBIDDEN', 'message' => self::ACCESS_DENIED], status: 403, description: 'alvo owner ou o próprio usuário')]
    #[Response(['error' => true, 'code' => 'NOT_FOUND', 'message' => 'Recurso não encontrado.'], status: 404, description: 'usuário de outra clínica, inexistente ou cliente do portal')]
    #[Response(['error' => true, 'code' => 'RESOURCE_CONFLICT', 'message' => 'Desative o usuário antes de excluí-lo.'], status: 409, description: 'o usuário está ativo')]
    public function destroy(User $user): JsonResponse
    {
        $this->authorize('delete', $user);

        $this->userService->delete($user);

        return response()->json(null, 204);
    }
}
