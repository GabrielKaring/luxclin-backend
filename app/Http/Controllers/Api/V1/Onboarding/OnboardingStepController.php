<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Onboarding;

use App\Http\Controllers\Controller;
use App\Http\Requests\Onboarding\SetOnboardingClinicRequest;
use App\Http\Requests\Onboarding\SetOnboardingPasswordRequest;
use App\Http\Requests\Onboarding\SetOnboardingPreferencesRequest;
use App\Http\Requests\Onboarding\SetOnboardingProfileRequest;
use App\Models\Clinic;
use App\Services\Clinic\ClinicOnboardingService;
use Illuminate\Http\JsonResponse;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;

#[Group('Onboarding', 'Cadastro da clínica a partir do link do convite')]
class OnboardingStepController extends Controller
{
    public function __construct(
        private readonly ClinicOnboardingService $onboarding,
    ) {}

    #[Endpoint('Definir senha do owner', 'Primeiro passo do cadastro: a senha do owner')]
    public function password(SetOnboardingPasswordRequest $request): JsonResponse
    {
        return $this->stepResponse(
            $this->onboarding->setPassword($request->user(), $request->validated('password'))
        );
    }

    #[Endpoint('Dados do owner', 'Segundo passo: nome, CPF e telefone de quem opera a clínica')]
    public function profile(SetOnboardingProfileRequest $request): JsonResponse
    {
        return $this->stepResponse(
            $this->onboarding->setProfile($request->user(), $request->validated())
        );
    }

    #[Endpoint('Dados da clínica', 'Terceiro passo: razão social, CNPJ, telefone e endereço')]
    public function clinic(SetOnboardingClinicRequest $request): JsonResponse
    {
        return $this->stepResponse(
            $this->onboarding->setClinicData($request->user(), $request->validated())
        );
    }

    #[Endpoint('Preferências', 'Último passo: fuso, janela de funcionamento e remuneração por comissão')]
    public function preferences(SetOnboardingPreferencesRequest $request): JsonResponse
    {
        return $this->stepResponse(
            $this->onboarding->setPreferences($request->user(), $request->validated())
        );
    }

    private function stepResponse(Clinic $clinic): JsonResponse
    {
        return response()->json([
            'data' => [
                'step' => $clinic->onboarding_step,
                'completed' => $clinic->onboarding_step->isCompleted(),
            ],
        ]);
    }
}
