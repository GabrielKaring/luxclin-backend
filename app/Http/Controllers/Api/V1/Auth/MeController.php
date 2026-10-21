<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Services\Billing\ClinicBillingService;
use App\Services\Billing\EntitlementService;
use App\Services\Clinic\ClinicAccessService;
use Illuminate\Http\Request;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;
use Knuckles\Scribe\Attributes\ResponseField;

#[Group('Autenticação', 'Endpoints de autenticação via OAuth2 Proxy')]
class MeController extends Controller
{
    private const EXAMPLE = [
        'id' => '01900000-0000-7000-8000-000000000001',
        'name' => 'Ana Lima',
        'email' => 'ana@clinica.com.br',
        'pending_email' => null,
        'clinic_id' => '01900000-0000-7000-8000-000000000010',
        'clinic' => [
            'id' => '01900000-0000-7000-8000-000000000010',
            'name' => 'Clínica Exemplo',
            'document' => '11222333000181',
            'timezone' => 'America/Sao_Paulo',
            'uses_commission' => true,
            'onboarding_step' => 'completed',
            'onboarding_completed' => true,
            'access' => [
                'status' => 'active',
                'trial_ends_at' => null,
                'deletion_at' => null,
                'current_period_end' => '2026-11-10T12:00:00.000000Z',
                'grace_ends_at' => '2026-11-17T12:00:00.000000Z',
                'blocked_at' => '2026-12-17T12:00:00.000000Z',
            ],
            'plan' => [
                'code' => 'profissional',
                'interval' => 'monthly',
                'source' => 'gateway',
                'modules' => ['financial', 'client_portal'],
                'founder' => false,
                'scheduled_change' => [
                    'plan' => 'essencial',
                    'interval' => 'monthly',
                    'effective_at' => '2026-11-10T12:00:00.000000Z',
                ],
                'recommended' => null,
            ],
            'billing' => [
                'can_manage' => true,
                'contact_name' => 'Ana Lima',
            ],
        ],
        'roles' => ['owner'],
        'permissions' => ['appointments.view-all', 'settings.manage-team', 'billing.manage'],
        'is_active' => true,
        'is_professional' => false,
        'pending_activation' => false,
        'email_verified_at' => '2026-10-01T12:00:00.000000Z',
        'created_at' => '2026-10-01T12:00:00.000000Z',
        'setup_tour_completed_at' => null,
    ];

    public function __construct(
        private readonly ClinicAccessService $access,
        private readonly EntitlementService $entitlements,
        private readonly ClinicBillingService $billing,
    ) {}

    #[Endpoint('Perfil Autenticado', 'Retorna os dados do usuário autenticado')]
    #[Response(['data' => self::EXAMPLE], status: 200)]
    #[ResponseField('data.clinic', 'object', 'Clínica do usuário; null para quem não tem clínica', nullable: true)]
    #[ResponseField('data.clinic.access.status', 'string', 'Acesso efetivo da clínica: trial, trial_expired, active, past_due (período pago vencido, ainda com acesso total), suspended (pagamento em atraso, só consulta), canceled (assinatura cancelada depois do fim do período, só consulta) ou blocked (só o perfil, a lista de clientes em GET /clients, as exportações e a LGPD). Calculado pelas datas na hora da leitura: o teste ou o período que venceu já aparece no estado seguinte')]
    #[ResponseField('data.clinic.access.trial_ends_at', 'string', 'Fim do teste gratuito, ISO 8601 UTC; preenchido só quando o status é trial ou trial_expired', nullable: true)]
    #[ResponseField('data.clinic.access.deletion_at', 'string', 'Data da eliminação definitiva, ISO 8601 UTC; preenchida só quando o status é trial_expired', nullable: true)]
    #[ResponseField('data.clinic.access.current_period_end', 'string', 'Fim do período pago da assinatura vigente, ISO 8601 UTC; null no teste, sem assinatura e na assinatura sem data de fim. Ausente para o paciente do portal (papel client)', required: false, nullable: true)]
    #[ResponseField('data.clinic.access.grace_ends_at', 'string', 'Até quando a clínica mantém o acesso total sem o pagamento do período (fim do período mais 7 dias), ISO 8601 UTC; null sem data de fim e na assinatura cancelada, que não tem tolerância. Ausente para o paciente do portal (papel client)', required: false, nullable: true)]
    #[ResponseField('data.clinic.access.blocked_at', 'string', 'Quando a clínica fica bloqueada se o pagamento não vier: 30 dias de consulta depois da tolerância, ou depois do fim do período na assinatura cancelada. ISO 8601 UTC; no passado quando já está bloqueada; null sem data de fim. Ausente para o paciente do portal (papel client)', required: false, nullable: true)]
    #[ResponseField('data.clinic.plan', 'object', 'Plano efetivo da clínica. Ausente para o paciente do portal (papel client)', required: false)]
    #[ResponseField('data.clinic.plan.code', 'string', 'Plano efetivo: essencial, profissional ou premium. O teste gratuito, vigente ou vencido, vale como profissional; a clínica sem assinatura vigente fica no essencial. O plano menor que a renovação já cobrou vale a partir de scheduled_change.effective_at')]
    #[ResponseField('data.clinic.plan.interval', 'string', 'Ciclo de cobrança da assinatura: monthly ou annual; null no teste, sem assinatura e na concessão manual sem ciclo', nullable: true)]
    #[ResponseField('data.clinic.plan.source', 'string', 'De onde vem o plano: trial (teste gratuito), gateway (assinatura paga), manual (concessão do operador) ou legacy (clínica anterior à cobrança); null sem assinatura vigente', nullable: true)]
    #[ResponseField('data.clinic.plan.modules', 'string[]', 'Módulos pagos que a clínica usa: financial, client_portal e predictive_analytics. O que todo plano tem não aparece. Com a limitação por plano desligada no ambiente, vêm os três')]
    #[ResponseField('data.clinic.plan.founder', 'boolean', 'A clínica tem o preço de fundadora')]
    #[ResponseField('data.clinic.plan.scheduled_change', 'object', 'Troca de plano agendada, com plan, interval e effective_at; null sem troca agendada e depois que o plano menor já cobrado passa a valer', nullable: true)]
    #[ResponseField('data.clinic.plan.scheduled_change.plan', 'string', 'Plano que passa a valer: essencial, profissional ou premium')]
    #[ResponseField('data.clinic.plan.scheduled_change.interval', 'string', 'Ciclo da assinatura depois da troca: monthly ou annual; null sem ciclo', nullable: true)]
    #[ResponseField('data.clinic.plan.scheduled_change.effective_at', 'string', 'Quando a troca vale, ISO 8601 UTC. Plano menor: o fim do período pago no plano atual; depois que a renovação já cobrou o plano menor, current_period_end passa a ser o fim do período seguinte e effective_at fica no fim do anterior. Plano maior abaixo do mínimo: a próxima cobrança do gateway, que vem antes de current_period_end quando a assinatura tem dias creditados')]
    #[ResponseField('data.clinic.plan.recommended', 'string', 'Plano a destacar no fim do teste: profissional se a clínica gerou comissão ou tem cliente com conta no portal, senão essencial; null fora do teste', nullable: true)]
    #[ResponseField('data.clinic.billing', 'object', 'Quem gerencia a assinatura. Ausente para o paciente do portal (papel client)', required: false)]
    #[ResponseField('data.clinic.billing.can_manage', 'boolean', 'O usuário pode assinar, trocar e cancelar o plano (permissão billing.manage, só do owner)')]
    #[ResponseField('data.clinic.billing.contact_name', 'string', 'Nome do owner ativo mais antigo, a quem pedir a regularização; null se a clínica não tem owner ativo', nullable: true)]
    #[ResponseField('data.permissions', 'string[]', 'Permissões que valem agora para o usuário. Com a limitação por plano ligada, a permissão de módulo pago fora do plano da clínica não aparece, ainda que concedida ao papel: volta sozinha quando o plano inclui o módulo')]
    #[ResponseField('data.setup_tour_completed_at', 'string', 'Quando o usuário concluiu o tour de configuração, ISO 8601 UTC; null enquanto não concluiu', nullable: true)]
    public function show(Request $request): UserResource
    {
        $user = $request->user()->load('clinic');
        $resource = (new UserResource($user))->withPermissions($this->entitlements->visiblePermissions($user));

        if ($user->clinic === null) {
            return $resource;
        }

        $access = $this->access->accessOf($user->clinic);

        // O paciente do portal não vê a situação comercial da clínica: nem plano, nem cobrança, nem a régua.
        if ($user->hasRole('client')) {
            return $resource->withClinicAccess($access)->withoutSubscriptionDates();
        }

        return $resource
            ->withClinicAccess($access)
            ->withClinicPlan($this->entitlements->planOf($user->clinic), $this->billing->billingOf($user));
    }
}
