<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Services\Billing\ClinicBillingService;
use App\Services\Billing\EntitlementService;
use App\Services\Clinic\ClinicTrialService;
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
        'pending_activation' => false,
        'email_verified_at' => '2026-10-01T12:00:00.000000Z',
        'created_at' => '2026-10-01T12:00:00.000000Z',
        'setup_tour_completed_at' => null,
    ];

    public function __construct(
        private readonly ClinicTrialService $trials,
        private readonly EntitlementService $entitlements,
        private readonly ClinicBillingService $billing,
    ) {}

    #[Endpoint('Perfil Autenticado', 'Retorna os dados do usuário autenticado')]
    #[Response(['data' => self::EXAMPLE], status: 200)]
    #[ResponseField('data.clinic', 'object', 'Clínica do usuário; null para quem não tem clínica', nullable: true)]
    #[ResponseField('data.clinic.access.status', 'string', 'Acesso efetivo da clínica: trial, trial_expired ou active. O teste cuja data de fim chegou já aparece como trial_expired')]
    #[ResponseField('data.clinic.access.trial_ends_at', 'string', 'Fim do teste gratuito, ISO 8601 UTC; null quando o status é active', nullable: true)]
    #[ResponseField('data.clinic.access.deletion_at', 'string', 'Data da eliminação definitiva, ISO 8601 UTC; preenchida só quando o status é trial_expired', nullable: true)]
    #[ResponseField('data.clinic.plan.code', 'string', 'Plano efetivo: essencial, profissional ou premium. O teste gratuito, vigente ou vencido, vale como profissional; a clínica sem assinatura vigente fica no essencial')]
    #[ResponseField('data.clinic.plan.interval', 'string', 'Ciclo de cobrança da assinatura: monthly ou annual; null no teste, sem assinatura e na concessão manual sem ciclo', nullable: true)]
    #[ResponseField('data.clinic.plan.source', 'string', 'De onde vem o plano: trial (teste gratuito), gateway (assinatura paga), manual (concessão do operador) ou legacy (clínica anterior à cobrança); null sem assinatura vigente', nullable: true)]
    #[ResponseField('data.clinic.plan.modules', 'string[]', 'Módulos pagos que a clínica usa: financial, client_portal e predictive_analytics. O que todo plano tem não aparece. Com a limitação por plano desligada no ambiente, vêm os três')]
    #[ResponseField('data.clinic.plan.founder', 'boolean', 'A clínica tem o preço de fundadora')]
    #[ResponseField('data.clinic.plan.scheduled_change', 'object', 'Troca de plano agendada para o fim do período, com plan, interval e effective_at (ISO 8601 UTC); null sem troca agendada', nullable: true)]
    #[ResponseField('data.clinic.plan.recommended', 'string', 'Plano a destacar no fim do teste: profissional se a clínica gerou comissão ou tem cliente com conta no portal, senão essencial; null fora do teste', nullable: true)]
    #[ResponseField('data.clinic.billing.can_manage', 'boolean', 'O usuário pode assinar, trocar e cancelar o plano (permissão billing.manage, só do owner)')]
    #[ResponseField('data.clinic.billing.contact_name', 'string', 'Nome do owner ativo mais antigo, a quem pedir a regularização; null se a clínica não tem owner ativo', nullable: true)]
    #[ResponseField('data.setup_tour_completed_at', 'string', 'Quando o usuário concluiu o tour de configuração, ISO 8601 UTC; null enquanto não concluiu', nullable: true)]
    public function show(Request $request): UserResource
    {
        $user = $request->user()->load('clinic');

        if ($user->clinic === null) {
            return new UserResource($user);
        }

        return (new UserResource($user))
            ->withClinicAccess($this->trials->accessOf($user->clinic))
            ->withClinicPlan($this->entitlements->planOf($user->clinic), $this->billing->billingOf($user));
    }
}
