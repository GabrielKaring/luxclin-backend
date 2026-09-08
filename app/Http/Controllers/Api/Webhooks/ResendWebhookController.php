<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Webhooks;

use App\Enums\WebhookSignatureVerdict;
use App\Http\Controllers\Controller;
use App\Services\Mail\BounceRecorder;
use App\Services\Mail\ResendSignatureVerifier;
use App\Services\Mail\WebhookRecipients;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;

#[Group('Sistema', 'Endpoints de sistema e monitoramento')]
class ResendWebhookController extends Controller
{
    #[Endpoint('Webhook de entregabilidade', 'Recebe devolução e reclamação de e-mail do provedor')]
    #[Response(['received' => true], status: 200)]
    #[Response(['error' => true, 'code' => 'INVALID_SIGNATURE', 'message' => 'Assinatura do webhook inválida.'], status: 401)]
    #[Response(['error' => true, 'code' => 'VALIDATION_ERROR', 'message' => 'Os dados fornecidos são inválidos.', 'details' => ['type' => ['O campo type é obrigatório.']]], status: 422)]
    public function __invoke(
        Request $request,
        ResendSignatureVerifier $verifier,
        BounceRecorder $recorder,
        WebhookRecipients $recipientsIn,
    ): JsonResponse {
        $eventId = (string) $request->header('svix-id');
        $payload = $request->getContent();

        $verdict = $verifier->verify($eventId, (string) $request->header('svix-timestamp'), (string) $request->header('svix-signature'), $payload);

        if ($verdict !== WebhookSignatureVerdict::Valid) {
            $this->reportRefusal($request, $eventId, $verdict);

            return response()->json([
                'error' => true,
                'code' => 'INVALID_SIGNATURE',
                'message' => 'Assinatura do webhook inválida.',
            ], 401);
        }

        $event = json_decode($payload, true);

        $data = Validator::make(is_array($event) ? $event : [], [
            'type' => ['required', 'string'],
        ])->validate();

        $recipients = $recipientsIn->extract($eventId, $event['data']['to'] ?? null);

        if ($recipients === []) {
            Log::info('Evento de entregabilidade sem destinatário legível, nada a bloquear.', [
                'event_id' => $eventId,
                'type' => $data['type'],
            ]);

            return response()->json(['received' => true]);
        }

        $bounceType = $event['data']['bounce']['type'] ?? null;

        $recorder->record(
            $eventId,
            $data['type'],
            $recipients,
            is_string($bounceType) ? $bounceType : null,
        );

        return response()->json(['received' => true]);
    }

    private function reportRefusal(Request $request, string $eventId, WebhookSignatureVerdict $verdict): void
    {
        $context = [
            'event_id' => $eventId,
            'ip' => $request->ip(),
        ];

        match ($verdict) {
            WebhookSignatureVerdict::SecretMissing => Log::error(
                'Webhook de entregabilidade recusado: segredo do provedor não configurado.', $context),
            WebhookSignatureVerdict::SecretMalformed => Log::error(
                'Webhook de entregabilidade recusado: segredo do provedor malformado.', $context),
            default => Log::warning(
                'Webhook de entregabilidade recusado: assinatura inválida.', $context),
        };
    }
}
