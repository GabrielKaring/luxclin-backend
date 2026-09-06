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

/**
 * Recebe os eventos de entregabilidade do Resend.
 *
 * A rota é pública e fica fora do `/v1`: o `/v1` versiona o contrato com o
 * cliente da API, e a versão deste payload quem dita é o provedor. Quem
 * autentica é a assinatura, não sessão.
 *
 * Evento com assinatura válida responde **200 mesmo quando é ignorado**: 4xx em
 * evento legítimo faz o provedor reentregar em laço e não conserta nada.
 *
 * A validação do corpo é feita aqui, e não em `FormRequest`, por causa da
 * ordem: `FormRequest` valida antes de o controller rodar, e trocar o 401 da
 * assinatura por um 422 revelaria a forma esperada do payload a quem não
 * assina. Verificar primeiro, validar depois.
 */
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

        // Os dados vêm dos bytes que acabaram de ser verificados, e não da
        // árvore que o framework converteu: assim não há distância entre o que
        // foi assinado e o que é lido.
        $event = json_decode($payload, true);

        // Só o que não pode ser evento legítimo é recusado: corpo que não é
        // objeto ou sem tipo. Destinatário em forma inesperada **não** vira
        // 422, porque 4xx em evento legítimo faz o provedor reentregar em laço,
        // e é o próprio D7 desta rota; ele é descartado com registro.
        $data = Validator::make(is_array($event) ? $event : [], [
            'type' => ['required', 'string'],
        ])->validate();

        // Daqui para baixo a leitura é do corpo já verificado e já validado como
        // objeto pelo `validate()` acima, então acessar as chaves direto é seguro.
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

    /**
     * Recusa é sinal, não ruído: rajada de 401 aqui é a forma que uma tentativa
     * de forjar bloqueio tomaria, e o segredo ausente produz a mesma resposta
     * por outro motivo. O segredo nunca é ecoado.
     */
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
                'Webhook de entregabilidade recusado: segredo do provedor sem o prefixo esperado.', $context),
            default => Log::warning(
                'Webhook de entregabilidade recusado: assinatura inválida.', $context),
        };
    }
}
