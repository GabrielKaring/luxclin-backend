<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Billing;

use App\Enums\PlanModule;
use App\Http\Controllers\Controller;
use App\Http\Requests\Billing\CancelSubscriptionRequest;
use App\Http\Requests\Billing\ChangeSubscriptionPlanRequest;
use App\Http\Requests\Billing\StartCheckoutRequest;
use App\Http\Resources\BillingSubscriptionResource;
use App\Http\Resources\ScheduledPlanChangeResource;
use App\Http\Resources\SellablePlanResource;
use App\Services\Billing\BillingCatalogService;
use App\Services\Billing\BillingSubscriptionService;
use App\Services\Billing\CheckoutService;
use App\Services\Billing\PlanChangeService;
use App\Services\Billing\SubscriptionCancellationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;
use Knuckles\Scribe\Attributes\ResponseField;

#[Group('Assinatura', 'Planos, checkout e assinatura da clínica. Só o owner (permissão billing.manage); fica de fora dos bloqueios por falta de pagamento, para a clínica conseguir regularizar')]
class BillingController extends Controller
{
    private const PERIOD_END_EXAMPLE = '2026-11-13T12:00:00.000000Z';

    private const FIRST_PAYMENT_EXAMPLE = '2026-10-13T12:16:09.000000Z';

    private const WITHOUT_PERMISSION = 'sem billing.manage';

    private const VALIDATION_MESSAGE = 'Os dados fornecidos são inválidos.';

    private const CHECKOUT_RATE_LIMIT = 'O mesmo teto do checkout, somado com ele: 5 por minuto e 30 por hora por usuário. O cabeçalho Retry-After diz quantos segundos esperar.';

    private const OBJECT_LIST = 'object[]';

    private const TOO_MANY_REQUESTS = ['error' => true, 'code' => 'TOO_MANY_REQUESTS', 'message' => 'Muitas tentativas. Aguarde alguns instantes e tente de novo.'];

    private const FORBIDDEN = ['error' => true, 'code' => 'FORBIDDEN', 'message' => 'Acesso negado.'];

    private const UNAVAILABLE = ['error' => true, 'code' => 'SERVICE_UNAVAILABLE', 'message' => 'O pagamento está indisponível no momento. Tente novamente em instantes.'];

    private const SUBSCRIPTION = ['data' => [
        'plan' => 'profissional',
        'interval' => 'monthly',
        'status' => 'active',
        'current_period_end' => self::PERIOD_END_EXAMPLE,
        'cancel_at_period_end' => true,
        'scheduled_change' => ['plan' => 'essencial', 'interval' => 'monthly', 'effective_at' => self::PERIOD_END_EXAMPLE],
        'payments' => [['paid_at' => self::FIRST_PAYMENT_EXAMPLE, 'amount_cents' => 17700, 'method' => 'card', 'receipt_url' => 'https://app.abacatepay.com/receipt/bill_3nd6qP0D6W1XT4S3pMWC2MeG', 'reversal' => null]],
        'pending_checkout' => ['checkout_url' => 'https://app.abacatepay.com/pay/bill_YtbD6MYD2SxbRFqkDGWEwwbZ', 'plan' => 'profissional', 'interval' => 'annual', 'created_at' => '2026-10-13T12:17:17.000000Z'],
    ]];

    private const SCHEDULED_CHANGE_UNDONE = ['data' => [
        'plan' => 'profissional',
        'interval' => 'monthly',
        'status' => 'active',
        'current_period_end' => self::PERIOD_END_EXAMPLE,
        'cancel_at_period_end' => false,
        'scheduled_change' => null,
        'payments' => [['paid_at' => self::FIRST_PAYMENT_EXAMPLE, 'amount_cents' => 17700, 'method' => 'card', 'receipt_url' => null, 'reversal' => null]],
        'pending_checkout' => ['checkout_url' => 'https://app.abacatepay.com/pay/bill_YtbD6MYD2SxbRFqkDGWEwwbZ', 'plan' => 'profissional', 'interval' => 'annual', 'created_at' => '2026-10-20T12:17:17.000000Z'],
    ]];

    private const CANCELED = ['data' => [
        'plan' => 'profissional',
        'interval' => 'monthly',
        'status' => 'active',
        'current_period_end' => '2026-12-27T12:00:00.000000Z',
        'cancel_at_period_end' => true,
        'scheduled_change' => ['plan' => 'essencial', 'interval' => 'monthly', 'effective_at' => '2026-11-27T12:00:00.000000Z'],
        'payments' => [
            ['paid_at' => '2026-11-13T12:00:04.000000Z', 'amount_cents' => 12700, 'method' => 'card', 'receipt_url' => null, 'reversal' => null],
            ['paid_at' => self::FIRST_PAYMENT_EXAMPLE, 'amount_cents' => 17700, 'method' => 'card', 'receipt_url' => null, 'reversal' => null],
        ],
        'pending_checkout' => null,
    ]];

    private const FIELD_PLAN = 'Plano efetivo, o mesmo do plan.code do /me: essencial, profissional ou premium. O plano menor que a renovação já cobrou vale a partir de scheduled_change.effective_at';

    private const FIELD_INTERVAL = 'Ciclo da assinatura: monthly ou annual; null sem assinatura e na concessão manual sem ciclo';

    private const FIELD_STATUS = 'O mesmo access.status do /me: trial, trial_expired, active, past_due, suspended, canceled ou blocked';

    private const FIELD_PERIOD_END = 'Fim do período pago, ISO 8601 UTC. Não muda ao longo da régua: fica no passado em past_due, suspended, canceled e blocked. null sem assinatura e na assinatura sem data de fim';

    private const FIELD_CANCEL_AT_PERIOD_END = 'A assinatura foi cancelada antes do fim do período pago e vale até current_period_end; continua true depois do fim. false quando o gateway desistiu da cobrança depois das tentativas (a clínica segue a régua do atraso: past_due, suspended, blocked)';

    private const FIELD_SCHEDULED_CHANGE = 'Troca de plano agendada, com plan, interval e effective_at; null sem troca agendada e depois que o plano menor já cobrado passa a valer';

    private const FIELD_SCHEDULED_PLAN = 'Plano que passa a valer: essencial, profissional ou premium';

    private const FIELD_SCHEDULED_INTERVAL = 'Ciclo da assinatura depois da troca: monthly ou annual; null sem ciclo';

    private const FIELD_SCHEDULED_EFFECTIVE_AT = 'Quando a troca vale, ISO 8601 UTC. Plano menor: o fim do período pago no plano atual (current_period_end); depois que a renovação já cobrou o plano menor, current_period_end passa a ser o fim do período seguinte e effective_at fica no fim do anterior. Plano maior abaixo do mínimo: a próxima cobrança do gateway, que vem antes de current_period_end quando a assinatura tem dias creditados';

    private const FIELD_PAYMENTS = 'Pagamentos confirmados da clínica, do mais recente para o mais antigo, com paid_at (ISO 8601 UTC), amount_cents, method (card ou pix; null quando o gateway não informa), receipt_url (null quando o gateway não emite recibo, como no cartão) e reversal (null, refund quando foi reembolsado ou chargeback quando foi contestado); lista vazia sem pagamento';

    private const FIELD_PENDING_CHECKOUT = 'Checkout aberto e ainda não pago, com checkout_url, plan, interval e created_at (ISO 8601 UTC); null sem checkout pendente';

    public function __construct(
        private readonly BillingCatalogService $catalog,
        private readonly CheckoutService $checkouts,
        private readonly BillingSubscriptionService $subscriptions,
        private readonly PlanChangeService $planChanges,
        private readonly SubscriptionCancellationService $cancellations,
    ) {}

    #[Endpoint('Listar planos à venda', 'Planos que a clínica pode assinar, com os módulos pagos de cada um e os preços por ciclo em centavos. Com o preço de fundadora concedido à clínica, os preços do essencial e do profissional já vêm com ele, salvo quando a clínica está suspensa, cancelada ou bloqueada. recommended marca o plano destacado no fim do teste gratuito, pelo mesmo critério do /me; fora do teste, todos vêm false')]
    #[Response(['data' => [
        ['code' => 'essencial', 'name' => 'Essencial', 'modules' => [], 'recommended' => false, 'prices' => [
            ['interval' => 'monthly', 'amount_cents' => 12700],
            ['interval' => 'annual', 'amount_cents' => 127200],
        ]],
        ['code' => 'profissional', 'name' => 'Profissional', 'modules' => ['financial', 'client_portal'], 'recommended' => true, 'prices' => [
            ['interval' => 'monthly', 'amount_cents' => 17700],
            ['interval' => 'annual', 'amount_cents' => 177600],
        ]],
        ['code' => 'premium', 'name' => 'Premium', 'modules' => ['financial', 'client_portal', 'predictive_analytics'], 'recommended' => false, 'prices' => [
            ['interval' => 'monthly', 'amount_cents' => 49700],
            ['interval' => 'annual', 'amount_cents' => 496800],
        ]],
    ]], status: 200)]
    #[Response(self::FORBIDDEN, status: 403, description: self::WITHOUT_PERMISSION)]
    public function plans(Request $request): JsonResponse
    {
        return response()->json([
            'data' => SellablePlanResource::collection($this->catalog->plansFor($request->user())),
        ]);
    }

    #[Endpoint('Abrir checkout da assinatura', 'Cria no gateway o checkout do plano e ciclo pedidos e devolve a URL de pagamento, para onde o frontend redireciona o owner. Cartão de crédito em uma parcela. Pedir de novo o mesmo plano e ciclo devolve o mesmo checkout pendente; pedir outro descarta o pendente. Com o cancelamento agendado, o checkout reativa a assinatura. Com a assinatura em atraso (past_due, suspended ou blocked), o checkout regulariza: a assinatura nova substitui a antiga, que só é cancelada no gateway depois que a nova é paga. Voltar da página de pagamento não ativa nada: a assinatura só vale depois que o gateway confirma o pagamento')]
    #[Response(['data' => ['checkout_url' => 'https://app.abacatepay.com/pay/bill_3nd6qP0D6W1XT4S3pMWC2MeG']], status: 201)]
    #[Response(self::FORBIDDEN, status: 403, description: self::WITHOUT_PERMISSION)]
    #[Response(['error' => true, 'code' => 'RESOURCE_CONFLICT', 'message' => 'A clínica já tem uma assinatura ativa. Para mudar de plano ou de ciclo, use a troca de plano.', 'suggestions' => []], status: 409, description: 'assinatura paga em dia e sem cancelamento agendado, ou o checkout aberto acabou de ser concluído no gateway')]
    #[Response(['error' => true, 'code' => 'VALIDATION_ERROR', 'message' => self::VALIDATION_MESSAGE, 'details' => ['plan' => ['O valor do campo plano é inválido.']]], status: 422, description: 'plano ou ciclo inválido')]
    #[Response(['error' => true, 'code' => 'VALIDATION_ERROR', 'message' => self::VALIDATION_MESSAGE, 'details' => ['document' => ['Informe o CNPJ da clínica antes de assinar.']]], status: 422, description: 'clínica sem CNPJ')]
    #[Response(self::TOO_MANY_REQUESTS, status: 429, description: 'Teto de 5 por minuto e 30 por hora por usuário. O cabeçalho Retry-After diz quantos segundos esperar.')]
    #[Response(self::UNAVAILABLE, status: 503, description: 'gateway fora do ar, catálogo sem o produto no gateway ou outro checkout da clínica em andamento')]
    public function checkout(StartCheckoutRequest $request): JsonResponse
    {
        $checkout = $this->checkouts->start($request->user(), $request->planCode(), $request->billingInterval());

        return response()->json(['data' => ['checkout_url' => $checkout->url]], 201);
    }

    #[Endpoint('Consultar assinatura', 'Situação da assinatura da clínica e o checkout pendente, sem consultar o gateway. data é null quando a clínica não tem assinatura nem checkout pendente. Sem assinatura e com checkout pendente (teste gratuito, por exemplo), plan e status são os efetivos da clínica e interval e current_period_end vêm null')]
    #[Response(self::SUBSCRIPTION, status: 200)]
    #[Response(self::FORBIDDEN, status: 403, description: self::WITHOUT_PERMISSION)]
    #[ResponseField('data', 'object', 'Assinatura da clínica; null sem assinatura e sem checkout pendente', nullable: true)]
    #[ResponseField('data.plan', 'string', self::FIELD_PLAN)]
    #[ResponseField('data.interval', 'string', self::FIELD_INTERVAL, nullable: true)]
    #[ResponseField('data.status', 'string', self::FIELD_STATUS)]
    #[ResponseField('data.current_period_end', 'string', self::FIELD_PERIOD_END, nullable: true)]
    #[ResponseField('data.cancel_at_period_end', 'boolean', self::FIELD_CANCEL_AT_PERIOD_END)]
    #[ResponseField('data.scheduled_change', 'object', self::FIELD_SCHEDULED_CHANGE, nullable: true)]
    #[ResponseField('data.scheduled_change.plan', 'string', self::FIELD_SCHEDULED_PLAN)]
    #[ResponseField('data.scheduled_change.interval', 'string', self::FIELD_SCHEDULED_INTERVAL, nullable: true)]
    #[ResponseField('data.scheduled_change.effective_at', 'string', self::FIELD_SCHEDULED_EFFECTIVE_AT)]
    #[ResponseField('data.payments', self::OBJECT_LIST, self::FIELD_PAYMENTS)]
    #[ResponseField('data.pending_checkout', 'object', self::FIELD_PENDING_CHECKOUT, nullable: true)]
    public function subscription(Request $request): JsonResponse
    {
        return $this->overview($request);
    }

    #[Endpoint('Verificar pagamento do checkout', 'Confere no gateway o checkout pendente da clínica, pelo mesmo caminho do webhook, e devolve o mesmo corpo do GET /billing/subscription. Corpo vazio. Enquanto o gateway não confirma o pagamento, responde 200 com o pending_checkout ainda preenchido; confirmado, a assinatura já vem ativa e o pending_checkout null. Sem checkout pendente, só devolve a situação. Teto de 3 por minuto e 20 por hora por usuário')]
    #[Response(self::SUBSCRIPTION, status: 200)]
    #[Response(self::FORBIDDEN, status: 403, description: self::WITHOUT_PERMISSION)]
    #[Response(self::TOO_MANY_REQUESTS, status: 429, description: 'Teto de 3 por minuto e 20 por hora por usuário. O cabeçalho Retry-After diz quantos segundos esperar.')]
    #[Response(self::UNAVAILABLE, status: 503, description: 'gateway fora do ar ou resposta do gateway fora do contrato')]
    #[ResponseField('data', 'object', 'O mesmo corpo do GET /billing/subscription; null sem assinatura e sem checkout pendente', nullable: true)]
    public function verify(Request $request): JsonResponse
    {
        $this->checkouts->verify($request->user());

        return $this->overview($request);
    }

    #[Endpoint('Trocar plano ou ciclo da assinatura', 'Troca o plano ou o ciclo da assinatura paga, em dia e sem cancelamento. Upgrade no mesmo ciclo: devolve 201 com o checkout da diferença proporcional aos dias que faltam do período (cartão em uma parcela ou PIX); o plano novo só vale depois que o gateway confirma o pagamento, e a renovação seguinte já sai pelo preço dele. Diferença abaixo de R$ 5: nada é cobrado agora, o upgrade fica agendado para a próxima cobrança do gateway e a resposta é 200 com scheduled_change; effective_at é a data dessa cobrança, que vem antes de current_period_end quando a assinatura tem dias creditados (do teste gratuito ou da troca de ciclo). Plano menor no mesmo ciclo (downgrade): nada é cobrado nem devolvido agora; a resposta é 200 com scheduled_change e lost_modules, os módulos pagos que deixam de valer, para o owner exportar o que precisar antes. O plano menor vale no fim do período pago (effective_at = current_period_end); a cobrança do gateway que paga o período seguinte já sai pelo preço dele, e nenhum dado é apagado. Plano menor com outro ciclo é recusado (422): troque o plano no ciclo atual e o ciclo depois. Mensal para anual: devolve 201 com o checkout do anual, pago na hora; os dias pagos que faltam da mensal são somados ao período anual, e a mensal só é cancelada no gateway depois do anual pago. A troca agendada fica só no Luxclin até a véspera da cobrança do gateway (até 36 horas antes), quando é registrada lá. Até lá, pedir o plano e o ciclo atuais (ou o DELETE /billing/subscription/scheduled-change) desfaz a troca, sem cobrança (200 com scheduled_change null); depois de registrada, e depois de cobrada, o desfazer é recusado (409). Pedir de novo a troca já agendada devolve o mesmo agendamento. Com o plano menor já cobrado à espera do fim do período, qualquer outra troca, inclusive a do mensal para o anual, é recusada (409) até ele valer. Com um upgrade pago ainda não cobrado numa renovação, outra troca de plano é recusada (409) até a renovação. Com a cobrança da renovação vencida e ainda não confirmada pelo gateway (retentativa ou aviso atrasado), a troca para outro plano é recusada (409) até ela ser confirmada ou recusada, ou até passar o prazo das retentativas do gateway. A troca agendada que não chegou ao gateway antes da cobrança fica para depois: o upgrade para a cobrança seguinte e o downgrade para o fim do período que essa cobrança pagou, e effective_at muda junto. Anual para mensal não existe: o caminho é cancelar e assinar o mensal depois. O checkout aberto ocupa o lugar do checkout pendente da clínica: pedir outra troca descarta o anterior')]
    #[Response(['data' => ['checkout_url' => 'https://app.abacatepay.com/pay/bill_cPDWBhntMscejexBTgu2ZKjk', 'amount_cents' => 3450]], status: 201, description: 'upgrade com cobrança da diferença, ou mensal para anual (amount_cents é o preço do anual)')]
    #[Response(['data' => ['scheduled_change' => ['plan' => 'essencial', 'interval' => 'monthly', 'effective_at' => self::PERIOD_END_EXAMPLE], 'lost_modules' => ['financial', 'client_portal']]], status: 200, description: 'downgrade ou upgrade com diferença abaixo de R$ 5, agendados (lost_modules vazio no upgrade); scheduled_change null e lost_modules vazio quando a troca agendada foi desfeita')]
    #[Response(self::FORBIDDEN, status: 403, description: self::WITHOUT_PERMISSION)]
    #[Response(['error' => true, 'code' => 'RESOURCE_CONFLICT', 'message' => 'A clínica não tem assinatura paga para trocar de plano. Para assinar, use o checkout.', 'suggestions' => []], status: 409, description: 'sem assinatura paga pelo gateway, assinatura cancelada ou em atraso, outra troca já agendada, troca agendada já registrada no gateway (véspera da cobrança) ou já cobrada, upgrade pago que ainda não passou por uma renovação, troca pedida com a cobrança da renovação vencida e ainda não confirmada pelo gateway, ou o checkout aberto acabou de ser concluído no gateway')]
    #[Response(['error' => true, 'code' => 'VALIDATION_ERROR', 'message' => self::VALIDATION_MESSAGE, 'details' => ['interval' => ['O plano anual não troca para o mensal. Cancele a assinatura, que segue valendo até o fim do período pago, e assine o mensal depois.']]], status: 422, description: 'anual para mensal ou plano menor com outro ciclo (details.interval), o plano e o ciclo atuais sem troca agendada (details.plan), plano ou ciclo inválido')]
    #[Response(self::TOO_MANY_REQUESTS, status: 429, description: self::CHECKOUT_RATE_LIMIT)]
    #[Response(self::UNAVAILABLE, status: 503, description: 'gateway fora do ar, catálogo sem o produto no gateway ou outro checkout da clínica em andamento')]
    #[ResponseField('data.checkout_url', 'string', 'Só no 201: página de pagamento do gateway, para onde o frontend redireciona o owner')]
    #[ResponseField('data.amount_cents', 'integer', 'Só no 201: valor cobrado agora, em centavos (a diferença do upgrade ou o preço do anual)')]
    #[ResponseField('data.scheduled_change', 'object', 'Só no 200: troca agendada, com plan, interval e effective_at; null quando a troca agendada foi desfeita', nullable: true)]
    #[ResponseField('data.scheduled_change.plan', 'string', 'Plano que passa a valer')]
    #[ResponseField('data.scheduled_change.interval', 'string', 'Ciclo depois da troca: o mesmo da assinatura', nullable: true)]
    #[ResponseField('data.scheduled_change.effective_at', 'string', 'Quando a troca vale, ISO 8601 UTC: o fim do período pago no downgrade; a próxima cobrança do gateway no upgrade abaixo do mínimo')]
    #[ResponseField('data.lost_modules', 'string[]', 'Só no 200: módulos pagos que deixam de valer com a troca (financial, client_portal, predictive_analytics); vazio no upgrade e no desfazer')]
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

    #[Endpoint('Desfazer a troca de plano agendada', 'Desfaz o downgrade ou o upgrade abaixo do mínimo que está agendado, sem cobrança, e devolve o mesmo corpo do GET /billing/subscription, com scheduled_change null. O mesmo que reenviar o plano e o ciclo atuais no POST /billing/subscription/change. Vale até a véspera da cobrança do gateway (36 horas antes), quando a troca é registrada lá; registrada ou já cobrada, não se desfaz mais (409). Sem corpo')]
    #[Response(self::SCHEDULED_CHANGE_UNDONE, status: 200)]
    #[Response(self::FORBIDDEN, status: 403, description: self::WITHOUT_PERMISSION)]
    #[Response(['error' => true, 'code' => 'RESOURCE_CONFLICT', 'message' => 'A assinatura não tem troca de plano agendada.', 'suggestions' => []], status: 409, description: 'sem troca agendada, troca já registrada no gateway (véspera da cobrança) ou já cobrada, sem assinatura paga pelo gateway, assinatura cancelada ou em atraso')]
    #[Response(self::TOO_MANY_REQUESTS, status: 429, description: self::CHECKOUT_RATE_LIMIT)]
    #[Response(self::UNAVAILABLE, status: 503, description: 'outro checkout ou troca da clínica em andamento')]
    #[ResponseField('data', 'object', 'O mesmo corpo do GET /billing/subscription')]
    #[ResponseField('data.plan', 'string', self::FIELD_PLAN)]
    #[ResponseField('data.interval', 'string', self::FIELD_INTERVAL, nullable: true)]
    #[ResponseField('data.status', 'string', self::FIELD_STATUS)]
    #[ResponseField('data.current_period_end', 'string', self::FIELD_PERIOD_END, nullable: true)]
    #[ResponseField('data.cancel_at_period_end', 'boolean', self::FIELD_CANCEL_AT_PERIOD_END)]
    #[ResponseField('data.scheduled_change', 'object', self::FIELD_SCHEDULED_CHANGE, nullable: true)]
    #[ResponseField('data.scheduled_change.plan', 'string', self::FIELD_SCHEDULED_PLAN)]
    #[ResponseField('data.scheduled_change.interval', 'string', self::FIELD_SCHEDULED_INTERVAL, nullable: true)]
    #[ResponseField('data.scheduled_change.effective_at', 'string', self::FIELD_SCHEDULED_EFFECTIVE_AT)]
    #[ResponseField('data.payments', self::OBJECT_LIST, self::FIELD_PAYMENTS)]
    #[ResponseField('data.pending_checkout', 'object', self::FIELD_PENDING_CHECKOUT, nullable: true)]
    public function undoScheduledChange(Request $request): JsonResponse
    {
        $this->planChanges->undoScheduled($request->user());

        return $this->overview($request);
    }

    #[Endpoint('Cancelar a assinatura', 'Cancela a assinatura paga pelo gateway: o gateway para de cobrar na hora, e a clínica segue com acesso total até o fim do período pago (current_period_end); depois fica canceled (só consulta por 30 dias) e então blocked. Nada é devolvido nem apagado. Responde com o mesmo corpo do GET /billing/subscription, com cancel_at_period_end true. A troca agendada é desfeita, salvo o plano menor que a renovação já cobrou, que vale no fim do período como previsto. O checkout aberto (upgrade, troca de ciclo ou regularização) é descartado. Cancelada em atraso (past_due, suspended ou blocked), a clínica segue a régua do atraso e o cancelamento só para as retentativas de cobrança (cancel_at_period_end false). Para voltar, é um checkout novo, com os dias pagos que faltarem creditados. Grava quem pediu, o motivo e o comentário')]
    #[Response(self::CANCELED, status: 200)]
    #[Response(self::FORBIDDEN, status: 403, description: self::WITHOUT_PERMISSION)]
    #[Response(['error' => true, 'code' => 'RESOURCE_CONFLICT', 'message' => 'A assinatura já está cancelada.', 'suggestions' => []], status: 409, description: 'assinatura já cancelada, clínica sem assinatura paga pelo gateway (teste gratuito, concessão manual ou legado), ou o checkout aberto acabou de ser concluído no gateway')]
    #[Response(['error' => true, 'code' => 'VALIDATION_ERROR', 'message' => self::VALIDATION_MESSAGE, 'details' => ['reason' => ['O campo motivo é obrigatório.']]], status: 422, description: 'motivo ausente ou fora da lista, comentário com mais de 1000 caracteres')]
    #[Response(self::TOO_MANY_REQUESTS, status: 429, description: self::CHECKOUT_RATE_LIMIT)]
    #[Response(self::UNAVAILABLE, status: 503, description: 'gateway fora do ar (nada é cancelado) ou outro checkout ou troca da clínica em andamento')]
    #[ResponseField('data', 'object', 'O mesmo corpo do GET /billing/subscription')]
    #[ResponseField('data.plan', 'string', self::FIELD_PLAN)]
    #[ResponseField('data.interval', 'string', self::FIELD_INTERVAL, nullable: true)]
    #[ResponseField('data.status', 'string', self::FIELD_STATUS)]
    #[ResponseField('data.current_period_end', 'string', self::FIELD_PERIOD_END, nullable: true)]
    #[ResponseField('data.cancel_at_period_end', 'boolean', self::FIELD_CANCEL_AT_PERIOD_END)]
    #[ResponseField('data.scheduled_change', 'object', self::FIELD_SCHEDULED_CHANGE, nullable: true)]
    #[ResponseField('data.scheduled_change.plan', 'string', self::FIELD_SCHEDULED_PLAN)]
    #[ResponseField('data.scheduled_change.interval', 'string', self::FIELD_SCHEDULED_INTERVAL, nullable: true)]
    #[ResponseField('data.scheduled_change.effective_at', 'string', self::FIELD_SCHEDULED_EFFECTIVE_AT)]
    #[ResponseField('data.payments', self::OBJECT_LIST, self::FIELD_PAYMENTS)]
    #[ResponseField('data.pending_checkout', 'object', self::FIELD_PENDING_CHECKOUT, nullable: true)]
    public function cancel(CancelSubscriptionRequest $request): JsonResponse
    {
        $this->cancellations->cancel($request->user(), $request->cancellationReason(), $request->comment());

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
