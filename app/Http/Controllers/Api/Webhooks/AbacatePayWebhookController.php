<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Webhooks;

use App\Enums\WebhookSignatureVerdict;
use App\Http\Controllers\Controller;
use App\Services\Billing\AbacatePay\AbacatePaySignatureVerifier;
use App\Services\Billing\AbacatePay\AbacatePayWebhookService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Knuckles\Scribe\Attributes\BodyParam;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Header;
use Knuckles\Scribe\Attributes\QueryParam;
use Knuckles\Scribe\Attributes\Response;
use Knuckles\Scribe\Attributes\Unauthenticated;

#[Group('Sistema', 'Endpoints de sistema e monitoramento')]
class AbacatePayWebhookController extends Controller
{
    private const SECRET_PARAMETER = 'webhookSecret';

    private const SIGNATURE_HEADER = 'X-Webhook-Signature';

    #[Endpoint('Webhook do gateway de pagamento', 'Recebe os eventos da AbacatePay. O segredo na query prova a origem e a assinatura HMAC-SHA256 do corpo bruto prova a integridade. Nenhum evento ativa nada sozinho: o pagamento é conferido no gateway antes de qualquer efeito. Cada evento é guardado uma vez pelo id; status diz o que foi feito com ele (processed, ignored, unmatched, rejected). Trata ativação, renovação, falha de cobrança e cancelamento da assinatura; reembolso e contestação respondem 200 ignored e avisam o operador; os demais tipos respondem 200 ignored. 503 pede ao gateway que reentregue: segredo não configurado, gateway fora do ar ou pagamento ou cancelamento ainda não confirmado na leitura do gateway')]
    #[Unauthenticated]
    #[QueryParam('webhookSecret', 'string', 'Segredo do webhook cadastrado no gateway.', required: true, example: 'segredo-do-webhook')]
    #[Header('X-Webhook-Signature', 'mNvmGy0ezNYaJrbF3CQDXdCPwDKLBM/EGhxQAmgTvYk=')]
    #[BodyParam('id', 'string', 'Id do evento no gateway.', required: true, example: 'log_DbkDeR52yn0JNFMbaQFPD0sN')]
    #[BodyParam('event', 'string', 'Tipo do evento.', required: true, example: 'subscription.completed')]
    #[BodyParam('devMode', 'boolean', 'Evento do ambiente de testes do gateway.', required: true, example: false)]
    #[BodyParam('data', 'object', 'Objetos do evento (checkout, subscription, customer, payment).', required: true, example: ['checkout' => ['id' => 'bill_3nd6qP0D6W1XT4S3pMWC2MeG'], 'subscription' => ['id' => 'subs_CG3AfeTHwpng5X6mGjhjRM3Q']])]
    #[Response(['received' => true, 'status' => 'processed'], status: 200)]
    #[Response(['error' => true, 'code' => 'INVALID_SIGNATURE', 'message' => 'Assinatura do webhook inválida.'], status: 401, description: 'segredo ou assinatura do corpo inválidos')]
    #[Response(['error' => true, 'code' => 'VALIDATION_ERROR', 'message' => 'Os dados fornecidos são inválidos.', 'details' => ['event' => ['O campo event é obrigatório.']]], status: 422)]
    #[Response(['error' => true, 'code' => 'TOO_MANY_REQUESTS', 'message' => 'Muitas tentativas. Aguarde alguns instantes e tente de novo.'], status: 429, description: 'Teto de 120 por minuto por IP.')]
    #[Response(['error' => true, 'code' => 'SERVICE_UNAVAILABLE', 'message' => 'O pagamento está indisponível no momento. Tente novamente em instantes.'], status: 503, description: 'segredo não configurado, gateway fora do ar ou pagamento ou cancelamento ainda não confirmado pelo gateway')]
    public function __invoke(Request $request, AbacatePaySignatureVerifier $verifier, AbacatePayWebhookService $webhooks): JsonResponse
    {
        $secret = $this->takeSecret($request);
        $payload = $request->getContent();
        $verdict = $verifier->verify($secret, (string) $request->header(self::SIGNATURE_HEADER), $payload);

        return match ($verdict) {
            WebhookSignatureVerdict::Valid => $this->receive($payload, $webhooks),
            WebhookSignatureVerdict::SecretMissing,
            WebhookSignatureVerdict::SecretMalformed => $this->notConfigured($request, $webhooks),
            WebhookSignatureVerdict::Invalid => $this->refuse($request, $webhooks),
        };
    }

    // O segredo sai da requisição antes de qualquer log ou relatório de erro que leia a URL.
    private function takeSecret(Request $request): string
    {
        $secret = $request->query(self::SECRET_PARAMETER);

        $request->query->remove(self::SECRET_PARAMETER);
        $request->server->set('QUERY_STRING', http_build_query($request->query->all()));

        return is_string($secret) ? $secret : '';
    }

    private function receive(string $payload, AbacatePayWebhookService $webhooks): JsonResponse
    {
        $event = json_decode($payload, true);

        Validator::make(is_array($event) ? $event : [], [
            'id' => ['required', 'string', 'max:100'],
            'event' => ['required', 'string', 'max:100'],
            'devMode' => ['required', 'boolean:strict'],
            'data' => ['required', 'array'],
        ])->validate();

        return response()->json([
            'received' => true,
            'status' => $webhooks->handle($event)->value,
        ]);
    }

    private function notConfigured(Request $request, AbacatePayWebhookService $webhooks): JsonResponse
    {
        Log::error('Webhook do gateway de pagamento recusado: segredo do webhook ou chave pública não configurados.', [
            'ip' => $request->ip(),
        ]);

        $webhooks->reportNotConfigured();

        return response()->json([
            'error' => true,
            'code' => 'SERVICE_UNAVAILABLE',
            'message' => 'O pagamento está indisponível no momento. Tente novamente em instantes.',
        ], 503);
    }

    private function refuse(Request $request, AbacatePayWebhookService $webhooks): JsonResponse
    {
        Log::warning('Webhook do gateway de pagamento recusado: segredo ou assinatura do corpo inválidos.', [
            'ip' => $request->ip(),
        ]);

        $webhooks->reportRefused();

        return response()->json([
            'error' => true,
            'code' => 'INVALID_SIGNATURE',
            'message' => 'Assinatura do webhook inválida.',
        ], 401);
    }
}
