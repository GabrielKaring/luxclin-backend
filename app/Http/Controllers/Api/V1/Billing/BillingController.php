<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Billing;

use App\Http\Controllers\Controller;
use App\Http\Requests\Billing\StartCheckoutRequest;
use App\Http\Resources\BillingSubscriptionResource;
use App\Http\Resources\SellablePlanResource;
use App\Services\Billing\BillingCatalogService;
use App\Services\Billing\BillingSubscriptionService;
use App\Services\Billing\CheckoutService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;
use Knuckles\Scribe\Attributes\ResponseField;

#[Group('Assinatura', 'Planos, checkout e assinatura da clínica. Só o owner (permissão billing.manage); fica de fora dos bloqueios por falta de pagamento, para a clínica conseguir regularizar')]
class BillingController extends Controller
{
    private const FORBIDDEN = ['error' => true, 'code' => 'FORBIDDEN', 'message' => 'Acesso negado.'];

    private const UNAVAILABLE = ['error' => true, 'code' => 'SERVICE_UNAVAILABLE', 'message' => 'O pagamento está indisponível no momento. Tente novamente em instantes.'];

    private const SUBSCRIPTION = ['data' => [
        'plan' => 'profissional',
        'interval' => 'monthly',
        'status' => 'active',
        'current_period_end' => '2026-11-13T12:00:00.000000Z',
        'cancel_at_period_end' => true,
        'scheduled_change' => ['plan' => 'essencial', 'interval' => 'monthly', 'effective_at' => '2026-11-13T12:00:00.000000Z'],
        'payments' => [['paid_at' => '2026-10-13T12:16:09.000000Z', 'amount_cents' => 24700, 'method' => 'card', 'receipt_url' => 'https://app.abacatepay.com/receipt/bill_3nd6qP0D6W1XT4S3pMWC2MeG', 'reversal' => null]],
        'pending_checkout' => ['checkout_url' => 'https://app.abacatepay.com/pay/bill_YtbD6MYD2SxbRFqkDGWEwwbZ', 'plan' => 'profissional', 'interval' => 'annual', 'created_at' => '2026-10-13T12:17:17.000000Z'],
    ]];

    public function __construct(
        private readonly BillingCatalogService $catalog,
        private readonly CheckoutService $checkouts,
        private readonly BillingSubscriptionService $subscriptions,
    ) {}

    #[Endpoint('Listar planos à venda', 'Planos que a clínica pode assinar, com os módulos pagos de cada um e os preços por ciclo em centavos. O premium ainda não está à venda e não aparece. Com o preço de fundadora concedido à clínica, os preços já vêm com ele, salvo quando a clínica está suspensa, cancelada ou bloqueada. recommended marca o plano destacado no fim do teste gratuito, pelo mesmo critério do /me; fora do teste, todos vêm false')]
    #[Response(['data' => [
        ['code' => 'essencial', 'name' => 'Essencial', 'modules' => [], 'recommended' => false, 'prices' => [
            ['interval' => 'monthly', 'amount_cents' => 14700],
            ['interval' => 'annual', 'amount_cents' => 147000],
        ]],
        ['code' => 'profissional', 'name' => 'Profissional', 'modules' => ['financial', 'client_portal'], 'recommended' => true, 'prices' => [
            ['interval' => 'monthly', 'amount_cents' => 24700],
            ['interval' => 'annual', 'amount_cents' => 247000],
        ]],
    ]], status: 200)]
    #[Response(self::FORBIDDEN, status: 403, description: 'sem billing.manage')]
    public function plans(Request $request): JsonResponse
    {
        return response()->json([
            'data' => SellablePlanResource::collection($this->catalog->plansFor($request->user())),
        ]);
    }

    #[Endpoint('Abrir checkout da assinatura', 'Cria no gateway o checkout do plano e ciclo pedidos e devolve a URL de pagamento, para onde o frontend redireciona o owner. Cartão de crédito em uma parcela. Pedir de novo o mesmo plano e ciclo devolve o mesmo checkout pendente; pedir outro descarta o pendente. Com o cancelamento agendado, o checkout reativa a assinatura. Com a assinatura em atraso (past_due, suspended ou blocked), o checkout regulariza: a assinatura nova substitui a antiga, que só é cancelada no gateway depois que a nova é paga. Voltar da página de pagamento não ativa nada: a assinatura só vale depois que o gateway confirma o pagamento')]
    #[Response(['data' => ['checkout_url' => 'https://app.abacatepay.com/pay/bill_3nd6qP0D6W1XT4S3pMWC2MeG']], status: 201)]
    #[Response(self::FORBIDDEN, status: 403, description: 'sem billing.manage')]
    #[Response(['error' => true, 'code' => 'RESOURCE_CONFLICT', 'message' => 'A clínica já tem uma assinatura ativa. Para mudar de plano ou de ciclo, use a troca de plano.', 'suggestions' => []], status: 409, description: 'assinatura paga em dia e sem cancelamento agendado, ou o checkout aberto acabou de ser concluído no gateway')]
    #[Response(['error' => true, 'code' => 'VALIDATION_ERROR', 'message' => 'Os dados fornecidos são inválidos.', 'details' => ['plan' => ['Este plano ainda não está à venda.']]], status: 422, description: 'plano fora de venda (premium), plano ou ciclo inválido')]
    #[Response(['error' => true, 'code' => 'VALIDATION_ERROR', 'message' => 'Os dados fornecidos são inválidos.', 'details' => ['document' => ['Informe o CNPJ da clínica antes de assinar.']]], status: 422, description: 'clínica sem CNPJ')]
    #[Response(['error' => true, 'code' => 'TOO_MANY_REQUESTS', 'message' => 'Muitas tentativas. Aguarde alguns instantes e tente de novo.'], status: 429, description: 'Teto de 5 por minuto e 30 por hora por usuário. O cabeçalho Retry-After diz quantos segundos esperar.')]
    #[Response(self::UNAVAILABLE, status: 503, description: 'gateway fora do ar, catálogo sem o produto no gateway ou outro checkout da clínica em andamento')]
    public function checkout(StartCheckoutRequest $request): JsonResponse
    {
        $checkout = $this->checkouts->start($request->user(), $request->planCode(), $request->billingInterval());

        return response()->json(['data' => ['checkout_url' => $checkout->url]], 201);
    }

    #[Endpoint('Consultar assinatura', 'Situação da assinatura da clínica e o checkout pendente, sem consultar o gateway. data é null quando a clínica não tem assinatura nem checkout pendente. Sem assinatura e com checkout pendente (teste gratuito, por exemplo), plan e status são os efetivos da clínica e interval e current_period_end vêm null')]
    #[Response(self::SUBSCRIPTION, status: 200)]
    #[Response(self::FORBIDDEN, status: 403, description: 'sem billing.manage')]
    #[ResponseField('data', 'object', 'Assinatura da clínica; null sem assinatura e sem checkout pendente', nullable: true)]
    #[ResponseField('data.plan', 'string', 'Plano efetivo, o mesmo do plan.code do /me: essencial, profissional ou premium')]
    #[ResponseField('data.interval', 'string', 'Ciclo da assinatura: monthly ou annual; null sem assinatura e na concessão manual sem ciclo', nullable: true)]
    #[ResponseField('data.status', 'string', 'O mesmo access.status do /me: trial, trial_expired, active, past_due, suspended, canceled ou blocked')]
    #[ResponseField('data.current_period_end', 'string', 'Fim do período pago, ISO 8601 UTC. Não muda ao longo da régua: fica no passado em past_due, suspended, canceled e blocked. null sem assinatura e na assinatura sem data de fim', nullable: true)]
    #[ResponseField('data.cancel_at_period_end', 'boolean', 'A assinatura foi cancelada antes do fim do período pago e vale até current_period_end; continua true depois do fim. false quando o gateway desistiu da cobrança depois do fim (a clínica segue a régua do atraso: past_due, suspended, blocked)')]
    #[ResponseField('data.scheduled_change', 'object', 'Troca de plano agendada para o fim do período, com plan, interval (null sem ciclo) e effective_at (ISO 8601 UTC); null sem troca agendada', nullable: true)]
    #[ResponseField('data.payments', 'object[]', 'Pagamentos confirmados da clínica, do mais recente para o mais antigo, com paid_at (ISO 8601 UTC), amount_cents, method (card ou pix; null quando o gateway não informa), receipt_url (null quando o gateway não emite recibo, como no cartão) e reversal (null, refund quando foi reembolsado ou chargeback quando foi contestado); lista vazia sem pagamento')]
    #[ResponseField('data.pending_checkout', 'object', 'Checkout aberto e ainda não pago, com checkout_url, plan, interval e created_at (ISO 8601 UTC); null sem checkout pendente', nullable: true)]
    public function subscription(Request $request): JsonResponse
    {
        return $this->overview($request);
    }

    #[Endpoint('Verificar pagamento do checkout', 'Confere no gateway o checkout pendente da clínica, pelo mesmo caminho do webhook, e devolve o mesmo corpo do GET /billing/subscription. Corpo vazio. Enquanto o gateway não confirma o pagamento, responde 200 com o pending_checkout ainda preenchido; confirmado, a assinatura já vem ativa e o pending_checkout null. Sem checkout pendente, só devolve a situação. Teto de 3 por minuto e 20 por hora por usuário')]
    #[Response(self::SUBSCRIPTION, status: 200)]
    #[Response(self::FORBIDDEN, status: 403, description: 'sem billing.manage')]
    #[Response(['error' => true, 'code' => 'TOO_MANY_REQUESTS', 'message' => 'Muitas tentativas. Aguarde alguns instantes e tente de novo.'], status: 429, description: 'Teto de 3 por minuto e 20 por hora por usuário. O cabeçalho Retry-After diz quantos segundos esperar.')]
    #[Response(self::UNAVAILABLE, status: 503, description: 'gateway fora do ar ou resposta do gateway fora do contrato')]
    #[ResponseField('data', 'object', 'O mesmo corpo do GET /billing/subscription; null sem assinatura e sem checkout pendente', nullable: true)]
    public function verify(Request $request): JsonResponse
    {
        $this->checkouts->verify($request->user());

        return $this->overview($request);
    }

    private function overview(Request $request): JsonResponse
    {
        $overview = $this->subscriptions->overviewOf($request->user());

        return response()->json([
            'data' => $overview === null ? null : new BillingSubscriptionResource($overview),
        ]);
    }
}
