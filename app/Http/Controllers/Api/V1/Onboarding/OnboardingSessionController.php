<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Onboarding;

use App\Http\Controllers\Controller;
use App\Http\Requests\Onboarding\OpenInvitationRequest;
use App\Services\Clinic\ClinicOnboardingService;
use Illuminate\Http\JsonResponse;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Unauthenticated;

#[Group('Onboarding', 'Cadastro da clínica a partir do link do convite')]
#[Unauthenticated]
class OnboardingSessionController extends Controller
{
    public function __construct(
        private readonly ClinicOnboardingService $onboarding,
    ) {}

    #[Endpoint('Abrir convite', 'Troca o link do convite, ou o da confirmação do cadastro público, por uma sessão e informa o passo atual do cadastro. Na confirmação, cria antes a clínica em teste gratuito com o owner')]
    public function __invoke(OpenInvitationRequest $request): JsonResponse
    {
        $session = $this->onboarding->openInvitation($request->validated('token'));

        return response()->json([
            'data' => [...$session->tokens, 'step' => $session->step],
        ]);
    }
}
