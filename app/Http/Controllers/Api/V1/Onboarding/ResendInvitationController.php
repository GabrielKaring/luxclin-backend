<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Onboarding;

use App\Http\Controllers\Controller;
use App\Http\Requests\Onboarding\ResendInvitationRequest;
use App\Services\Clinic\ClinicOnboardingService;
use Illuminate\Http\JsonResponse;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Unauthenticated;

#[Group('Onboarding', 'Cadastro da clínica a partir do link do convite')]
#[Unauthenticated]
class ResendInvitationController extends Controller
{
    public function __construct(
        private readonly ClinicOnboardingService $onboarding,
    ) {}

    #[Endpoint('Reenviar convite', 'Emite um link novo para o owner cujo cadastro não foi concluído')]
    public function __invoke(ResendInvitationRequest $request): JsonResponse
    {
        $this->onboarding->resendInvitation($request->validated('email'));

        return response()->json([
            'data' => ['message' => 'Se houver um cadastro pendente para este e-mail, o link foi reenviado.'],
        ]);
    }
}
