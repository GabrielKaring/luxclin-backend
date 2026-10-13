<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Billing;

use App\Enums\PlanModule;
use App\Http\Controllers\Controller;
use App\Http\Requests\Billing\ChangeSubscriptionPlanRequest;
use App\Http\Requests\Billing\StartCheckoutRequest;
use App\Http\Resources\BillingSubscriptionResource;
use App\Http\Resources\ScheduledPlanChangeResource;
use App\Http\Resources\SellablePlanResource;
use App\Services\Billing\BillingCatalogService;
use App\Services\Billing\BillingSubscriptionService;
use App\Services\Billing\CheckoutService;
use App\Services\Billing\PlanChangeService;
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
        private readonly PlanChangeService $planChanges,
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
    #[ResponseField('data.scheduled_change', 'object', 'Troca de plano agendada, com plan, interval (null sem ciclo) e effective_at (ISO 8601 UTC): a data da próxima cobrança do gateway, que vem antes de current_period_end quando a assinatura tem dias creditados; null sem troca agendada', nullable: true)]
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

    #[Endpoint('Trocar plano ou ciclo da assinatura', 'Troca o plano ou o ciclo da assinatura paga, em dia e sem cancelamento. Upgrade no mesmo ciclo: devolve 201 com o checkout da diferença proporcional aos dias que faltam do período (cartão em uma parcela ou PIX); o plano novo só vale depois que o gateway confirma o pagamento, e a renovação seguinte já sai pelo preço dele. Diferença abaixo de R$ 5: nada é cobrado agora, o upgrade fica agendado para a próxima cobrança do gateway e a resposta é 200 com scheduled_change; effective_at é a data dessa cobrança, que vem antes de current_period_end quando a assinatura tem dias creditados (do teste gratuito ou da troca de ciclo). Mensal para anual: devolve 201 com o checkout do anual, pago na hora; os dias pagos que faltam da mensal são somados ao período anual, e a mensal só é cancelada no gateway depois do anual pago. A troca agendada fica só no Luxclin até a véspera da cobrança (até 36 horas antes), quando é registrada no gateway. Até lá, pedir o plano e o ciclo atuais desfaz a troca, sem cobrança (200 com scheduled_change null); depois, o desfazer é recusado (409). Com um upgrade pago ainda não cobrado numa renovação, outra troca de plano é recusada (409) até a renovação. Com a cobrança da renovação vencida e ainda não confirmada pelo gateway (retentativa ou aviso atrasado), o upgrade é recusado (409) até ela ser confirmada ou recusada, ou até passar o prazo das retentativas do gateway. A troca agendada que não chegou ao gateway antes da cobrança fica para a cobrança seguinte, e effective_at passa a ser a data dela. Anual para mensal não existe: o caminho é cancelar e assinar o mensal depois. O checkout aberto ocupa o lugar do checkout pendente da clínica: pedir outra troca descarta o anterior')]
    #[Response(['data' => ['checkout_url' => 'https://app.abacatepay.com/pay/bill_cPDWBhntMscejexBTgu2ZKjk', 'amount_cents' => 3450]], status: 201, description: 'upgrade com cobrança da diferença, ou mensal para anual (amount_cents é o preço do anual)')]
    #[Response(['data' => ['scheduled_change' => ['plan' => 'profissional', 'interval' => 'monthly', 'effective_at' => '2026-11-13T12:00:00.000000Z'], 'lost_modules' => []]], status: 200, description: 'upgrade com diferença abaixo de R$ 5, agendado para a renovação; scheduled_change null quando a troca agendada foi desfeita')]
    #[Response(self::FORBIDDEN, status: 403, description: 'sem billing.manage')]
    #[Response(['error' => true, 'code' => 'RESOURCE_CONFLICT', 'message' => 'A clínica não tem assinatura paga para trocar de plano. Para assinar, use o checkout.', 'suggestions' => []], status: 409, description: 'sem assinatura paga pelo gateway, assinatura cancelada ou em atraso, troca para plano menor (ainda indisponível), outra troca já agendada, troca agendada já registrada no gateway (véspera da cobrança), upgrade pago que ainda não passou por uma renovação, upgrade pedido com a cobrança da renovação vencida e ainda não confirmada pelo gateway, ou o checkout aberto acabou de ser concluído no gateway')]
    #[Response(['error' => true, 'code' => 'VALIDATION_ERROR', 'message' => 'Os dados fornecidos são inválidos.', 'details' => ['interval' => ['O plano anual não troca para o mensal. Cancele a assinatura, que segue valendo até o fim do período pago, e assine o mensal depois.']]], status: 422, description: 'anual para mensal (details.interval), o plano e o ciclo atuais sem troca agendada (details.plan), plano fora de venda (premium), plano ou ciclo inválido')]
    #[Response(['error' => true, 'code' => 'TOO_MANY_REQUESTS', 'message' => 'Muitas tentativas. Aguarde alguns instantes e tente de novo.'], status: 429, description: 'O mesmo teto do checkout, somado com ele: 5 por minuto e 30 por hora por usuário. O cabeçalho Retry-After diz quantos segundos esperar.')]
    #[Response(self::UNAVAILABLE, status: 503, description: 'gateway fora do ar, catálogo sem o produto no gateway ou outro checkout da clínica em andamento')]
    #[ResponseField('data.checkout_url', 'string', 'Só no 201: página de pagamento do gateway, para onde o frontend redireciona o owner')]
    #[ResponseField('data.amount_cents', 'integer', 'Só no 201: valor cobrado agora, em centavos (a diferença do upgrade ou o preço do anual)')]
    #[ResponseField('data.scheduled_change', 'object', 'Só no 200: troca agendada para a próxima cobrança do gateway, com plan, interval e effective_at (ISO 8601 UTC, a data dessa cobrança); null quando a troca agendada foi desfeita', nullable: true)]
    #[ResponseField('data.lost_modules', 'string[]', 'Só no 200: módulos pagos que deixam de valer com a troca (financial, client_portal, predictive_analytics); vazio no upgrade')]
    public function change(ChangeSubscriptionPlanRequest $request): JsonResponse
    {
        $result = $this->planChanges->change($request->user(), $request->planCode(), $request->billingInterval());

        if ($result->checkout !== null) {
            return response()->json(['data' => [
                'checkout_url' => $result->checkout->url,
                'amount_cents' => $result->checkout->amount_cents,
            ]], 201);
        }

        return response()->json(['data' => [
            'scheduled_change' => $result->scheduledChange === null
                ? null
                : (new ScheduledPlanChangeResource($result->scheduledChange))->resolve($request),
            'lost_modules' => array_map(fn (PlanModule $module): string => $module->value, $result->lostModules),
        ]]);
    }

    private function overview(Request $request): JsonResponse
    {
        $overview = $this->subscriptions->overviewOf($request->user());

        return response()->json([
            'data' => $overview === null ? null : new BillingSubscriptionResource($overview),
        ]);
    }
}
