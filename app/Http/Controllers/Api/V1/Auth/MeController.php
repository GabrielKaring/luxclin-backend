<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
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
                'status' => 'trial_expired',
                'trial_ends_at' => '2026-10-05T12:00:00.000000Z',
                'deletion_at' => '2027-01-03T12:00:00.000000Z',
            ],
        ],
        'roles' => ['owner'],
        'permissions' => ['appointments.view-all', 'settings.manage-team'],
        'is_active' => true,
        'pending_activation' => false,
        'email_verified_at' => '2026-10-01T12:00:00.000000Z',
        'created_at' => '2026-10-01T12:00:00.000000Z',
        'setup_tour_completed_at' => null,
    ];

    public function __construct(
        private readonly ClinicTrialService $trials,
    ) {}

    #[Endpoint('Perfil Autenticado', 'Retorna os dados do usuário autenticado')]
    #[Response(['data' => self::EXAMPLE], status: 200)]
    #[ResponseField('data.clinic', 'object', 'Clínica do usuário; null para quem não tem clínica', nullable: true)]
    #[ResponseField('data.clinic.access.status', 'string', 'Acesso efetivo da clínica: trial, trial_expired ou active. O teste cuja data de fim chegou já aparece como trial_expired')]
    #[ResponseField('data.clinic.access.trial_ends_at', 'string', 'Fim do teste gratuito, ISO 8601 UTC; null quando o status é active', nullable: true)]
    #[ResponseField('data.clinic.access.deletion_at', 'string', 'Data da eliminação definitiva, ISO 8601 UTC; preenchida só quando o status é trial_expired', nullable: true)]
    #[ResponseField('data.setup_tour_completed_at', 'string', 'Quando o usuário concluiu o tour de configuração, ISO 8601 UTC; null enquanto não concluiu', nullable: true)]
    public function show(Request $request): UserResource
    {
        $user = $request->user()->load('clinic');

        return (new UserResource($user))
            ->withClinicAccess($user->clinic === null ? null : $this->trials->accessOf($user->clinic));
    }
}
