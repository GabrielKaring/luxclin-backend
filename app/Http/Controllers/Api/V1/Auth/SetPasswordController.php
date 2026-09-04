<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\SetPasswordRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;
use Knuckles\Scribe\Attributes\Unauthenticated;

#[Group('Autenticação', 'Endpoints de autenticação via OAuth2 Proxy')]
class SetPasswordController extends Controller
{
    #[Endpoint('Definir senha', 'Define a senha no primeiro acesso, a partir do token do convite enviado por e-mail')]
    #[Unauthenticated]
    #[Response(['message' => 'Senha definida com sucesso.'], status: 200)]
    #[Response(['error' => true, 'code' => 'VALIDATION_ERROR', 'message' => 'Os dados fornecidos são inválidos.', 'details' => ['token' => ['Link inválido ou expirado. Solicite um novo convite.']]], status: 422, description: 'Token de convite já usado, expirado ou de outro e-mail.')]
    public function __invoke(SetPasswordRequest $request): JsonResponse
    {
        $status = Password::broker('invites')->reset(
            $request->validated(),
            function ($user, string $password): void {
                $user->forceFill([
                    'password' => Hash::make($password),
                    'email_verified_at' => now(),
                ])->save();
            }
        );

        if ($status !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages([
                'token' => ['Link inválido ou expirado. Solicite um novo convite.'],
            ]);
        }

        return response()->json(['message' => 'Senha definida com sucesso.']);
    }
}
