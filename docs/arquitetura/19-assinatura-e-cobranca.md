# 19. Assinatura e cobrança: planos, régua de acesso e o gateway

A clínica assina um plano pelo checkout da AbacatePay, é cobrada sozinha a cada ciclo, troca de plano
e cancela pela própria API. O backend decide duas coisas pela assinatura local: **o nível de acesso**
(escreve, só consulta ou está bloqueada) e **os módulos** que a clínica usa. Nenhum dado é apagado por
falta de pagamento: a régua termina em bloqueio, nunca em eliminação.

Este documento cobre o catálogo e os módulos, a régua de acesso, o checkout, o webhook, o ciclo de vida
da assinatura, as trocas de plano, o cancelamento, os e-mails e os riscos aceitos. O teste gratuito, que
vem antes da assinatura, está no [documento 18](18-teste-gratuito-ciclo-de-vida.md). Variáveis de
ambiente, registro do webhook, scheduler e o runbook dos comandos do operador estão em
[`docs/deploy.md`](../deploy.md).

## Planos e módulos

Três planos (`App\Enums\PlanCode`) e três módulos pagos (`App\Enums\PlanModule`):

| Plano | Módulos |
|---|---|
| `essencial` | nenhum |
| `profissional` | `financial`, `client_portal` |
| `premium` | `financial`, `client_portal`, `predictive_analytics` |

Os três estão à venda. O `PlanCode::isSellable` e a regra `PlanOnSale` continuam como a guarda de um plano
que saia de venda: o checkout e a troca recusam esse plano com `422` em `details.plan`.

- **`financial`**: comissões, relatórios financeiros, exportações financeiras, o extrato de comissões do
  profissional, o faturamento e o valor das faltas do mês no painel, e a comissão do dia e a do mês no
  painel do profissional (`today.commission_amount` e `month.commission_amount`, nulas sem o módulo).
- **`client_portal`**: o autocadastro público do portal, as rotas autenticadas do paciente (perfil,
  agenda, histórico) e a fila de pedidos de vínculo do portal da equipe (`/portal-link-requests`). A LGPD do titular fica fora do módulo: os pedidos de privacidade não dependem de
  plano.
- **`predictive_analytics`**: `/analytics` e a materialização da feature store (`ml:build-features`).

O que não está na tabela não tem portão de plano. O módulo de uma permissão é o
`PermissionName::planModule()`, com `match` sem `default`: permissão nova obriga a decidir se ela é de
módulo pago.

### O plano efetivo

Quem responde "qual o plano desta clínica" é o `EntitlementService::planOf`:

| Situação da clínica | Plano | `source` |
|---|---|---|
| `trial` ou `trial_expired` | `profissional` | `trial` |
| Com assinatura vigente | o da assinatura | `gateway`, `manual` ou `legacy` |
| Sem assinatura | `essencial` | `null` |

A clínica `active` sem assinatura nenhuma fica no Essencial: esquecer de criar a assinatura não dá
módulo pago de graça. Por isso o `clinic:provision` sem `--trial` e o `clinic:convert-trial` exigem
`--plan` e o prazo (`--until` ou `--indefinite`). A migration
`2026_10_10_000004_grant_legacy_subscriptions_to_active_clinics` deu às clínicas `active` que existiam
uma assinatura `premium` sem data de fim e com `source = legacy`; os seeders de demonstração
(`TestUsersSeeder`, `DemoAgendaSeeder`) concedem uma assinatura manual (`source = manual`) Premium sem
data de fim.

No fim do teste, o plano recomendado (`recommended`) é `profissional` se a clínica gerou comissão ou tem
paciente com conta no portal, e `essencial` caso contrário. Fora do teste ele é nulo.

### A chave `billing.enforce_modules`

Ligada, cada clínica usa só os módulos do plano efetivo. Desligada, toda clínica tem os três. Ela vem
da `BILLING_ENFORCE_MODULES`; ausente, vazia ou com valor que não é booleano, a chave liga só com
`APP_ENV=production`. Esquecer a variável no servidor não libera módulo pago, e declará-la `false` em produção
também não: a trava `deploy:check-config` recusa subir o container (`docs/deploy.md`, seção 14.2).

A chave governa **só os módulos**. A régua de acesso (seção seguinte) vale com ela ligada ou desligada.

### Onde o módulo é cobrado

- **Na rota.** O middleware `plan.module:<módulo>` (`EnsurePlanModule`) roda antes do `permission:` em
  `routes/api/financial.php` inteiro, em `routes/api/analytics.php` e no grupo autenticado do portal.
  Clínica sem o módulo recebe `403 PLAN_UPGRADE_REQUIRED`, qualquer que seja o papel:

  ```json
  {
    "error": true,
    "code": "PLAN_UPGRADE_REQUIRED",
    "message": "Este recurso não faz parte do plano atual da clínica.",
    "module": "financial",
    "required_plan": "profissional"
  }
  ```

  O `RouteAuthorizationArchitectureTest` reprova rota com permissão de módulo pago, ou rota autenticada
  do portal, sem o `plan.module` correspondente antes do `permission:`.
- **No `can()`.** O `User::hasPermissionTo` nega a permissão de módulo fora do plano. Isso cobre o
  `$user->can()` chamado dentro do código, que não passa por middleware.
- **No domínio.** A comissão só nasce com o módulo `financial` e para atendimento com `starts_at` a
  partir de `clinics.financial_module_since`, o início do período contínuo com o módulo. Marca nula com
  o módulo quer dizer que a clínica o tem desde que nasceu. A marca impede que rascunhos antigos,
  finalizados depois de um upgrade, virem comissão de um período que não foi pago. O
  `CommissionService::tracksCommissionIn` é o predicado único de relatório, exportação e extrato. O
  painel devolve `data.today.revenue` e os dois `amount` de `data.month.no_show` nulos sem o módulo. O
  cadastro do portal recusa a clínica sem `client_portal` com a mesma mensagem da clínica sem escrita, o
  job que processa o cadastro confere de novo, e a confirmação responde a recusa genérica dela. O `ml:build-features` só
  materializa clínica com `predictive_analytics` e leitura liberada.
- **Na saída.** O `/me` devolve `data.permissions` sem as permissões de módulo fora do plano. A matriz
  de `/settings/permissions` traz `available` e `required_plan` por módulo, e o PUT recusa com `422` em
  `details.permissions.N` a permissão nova de módulo fora do plano.

**Nada é revogado no banco.** A permissão de módulo fora do plano que um papel já tinha fica gravada
mesmo quando o PUT da matriz a omite, porque a tela reenvia a matriz sem os itens travados. Enquanto o
módulo está fora do plano, essa permissão não pode ser revogada, e volta a valer no instante do
upgrade. O downgrade não destrói a matriz da clínica nem dado nenhum.

## A régua de acesso

O enum `ClinicAccessStatus` ganhou quatro estados além dos do teste:

| Estado | Escreve | Lê | Código da recusa |
|---|---|---|---|
| `active` | sim | sim | — |
| `past_due` | sim | sim | — |
| `suspended` | não | sim | `SUBSCRIPTION_INACTIVE` |
| `canceled` | não | sim | `SUBSCRIPTION_INACTIVE` |
| `blocked` | não | não | `CLINIC_ACCESS_BLOCKED` |

```text
trial ─(14d)─> trial_expired ─(90d)─> eliminação (só quem nunca pagou)
  │                 │
  └──── pagamento ──┴─> active ─(fim do período sem pagamento)─> past_due ─(7d)─> suspended ─(30d)─> blocked
                          │  ▲                                       │               │                │
                          │  └──────── pagamento (renovação ou novo checkout) ───────┴────────────────┘
                          └─(cancelada pelo owner: acesso até o fim)─> canceled ─(30d)─> blocked
```

Os prazos estão em `config/billing.php`: `grace_days` (7) de acesso total depois do fim do período sem
pagamento, e `read_only_days` (30) de somente leitura antes do bloqueio. A cancelada não tem tolerância:
do fim do período pago ela vai direto a `canceled` e, 30 dias depois, a `blocked`.

### O status efetivo vem das datas

O `ClinicAccessService` é a fonte única. Dentro da régua da assinatura o status é calculado na leitura,
a partir de `current_period_end` e `canceled_at` da assinatura vigente, e não do que está gravado em
`clinics.access_status`. Rotina parada não estende acesso de ninguém. O status gravado só diz em que
régua a clínica está (teste ou assinatura); a rotina diária o atualiza e registra a transição na
trilha.

- Assinatura sem `current_period_end` (cortesia ou legado sem data) é `active` indefinida.
- `canceled` vale para a assinatura cancelada **dentro** do período pago (`canceled_at <=
  current_period_end`). Cancelada já em atraso segue a régua do atraso, com a tolerância: o
  cancelamento não encurta o prazo de quem já devia.
- O cancelamento feito pelo gateway por tentativas esgotadas (`max_payment_retries_exceeded`) segue
  sempre a régua do atraso, mesmo quando chega antes do fim local (ver "Dias creditados").

### O `/me`

O bloco `data.clinic.access` ganhou `current_period_end`, `grace_ends_at` e `blocked_at`, além de
`status`, `trial_ends_at` e `deletion_at`. O `/me` responde 200 em todo estado, sem consultar o gateway.
`current_period_end` é o fim do período pago e não muda ao longo da escada. `grace_ends_at` é nulo na
cancelada dentro do período.

Também são novos `data.clinic.plan` (`code`, `interval`, `source`, `modules`, `founder`,
`scheduled_change`, `recommended`) e `data.clinic.billing` (`can_manage`, `contact_name`, o nome do owner
ativo mais antigo). O paciente do portal (`client`) não recebe `plan`, `billing` nem as três datas novas:
a situação comercial da clínica não é dele.

### Os portões de leitura e de escrita

O grupo interno de `routes/api.php` e o grupo autenticado do portal passam por dois middlewares irmãos,
os dois sobre o `ClinicAccessGate`, que calcula o acesso uma vez por requisição:

- **`clinic.readable`** (`EnsureClinicReadable`) recusa todo método quando a clínica está `blocked`;
- **`clinic.writable`** (`EnsureClinicWritable`) recusa o método que não é GET, HEAD ou OPTIONS quando o
  estado não escreve.

A ordem na cadeia é `onboarding.completed`, `clinic.readable`, `clinic.writable`, `plan.module` e
`permission:`. Na clínica bloqueada, quem não tem a permissão da rota recebe `CLINIC_ACCESS_BLOCKED`, e
não `FORBIDDEN`. No portal a cadeia começa pelo `role:client`.

```json
{
  "error": true,
  "code": "SUBSCRIPTION_INACTIVE",
  "message": "A assinatura da clínica não está ativa. Seus dados seguem disponíveis para consulta e exportação até o bloqueio.",
  "status": "suspended",
  "blocked_at": "2026-12-20T12:00:00.000000Z"
}
```

O `CLINIC_ACCESS_BLOCKED` traz só `status`. Para o paciente do portal a recusa tem o mesmo código, mas a
mensagem é neutra ("Portal indisponível no momento. Fale com a clínica.") e o corpo fica só com
`status`.

### O que a clínica bloqueada ainda alcança

| Rota | Por que |
|---|---|
| `routes/api/auth.php`, `GET /me`, `/me/email-change*`, `/me/setup-tour/complete` | Fora do grupo: entrar e descobrir o estado |
| `routes/api/onboarding.php` | Fora do grupo, como no teste vencido ([documento 18](18-teste-gratuito-ciclo-de-vida.md)) |
| `/api/v1/billing/*` | Fora do grupo: consultar a assinatura e pagar |
| `GET /clients` | `withoutMiddleware('clinic.readable')`: a lista para chegar ao PDF de cada cliente. Devolve o `ClientResource` inteiro |
| `GET /clients/{client}/medical-record.pdf` | Exportação do prontuário |
| `GET /financial/export` e `GET /commissions/export` | Exportações financeiras, que continuam sob o `plan.module:financial`: só com o módulo no plano |
| `routes/api/privacy.php` inteiro | Direito do titular não para com a assinatura: fora dos dois portões |

Documentos clínicos, fotos e a linha do tempo do cliente ficam atrás do portão de leitura: a clínica
bloqueada leva o prontuário em PDF, não os anexos.

## Catálogo e preços

`billing_prices` guarda um preço por linha: plano, intervalo (`BillingInterval`: `monthly` ou `annual`),
`amount_cents`, `founder`, `external_id` versionado, `gateway_product_id` e `active`. Dinheiro do
billing é inteiro em centavos. O catálogo atual tem dez preços, todos ativos, e é o que o
`BillingPriceSeeder` cria:

| `external_id` | Centavos (mensal / anual) |
|---|---|
| `luxclin-essencial-mensal-v2` / `-anual-v2` | 12700 / 127200 |
| `luxclin-profissional-mensal-v2` / `-anual-v2` | 17700 / 177600 |
| `luxclin-premium-mensal-v1` / `-anual-v1` | 49700 / 496800 |
| `luxclin-essencial-mensal-fundadora-v2` / `-anual-fundadora-v2` | 6350 / 63600 |
| `luxclin-profissional-mensal-fundadora-v2` / `-anual-fundadora-v2` | 8850 / 88800 |

O Premium não tem preço de fundadora; o desconto dele virá por cupom.

O preço fica travado na assinatura (`billing_price_id` e `amount_cents`): a renovação confere o valor
contra o preço da assinatura, não contra o que o catálogo vende hoje. Mudar preço é criar outra linha
com o sufixo `-vN` seguinte no `external_id` e desativar a anterior; quem já assinou segue no preço
antigo. A versão anterior não é apagada, porque assinaturas, checkouts e pagamentos apontam para ela.

A troca de versão é uma migration condicional, como a
`2026_10_26_000001_publish_premium_and_anchor_prices`, que trocou as oito `-v1` do Essencial e do
Profissional (14700 / 147000, 24700 / 247000 e as de fundadora, 7350 / 73500 e 12350 / 123500) pelo
catálogo acima. Ela só age no banco que tem a versão anterior: cria as linhas novas, idempotente pelo
`external_id`, e marca as anteriores como `active = false`. Banco novo não tem a versão anterior, a
migration não faz nada e o seeder cria o catálogo atual. O `down` apaga as linhas novas que nenhuma
assinatura, checkout ou pagamento referencia, desativa as que ficam e reativa as anteriores.

As linhas novas nascem sem `gateway_product_id`: até o `billing:catalog-sync` rodar, o checkout e a
troca de plano respondem 503. Por isso o `deploy.sh` do backend roda o sync logo depois da migration
([deploy](../deploy.md), seção 14.4).

`billing:catalog-sync` cria no gateway o produto de cada preço ativo que ainda não tem
`gateway_product_id`. Antes de criar, busca pelo `external_id` (`products/get?externalId=`), porque o
gateway recusa um segundo produto com o mesmo `externalId`; o que já existe com o mesmo valor e ciclo é
só vinculado, e o que diverge sai como conflito, sem vínculo. O checkout de um preço sem produto
sincronizado responde 503.

### Preço de fundadora

A flag `clinics.founder_pricing` é dada e tirada pelo operador (`billing:founder --enable|--disable`).
Com ela, o checkout e a troca de plano usam o produto de fundadora equivalente, e `GET /billing/plans`
já mostra esses preços. Sem preço de fundadora ativo para o plano e o ciclo, vale o preço cheio: a
clínica fundadora paga o Premium cheio. A mesma resolução (`BillingCatalogService::activePriceFor`) vale
para o catálogo, o checkout, a troca e o crédito proporcional da troca de ciclo e da reativação, que usa
a condição de fundadora da clínica nos dois planos. Não há cupom público hoje. A clínica perde a flag ao
entrar em `suspended`, `canceled` ou `blocked`: a rotina diária a tira, e até ela rodar o checkout já
ignora a flag de quem passou da tolerância (`ClinicAccessStatus::losesFounderPricing`). Quem regulariza
ainda em `past_due` mantém o preço. A contestação tira a flag na hora.

## Checkout

Todas as rotas de `/api/v1/billing/*` (`routes/api/billing.php`) exigem `auth:api`, o cadastro concluído
(`onboarding.completed`) e `permission:billing.manage`, que só o owner tem e que fica fora da matriz
([documento 4](04-autorizacao-spatie-teams.md)). Os demais papéis veem no `/me` o nome de quem paga
(`clinic.billing.contact_name`).

| Rota | O que faz |
|---|---|
| `GET /billing/plans` | Planos à venda (Essencial, Profissional e Premium), módulos, preços por ciclo e o recomendado |
| `GET /billing/subscription` | Plano, intervalo, status, `current_period_end`, `cancel_at_period_end`, `scheduled_change`, pagamentos e checkout pendente. `data: null` sem assinatura e sem checkout pendente |
| `POST /billing/checkout` | Abre o checkout e devolve `201 {"data": {"checkout_url": ...}}` |
| `POST /billing/checkout/verify` | Confere no gateway o checkout pendente, pelo mesmo caminho do webhook |
| `POST /billing/subscription/change` | Troca de plano ou de ciclo |
| `DELETE /billing/subscription/scheduled-change` | Desfaz a troca agendada |
| `POST /billing/subscription/cancel` | Cancela, com motivo |

Tetos: o checkout, a troca, o desfazer e o cancelamento somam no mesmo limiter `billing-checkout` (5 por
minuto e 30 por hora por usuário); o verificar tem o `billing-verify` (3 por minuto e 20 por hora), porque
cada chamada consulta o gateway.

### Como o checkout nasce

O `CheckoutService::start` roda sob um lock de cache por clínica (`billing-checkout:<clinic_id>`, 120 s,
espera de até 15 s; outro checkout ou troca em andamento responde 503). Ele:

1. exige CNPJ (`422` em `details.document` sem ele) e plano à venda (`422` em `details.plan` para plano
   que o `PlanCode::isSellable` recuse; hoje os três estão à venda);
2. decide a **finalidade** (`CheckoutPurpose`): `new` sem assinatura de gateway; `reactivation` com a
   assinatura de gateway cancelada; `regularization` com ela em `past_due`, `suspended` ou `blocked`;
   e `409 RESOURCE_CONFLICT` com a assinatura paga em dia e sem cancelamento (aí o caminho é a troca de
   plano);
3. reaproveita o checkout pendente do mesmo preço e finalidade, ou descarta o pendente (e o apaga no
   gateway) antes de abrir outro. A clínica tem no máximo um checkout pendente (índice único parcial);
4. cria o cliente no gateway com o CNPJ, o e-mail do owner e a razão social (o gateway devolve o mesmo
   cliente para o mesmo CNPJ);
5. cria o checkout de assinatura com cartão em uma parcela (`methods: ["CARD"]`,
   `card.maxInstallments: 1`), `retryPolicy` de `checkout.retry_attempts` (4) tentativas a cada
   `checkout.retry_every_days` (2) dias, e `metadata` com o `clinic_id` e a finalidade. O retorno do
   pagamento vai para `APP_FRONTEND_URL` + `/billing/return`.

Voltar da página de pagamento não ativa nada: a assinatura só vale depois que o gateway confirma o
pagamento, pelo webhook, pelo `POST /billing/checkout/verify` ou pela reconciliação diária. Gateway fora
do ar no checkout responde `503 SERVICE_UNAVAILABLE`, sem checkout novo gravado. Quando havia um pendente
de outro plano ou finalidade, depende de onde a falha caiu: se foi no próprio delete dele no gateway, a
transação do descarte é desfeita e o pendente continua; se foi depois (cliente ou checkout novo), o
pendente já foi descartado e apagado, e o owner volta sem checkout pendente. Nos dois casos ele pede de
novo.

PIX Automático não está habilitado na loja: a assinatura é só cartão. A cobrança avulsa da diferença do
upgrade aceita cartão e PIX.

### O CNPJ congela

O cliente do gateway é o CNPJ. Com assinatura de gateway vigente, `PUT /clinic/settings` recusa um CNPJ
diferente do atual (`422` em `details.document`, `ClinicDocumentRefusal::FROZEN`). Não há comando para
a troca: é intervenção do suporte. A correlação entre pagamento e clínica é sempre pelo `clinic_id` do
checkout salvo, nunca pelo CNPJ.

## O webhook

`POST /api/webhooks/abacatepay`, fora do `/v1` como o do Resend, com o limiter `billing-webhook` (120 por
minuto por IP).

### Origem e integridade

A AbacatePay põe o segredo do webhook na query (`?webhookSecret=`) e assina o corpo com HMAC-SHA256 em
base64 no header `X-Webhook-Signature`. A chave do HMAC é **pública** (publicada pela AbacatePay, e o
default de `ABACATEPAY_WEBHOOK_PUBLIC_KEY`): ela só prova que o corpo não mudou. Quem prova a origem é o
segredo, comparado com `hash_equals`. O controller tira o `webhookSecret` da query antes de qualquer log
ou relatório de erro que leia a URL. O proxy na frente da API continua vendo a URL inteira; mascarar o
segredo no access log dele é passo do deploy.

Segredo pode vazar. Por isso **nenhum evento tem efeito sozinho**: o handler tira os ids do corpo
(`bill_`, `subs_`, pagamento) e consulta o gateway antes de qualquer efeito. Pagamento e renovação são
conferidos no checkout pago; cancelamento, na assinatura que não está mais ativa lá; a falha de cobrança,
na assinatura (ver "Falha de cobrança"). Reembolso e contestação não têm efeito: só alertam. A troca de
plano registrada no gateway (`subscription.plan_changed`) também não tem efeito: é conferida contra o
pedido que o Luxclin fez e só vai para a trilha (ver "A troca registrada no gateway"). O `devMode` do evento e
o de toda resposta do gateway são conferidos contra o ambiente (`ABACATEPAY_DEV_MODE`, que sem valor é
`true` fora de produção); em produção, o `deploy:check-config` recusa `ABACATEPAY_DEV_MODE=true`.

### Respostas

| Situação | Resposta |
|---|---|
| Segredo do webhook ou chave pública não configurados | `503` + `Log::error` + alerta ao operador. O gateway reentrega por até 18 h |
| Segredo errado, ou HMAC do corpo errado | `401 INVALID_SIGNATURE` + `warning`. Cinco recusas em 15 minutos geram alerta |
| Corpo sem `id`, `event`, `devMode` booleano ou `data` | `422 VALIDATION_ERROR` |
| Evento já recebido com o mesmo `id` e já concluído | `200` com o status que ele teve |
| `devMode` diferente do ambiente | `200 ignored` + `warning` |
| Tipo não tratado | `200 ignored`. Nunca `410`, que desativaria o webhook no gateway |
| Evento sem o id que o tipo exige | `200 rejected` + `warning` |
| Gateway ainda não confirma (`PENDING`), fora do ar ou com resposta fora do contrato | `503`: o gateway reentrega |
| Gateway contradiz o evento (outro cliente, outro valor, outro produto) | `200 rejected` + alerta |
| Checkout ou assinatura desconhecidos, ou clínica que não existe mais | `200 unmatched`, cancelamento no gateway quando há assinatura ativa, + alerta. No `subscription.plan_changed`, só o alerta |
| `subscription.plan_changed` que não confere com a troca pedida | `200 rejected` + alerta |
| `checkout.refunded` ou `checkout.disputed` | `200 ignored` + alerta para o operador registrar com o comando |
| Erro interno | `500` |

O sucesso responde `{"received": true, "status": "<status>"}`.

### A inbox

`billing_webhook_events` guarda cada evento uma vez por provedor e `id` (índice único; a entrega
concorrente do mesmo evento lê a mesma linha), com o tipo, o `bill_`, o corpo e o status
(`WebhookEventStatus`: `received`, `processed`, `ignored`, `unmatched`, `rejected`, `failed`). Só o
`received` e o `failed` são tratados de novo na reentrega. O corpo traz nome, e-mail e documento do
pagador: a rotina diária o apaga depois de `webhook.payload_retention_days` (90) dias e mantém a linha.

### O efeito acontece uma vez por checkout

O `id` do evento não basta. O gateway manda `checkout.completed` além do `subscription.completed`, e
manda o `checkout.completed` duplicado com `id` diferentes; o reenvio manual pelo painel também gera `id`
novo. A idempotência é pelo efeito: o checkout passa a `paid` uma vez, sob lock da linha, e o pagamento
é único por `gateway_checkout_id`. Na renovação, cada cobrança tem um `bill_` próprio, e o período anda
uma vez por `bill_` (e por pagamento, quando o evento traz o id dele).

### O que cada evento faz

| Evento | Efeito |
|---|---|
| `subscription.completed`, `checkout.completed` | `SubscriptionSynchronizer::sync` do checkout |
| `subscription.renewed` | `SubscriptionLifecycleService::renew` |
| `subscription.payment_failed` | `SubscriptionPaymentFailureService::recordPaymentFailure`: confirma a assinatura no gateway; então registra a falha na trilha e manda o e-mail de falha, uma vez por período |
| `subscription.cancelled` | `SubscriptionCancellationSyncService::syncCancellation`: confirma no gateway que a assinatura não está ativa e grava `canceled_at` e o motivo informado |
| `subscription.plan_changed` | `GatewayPlanChangeConfirmationService::confirm`: confere a troca contra o pedido da clínica e só registra na trilha (`gateway_plan_change_confirmed`), sem consultar o gateway nem mudar a assinatura |
| `checkout.refunded`, `checkout.disputed` | Só alerta: o estorno é registrado pelo operador |

### A ativação

O `sync` lê o checkout no gateway (`subscriptions/checkouts/get`) e a assinatura que ele gerou
(`subscriptions/list?checkoutId=`), e só ativa se: o checkout está `PAID`; cliente, valor cobrado, valor
pago e produto são os do checkout salvo; e a assinatura está `ACTIVE`. Divergência marca o checkout como
`rejected` e alerta. Dentro de uma transação, com a clínica e o checkout travados:

- encerra a assinatura vigente (manual, legado ou a de gateway substituída) e cria a nova, ativa, com o
  preço travado;
- o período começa no pagamento e termina um intervalo depois (`addMonthNoOverflow` ou
  `addYearNoOverflow`, em UTC), somados os **dias creditados** (seção seguinte);
- a clínica em `trial` ou `trial_expired` é convertida pela mesma regra do `clinic:convert-trial`, por
  `clinic_id`, o que cancela a eliminação; a de `past_due`, `suspended`, `canceled` ou `blocked` volta a
  `active` na hora;
- grava o pagamento, a trilha (`subscription_activated`) e o marco do módulo financeiro;
- o e-mail de pagamento confirmado e os cancelamentos no gateway saem depois do commit.

### Dias creditados

- **Pago durante o teste:** os dias que faltavam do teste entram no primeiro período.
- **Troca de ciclo e reativação:** os dias pagos que faltavam da assinatura anterior entram no período
  novo. Em outro plano, eles valem os dias do plano novo que o mesmo dinheiro compra, na proporção dos
  preços dos dois no ciclo da assinatura anterior: reassinar num plano maior não sai como upgrade sem a
  diferença.
- **Regularização:** nenhum. A assinatura nova nasce na data do pagamento.

Com dias creditados, o fim local fica à frente da cobrança do gateway, que ancora na criação da
assinatura lá (`gateway_anchored_at`). É por isso que o cancelamento por tentativas esgotadas, que pode
chegar antes do fim local, segue a régua do atraso.

### Assinatura inesperada

- Uma segunda `subs_` gerada pelo mesmo `bill_`, o checkout descartado que foi pago, ou o pagamento de uma
  clínica que já tem assinatura de gateway ativa (fora da regularização e da troca para o anual): a
  assinatura nova é cancelada no gateway (job `CancelUnexpectedSubscription`, depois do commit) e o
  operador é alertado para o reembolso manual.
- `bill_` que nenhum checkout local conhece, inclusive o de uma clínica já eliminada: `unmatched`, a
  assinatura ativa que ele gerou é cancelada no gateway e o operador é alertado.

A assinatura em uso por uma clínica nunca é cancelada por esse caminho: o job confere antes.

A loja da AbacatePay precisa ser **exclusiva do Luxclin**. Assinatura que o Luxclin não conhece é
tratada como inesperada e cancelada.

### O descarte de checkout e o webhook concorrente

O descarte de um checkout pendente marca a linha e apaga o checkout no gateway na mesma transação, e a
linha fica travada durante a chamada (até `ABACATEPAY_TIMEOUT`, 10 s). O webhook do mesmo checkout
espera essa trava; com o gateway lento, a espera somada às consultas dele pode passar dos 30 s que a
AbacatePay dá para a resposta, e a entrega volta como reentrega. Se o gateway apagar e o commit local
falhar, o checkout continua pendente aqui, e a próxima tentativa de descartá-lo depende do que o
gateway responde para um checkout já apagado. Se ele responder com erro, todo checkout novo da clínica
volta 503 até o operador descartar o pendente à mão ([`deploy.md`](../deploy.md), "Runbook da
assinatura"); a resposta real do gateway nesse caso não foi conferida.

## Ciclo de vida

### Renovação

O `renew` confere no gateway o checkout da renovação (`PAID`), a assinatura, o cliente, o valor e o
produto esperados. O preço esperado é o da assinatura ou, com uma troca registrada no gateway, o dessa
troca. Aceita, ela grava o pagamento e estende o período **a partir do fim anterior**: `novo fim = fim
anterior + intervalo`, mesmo quando a cobrança só passou numa retentativa. Pagar sempre no último dia da
tolerância não empurra a âncora.

- **Renovação recusada** (valor ou produto divergente): o período não anda, o operador é alertado e a
  cobrança fica registrada em `billing_refused_renewals`, para a próxima cobrança do gateway contar esta
  como feita.
- **Renovação depois do cancelamento local:** foi cobrada, então estende o período, e o operador é
  alertado para decidir com a clínica se mantém ou reembolsa.
- **Renovação de assinatura que a clínica já substituiu:** não estende nada, a assinatura antiga é
  cancelada no gateway e o operador é alertado para o reembolso.
- **Renovação de assinatura desconhecida e ativa no gateway:** só alerta.

### Falha de cobrança

A falha não muda o acesso: a régua corre pelo relógio local a partir do fim do período. O que ela faz é
entrar na trilha (`payment_failed`) e disparar o e-mail de falha, um por período, com a nova tentativa da
rotina. Antes disso, nesta ordem:

1. **Assinatura desconhecida** (nenhuma clínica tem o `subs_`): `200 unmatched`, sem efeito.
2. **Reentrega:** a mesma tentativa já registrada é reconhecida pelo par número da tentativa e
   `installmentId`, comparados juntos e com o ausente contando como valor (a mesma tentativa com outro
   `installmentId` é uma falha nova); sem os dois no evento, pelo `id` do evento. Responde
   `200 processed`, sem consultar o gateway e sem efeito novo.
3. **Assinatura que não é mais a vigente da clínica** (encerrada ou substituída): `200 unmatched`, sem
   consultar o gateway e sem efeito.
4. **Confirmação no gateway** (`subscriptions/get`): a assinatura tem de existir lá, ser do cliente da
   clínica e cobrar o valor dela. Com uma troca de plano registrada no gateway, o valor não é comparado,
   como na reconciliação. Não confirmada: `200 rejected` e alerta `subscription_diverged`, sem trilha nem
   e-mail. Gateway fora do ar: `503`, nada gravado, e a reentrega é processada.

A assinatura não precisa estar `ACTIVE` lá: a última falha pode chegar com ela já cancelada pelas
tentativas esgotadas. Do evento só são lidos `data.subscription.id`, `retryNumber` e `installmentId`.

### Cancelamento pelo gateway

`subscription.cancelled` só grava depois de o gateway confirmar que a assinatura não está ativa; enquanto
ele a mostra ativa, o webhook responde 503. Grava `canceled_at` e o motivo informado
(`gateway_cancel_reason`). Com `max_payment_retries_exceeded`, a clínica segue a régua do atraso; regularizar
é um checkout novo.

### Reembolso e contestação

A AbacatePay não reembolsa cobrança de assinatura pela API e não manda evento de estorno de assinatura.
O operador devolve no painel e registra:

- **`billing:refund {cnpj} [--checkout=bill_...]`** encerra o período pago no instante do registro (ou no
  fim anterior, se já passou), grava o cancelamento nesse mesmo instante, cancela a assinatura no gateway
  e manda o e-mail de cancelamento efetivado. A clínica cai em `canceled`.
- **`billing:chargeback {cnpj} [--checkout=bill_...]`** recua o fim do período até a tolerância já ter
  passado, grava o cancelamento, tira o preço de fundadora, cancela a assinatura no gateway e manda o
  e-mail de suspensão com texto próprio. A clínica vai direto para `suspended` e é bloqueada 30 dias
  depois.

Sem `--checkout`, vale o último pagamento de período da assinatura vigente. Estorno de pagamento de
assinatura já substituída, ou da diferença avulsa de um upgrade, só marca o pagamento, grava a trilha e
alerta: a assinatura vigente, o acesso e o gateway ficam como estavam. Gateway fora do ar desfaz o
registro, e o operador roda de novo.

### Reconciliação diária

`billing:reconcile` (04:05 UTC) cobre o webhook perdido, que a AbacatePay deixa de reentregar depois de
cerca de 18 horas:

- **checkouts pendentes:** roda o mesmo `sync` em cada um e ativa o que foi pago sem webhook;
- **assinaturas de gateway vigentes:** lê cada uma no gateway e grava o cancelamento feito lá, alerta
  quando cliente ou valor divergem ou quando a assinatura cancelada aqui segue ativa lá, e pede ao
  gateway a troca de plano que ainda não foi registrada (ver "Troca agendada");
- **renovação perdida:** com o fim local vencido e a assinatura ativa no gateway, busca as cobranças
  pagas do cliente desde o início do período. Uma única cobrança que o Luxclin não conhece é aplicada
  como renovação. Mais de uma, ou cobrança sem data legível, só alerta. Nenhuma depois da janela de
  retentativas (`(retry_attempts + 1) × retry_every_days`, 10 dias) também alerta.

Item que falha não para os outros; o comando termina com código 1.

### Regularização

Em `past_due`, `suspended` ou `blocked`, o owner regulariza com um checkout novo
(`purpose = regularization`), aceito mesmo com a assinatura antiga ainda viva no gateway. A antiga só é
cancelada lá depois de a nova ser confirmada (job `CancelReplacedSubscription`, com alerta se esgotar as
tentativas), então não há cobrança em dobro. Se a antiga renovar paga no meio, ela vale como renovação e
a nova vira assinatura inesperada. A assinatura nova começa no pagamento: os dias de `past_due` já usados
não são descontados.

## Troca de plano

`POST /billing/subscription/change {plan, interval}` vale para assinatura de gateway paga, em dia e sem
cancelamento. Corre sob o mesmo lock do checkout, porque a cobrança avulsa e o checkout anual ocupam o
único pendente da clínica.

| Pedido | Resultado |
|---|---|
| Plano maior, mesmo ciclo | Upgrade: `201 {checkout_url, amount_cents}` com a cobrança da diferença |
| Plano maior com diferença abaixo de `min_proration_cents` (R$ 5) | Upgrade agendado para a próxima cobrança do gateway: `200 {scheduled_change, lost_modules: []}` |
| Plano menor, mesmo ciclo | Downgrade agendado para o fim do período: `200 {scheduled_change, lost_modules}` |
| Plano menor em outro ciclo | `422` em `details.interval` |
| Mensal para anual | `201 {checkout_url, amount_cents}` com o checkout do anual |
| Anual para mensal | `422` em `details.interval`: o caminho é cancelar e assinar o mensal depois |
| O plano e o ciclo atuais, com troca agendada | Desfaz a troca, sem cobrança |
| O plano e o ciclo atuais, sem troca agendada | `422` em `details.plan` |

### Upgrade imediato

A diferença entre o preço novo e o travado na assinatura, pelos dias que faltam do período contra os
dias de um ciclo, arredondada para cima: o upgrade nunca sai mais barato que o devido. A cobrança é um
checkout avulso (`ONE_TIME`) com um produto criado para ela. Confirmado o pagamento no gateway, o plano
novo vale na hora e o pedido de troca vai ao gateway (`change-plan`, job `RequestGatewayPlanChange`),
para a renovação seguinte já sair pelo preço novo. Pedido que falha nas tentativas alerta o operador, e
a reconciliação tenta de novo; a renovação que chegar pelo preço antigo é recusada.

A cobrança avulsa paga depois de a assinatura mudar (renovou, entrou em atraso, foi cancelada, ganhou
outra troca) não aplica nada: é recusada e o operador é alertado para reembolsar. Abaixo do mínimo, o
upgrade nunca sai de graça: vale na renovação, já pelo preço novo.

### Mensal para anual

Um checkout de assinatura anual (`interval_switch`) pago agora. Os dias pagos que faltam da mensal entram
no período anual, e a mensal só é cancelada no gateway depois do anual confirmado. A troca agendada local
some com a assinatura antiga.

### Troca agendada

Downgrade e upgrade abaixo do mínimo ficam **só no Luxclin** até a véspera da cobrança do gateway. A
AbacatePay não tem como retirar uma troca pedida, acumula as pendentes e não mostra nenhuma na leitura da
assinatura. Até a véspera, a troca se desfaz (`DELETE /billing/subscription/scheduled-change` ou pedindo
o plano atual), sem cobrança. A reconciliação diária pede o `change-plan` quando faltam
`plan_change_lead_hours` (36) horas ou menos para a próxima cobrança; daí em diante o desfazer responde
409. A próxima cobrança é calculada pela âncora do gateway mais os ciclos já cobrados.

- **O upgrade agendado** vale na própria cobrança: a renovação aplica o plano novo e manda um e-mail só,
  de renovação no plano novo.
- **O downgrade** é cobrado na renovação, mas o plano maior foi pago até o fim local, então o menor só
  vale a partir dele (`scheduled_change_at = current_period_end`). Na leitura ele já vale desde esse
  instante; a rotina diária grava a troca e manda o e-mail com os módulos que saíram. A resposta do
  pedido lista em `lost_modules` o que vai sumir, para o owner exportar antes.
- **A troca que não chegou ao gateway a tempo** fica para depois: a renovação pelo preço antigo é aceita,
  o upgrade passa para a cobrança seguinte e o downgrade para o fim do período que essa cobrança pagou,
  com trilha (`scheduled_plan_change_postponed`) e alerta.

Recusas com `409`: outra troca já agendada, troca já registrada no gateway ou já cobrada, upgrade pago
que ainda não passou por uma renovação, e qualquer troca com a cobrança da renovação vencida e ainda não
confirmada pelo gateway (até o fim da janela de retentativas).

### A troca registrada no gateway

Cada `change-plan` aceito gera um `subscription.plan_changed` com o `subu_` do pedido
(`data.pendingUpdateId`), a origem (`changeSource`), o produto novo (`productId`) e o status da troca
(`PENDING` no único evento real capturado). O evento não aplica nada: quem aplica o plano novo é a
renovação. O `GatewayPlanChangeConfirmationService` só confere, nesta ordem:

1. sem `data.subscription.id` ou sem `data.pendingUpdateId`: `200 rejected`;
2. assinatura que nenhuma clínica tem: `200 unmatched` e alerta `unmatched_payment`, sem cancelar nada
   no gateway. A janela do alerta é pelo `subu_`, para não engolir o da renovação paga da mesma
   assinatura;
3. origem diferente de `API_CHANGE_PLAN`, `subu_` sem trilha `gateway_plan_change_requested` da clínica
   dona da assinatura, pedido feito para outra assinatura dela (a antiga, depois de uma regularização),
   ou produto cujo preço no catálogo não tem o plano e o ciclo dessa trilha:
   `200 rejected` e alerta `gateway_plan_change_diverged`, sem trilha;
4. o resto: `200 processed` e trilha `gateway_plan_change_confirmed` com `pending_update_id`,
   `change_source`, `status` recebido e `product_id`. Status diferente de `PENDING` é registrado do
   mesmo jeito.

O pedido é procurado na trilha, não na coluna `gateway_plan_change_id` da assinatura, porque a
renovação limpa a coluna justamente quando a troca é aplicada. Nada muda no acesso, no plano nem na
assinatura, e o gateway não é consultado: a troca pendente não aparece na leitura da assinatura lá.

## Cancelamento e reativação

`POST /billing/subscription/cancel {reason, comment}`. O `reason` é obrigatório e de lista fechada
(`CancellationReason`: `too_expensive`, `missing_features`, `not_using`, `switching_provider`,
`closing_business`, `other`); o `comment` é opcional, até 1000 caracteres.

O cancelamento acontece no gateway **na hora**, dentro da transação local: nada mais é cobrado, e gateway
fora do ar desfaz o cancelamento local (503, o owner tenta de novo). O acesso total segue até o fim do
período pago; depois a clínica fica `canceled` e, 30 dias depois, `blocked`. Grava quem pediu
(`canceled_by_user_id`), o motivo e o comentário na assinatura, e a trilha `cancellation_requested`
registra o id de quem pediu e o motivo, sem o comentário. Todos os owners ativos recebem o e-mail de
cancelamento agendado.

- A troca agendada é desfeita, salvo o plano menor que a renovação já cobrou, que vale no fim do
  período como previsto. O checkout pendente (upgrade, troca de ciclo, regularização) é descartado.
- Cancelada em atraso, a clínica segue a régua do atraso e o cancelamento só para as retentativas.
- Não há reembolso proporcional.

**Reativação** é um checkout novo (`purpose = reactivation`): dentro do período pago, os dias restantes
são creditados, convertidos pelo preço quando o plano muda.

## E-mails

Os avisos à clínica são subclasses de `ClinicNoticeNotification`, na fila, em pt-BR. O link de ação leva a
`/billing` no frontend; os do teste e o do plano menor aplicado levam a `/billing/plans`.

### Destinatários

Todos os owners ativos que recebem e-mail; sem nenhum, o admin ativo mais antigo que receba; sem nenhum
dos dois, o aviso não sai e o operador é alertado (`clinic_notice_undelivered`). Desativado não entra,
e "recebe e-mail" é não estar em `undeliverable_addresses` ([documento 12](12-email-transacional.md)). A
escolha dos destinatários é a mesma para todos os avisos da assinatura e do teste, inclusive o aviso de
eliminação; só o que acontece sem destinatário muda nele: a clínica fica retida e o alerta é o
`trial_clinic_retained`, um a cada 20 horas ([documento 18](18-teste-gratuito-ciclo-de-vida.md)).

### Os avisos

A coluna "Tipo" diz como o aviso nasce. **Evento:** sai depois do commit da mudança que o provoca
(webhook, verificação do owner, reconciliação, pedido do owner, comando do operador ou a gravação do
plano menor) e, se não sair, fica pendente para a nova tentativa da rotina. **Prazo:** a rotina diária
decide a cada execução se ele é devido; não tem pendente, porque a execução seguinte decide de novo.

| Marco (`ClinicNotice`) | Quando | Tipo |
|---|---|---|
| `payment_confirmed` | Todo pagamento confirmado: ativação, reativação, regularização, troca para o anual, renovação, renovação no plano novo e diferença do upgrade. Leva o recibo em PDF | Evento (webhook, verificação, reconciliação) |
| `payment_failed` | Primeira falha de cobrança do período | Evento (webhook) |
| `grace_reminder` | Em `past_due`, a partir de `grace_reminder_days` (5) dias depois do dia do fim do período | Prazo |
| `suspended` | Entrada em `suspended`; na contestação, com texto próprio | Prazo; evento na contestação (`billing:chargeback`) |
| `block_warning` | Uma vez, `block_warning_days` (7) dias antes do dia do bloqueio, na régua do atraso e na da cancelada | Prazo |
| `blocked` | Bloqueio | Prazo |
| `cancellation_scheduled` | Cancelamento pedido pelo owner | Evento (pedido do owner) |
| `cancellation_effective` | Fim do período da cancelada; cancelamento pelo gateway; reembolso | Prazo no fim do período; evento no cancelamento pelo gateway (webhook, reconciliação) e no reembolso (`billing:refund`) |
| `downgrade_applied` | Plano menor gravado no fim do período, com os módulos que saíram e o lembrete de exportar | Evento: quem grava o plano menor é quase sempre a rotina diária, mas também a renovação, a troca de plano e o cancelamento, quando o encontram já vencido |
| `trial_ending` | D-4 e D-1 do fim do teste, com o plano recomendado na hora do envio | Prazo, na rotina do teste |
| `trial_ended` | D0, quando a rotina vence o teste | Na rotina do teste, sem nova tentativa |

Os dias são contados no fuso da clínica. Os avisos de prazo (`grace_reminder`, `suspended`,
`block_warning`, `blocked`, `cancellation_effective` da cancelada) só valem para assinatura paga pelo
gateway, e a rotina manda só o mais adiantado da régua: se ela parou e passou de um marco, o anterior não
sai mais. Com a clínica bloqueada, só o aviso do bloqueio sai. Clínica que já assinou não recebe os
lembretes do teste. O texto do cancelamento efetivado ("o acesso completo segue até X" ou "a clínica
fica só em consulta") é decidido no instante do evento e guardado com ele.

### Um aviso por marco

`clinic_notice_marks` guarda uma linha por clínica, marco e chave do ciclo (índice único). A chave do
ciclo é a assinatura e o fim do período (`<subscription_id>:<timestamp>`); no teste, o fim do teste e o
marco. O `ClinicNoticeService` segue o protocolo de três passos do aviso de eliminação: decide com a
clínica travada e sem gravar nada, despacha fora de transação e grava a marca depois, numa transação
nova. Os de evento são despachados depois do commit de quem os provoca: aviso de mudança desfeita não
sai.

Falha antes do despacho não deixa nem e-mail nem marca. Falha ao gravar a marca, ou dois despachos
simultâneos do mesmo aviso, deixam e-mail sem marca e podem repetir o e-mail. Despacho que sai para parte
dos destinatários grava a marca com quem já recebeu; os demais ficam sem ele, para não repetir a quem
recebeu.

### Pendente e nova tentativa

O aviso de evento que não sai (exceção no despacho ou nenhum destinatário) fica **pendente**: a marca
guarda o `payload` do evento, o número de tentativas e a última tentativa. O `billing:process` tenta de
novo uma vez por dia, remontando o aviso do `payload` e do estado atual da clínica. Na tentativa número
`notices.max_attempts` (4) sem sucesso, contando a do evento, ele é **abandonado** com alerta ao operador
(`clinic_notice_abandoned`). O aviso que deixou de ser devido (a assinatura ou o período mudaram) é
descartado sem envio.

- Um segundo evento do mesmo marco e ciclo com pendente atualiza o `payload`; a nova tentativa nunca
  sobrescreve o `payload` de um evento mais novo com o antigo.
- Gravado o envio, o `payload` é zerado: ele só servia para a nova tentativa (no recibo, leva nome,
  razão social e CNPJ da clínica).
- **A falha dentro da fila fica fora da nova tentativa.** O despacho só enfileira; erro de SMTP ou da
  montagem do PDF no worker acontece depois de a marca ser gravada, e o que vale são as tentativas do
  worker (`--tries=3`, [documento 9](09-fila-e-worker.md)). Esgotadas, o job vai para `failed_jobs`.

O D0 do teste que falha no despacho não fica pendente: a clínica vence mesmo assim, a linha da rotina diz
`teste vencido, mas o aviso do fim do teste falhou, ver log` e o `clinic:process-trials` termina com
código 1.

### O recibo

O pagamento confirmado leva um recibo em PDF (`resources/views/pdf/subscription-receipt.blade.php`, pelo
`DompdfRenderer`), montado no worker: dados do Luxclin (`MAIL_LEGAL_LINE` e o endereço de suporte),
razão social, nome fantasia e CNPJ da clínica, valor, a que se refere, plano, ciclo, período, data,
forma de pagamento, id do pagamento no Luxclin e no gateway, e "Este documento não é nota fiscal". Sem
`MAIL_LEGAL_LINE` o recibo sai sem o CNPJ e o endereço de quem recebeu. A nota fiscal é emitida fora do
sistema.

## Rotina diária

`billing:process` (04:15 UTC, `BillingRoutineService`):

1. tenta de novo, uma vez e para todas as clínicas, os avisos de evento pendentes;
2. para cada clínica na régua da assinatura, numa transação com a clínica travada, grava o plano menor
   já cobrado cujo período no plano maior terminou, grava a transição de acesso (`access_changed` na
   trilha) e tira o preço de fundadora de quem a perdeu;
3. em seguida, fora dessa transação, manda o aviso de prazo devido da clínica, que trava a clínica de
   novo no protocolo de três passos dos avisos.

Depois descarta o checkout pendente da clínica em teste que já devia ter sido eliminada (o pendente
segura a eliminação) e apaga o corpo dos eventos do webhook com mais de 90 dias. Falha numa clínica não
para as outras; o comando termina com código 1 se alguma clínica, a nova tentativa ou um aviso falharem.

## A eliminação do teste não alcança quem pagou

A eliminação do [documento 18](18-teste-gratuito-ciclo-de-vida.md) exige que a clínica nunca tenha tido
assinatura, pagamento nem checkout pendente, relido sob o lock da eliminação. `clinic_subscriptions` e
`billing_payments` têm chave estrangeira `restrict` para `clinics`, então nem um caminho esquecido apaga
clínica que pagou. O prazo de guarda depois do cancelamento é decisão em aberto.

## A trilha `billing`

Os models de billing não usam `LogsActivity`. As mudanças vão para o `activity_log` com
`log_name = billing`, gravadas pelo `BillingAuditRepository` na transação da mudança, com a clínica como
subject. As descrições são o enum `BillingActivity`: `access_changed`, `founder_pricing_removed`,
`subscription_activated`, `subscription_renewed`, `payment_failed`, `subscription_canceled`,
`cancellation_requested`, `payment_refunded`, `payment_charged_back`, `plan_upgraded`,
`plan_change_scheduled`, `scheduled_plan_change_undone`, `scheduled_plan_change_applied`,
`scheduled_plan_change_postponed`, `gateway_plan_change_requested` e `gateway_plan_change_confirmed`. As propriedades levam status,
plano, ids do gateway, valores e datas; o único dado de pessoa nelas é o id de quem pediu o
cancelamento.

## Riscos aceitos

- **Falha de cobrança confirmada pela assinatura, não pela cobrança.** O gateway não lista a cobrança que
  falhou (a leitura disponível só traz checkouts pagos), então o `payment_failed` confere que a
  assinatura existe, é da clínica e cobra o valor dela, mas não que uma cobrança falhou de fato. Quem
  tem o segredo do webhook consegue forjar uma falha para uma assinatura real: o efeito é uma entrada na
  trilha e um e-mail de falha indevido por período, sem mudar o acesso.
- **Formato dos eventos de ciclo de vida sem evento real conferido.** `subscription.renewed`,
  `subscription.payment_failed` e `subscription.cancelled` por tentativas esgotadas seguem o exemplo da
  página de eventos de assinatura da documentação da AbacatePay, não um evento recebido de verdade. O
  `payment_failed` é aceito com e sem o objeto `payment`, porque a documentação se contradiz: dele só são
  lidos `data.subscription.id`, `retryNumber` e `installmentId`.
- **Evento da troca aplicada nunca visto.** Do `subscription.plan_changed` só foi capturado o da troca
  pedida (`status = PENDING`). Status novo é registrado na trilha sem efeito; se o evento da aplicação
  vier com outro `pendingUpdateId` que não o `subu_` do pedido, cai na divergência e alerta o operador,
  que é o sinal de que o formato precisa ser revisto. O `newAmount` do evento não é lido: no evento
  capturado ele vem em escala diferente do `amount` da assinatura.

- **Checkout pendente apagado no gateway e não aqui.** Ver "O descarte de checkout e o webhook
  concorrente": se o gateway recusar o segundo delete, a clínica fica com o checkout em 503 até o
  operador agir.

- **Âncora da renovação em retentativa.** O código assume que a renovação paga numa retentativa mantém
  a âncora do gateway e que a âncora dos dias 29 a 31 encadeia (`fim anterior + intervalo`, sem
  overflow). Se o gateway reancorar, o fim local diverge do dele.
- **Janela de retentativas.** A próxima cobrança do gateway é dada como encerrada `(retry_attempts + 1) ×
  retry_every_days` dias (10) depois da data dela. Cobrança paga que o Luxclin não registra deixa até
  esse prazo de `409` em toda troca de plano, a cada ciclo, sem alerta.
- **Recuperação de renovação perdida com dias creditados.** A reconciliação só procura a renovação
  perdida depois do fim local. Com dias creditados, a cobrança do gateway vem antes dele, e a
  recuperação, e o fim do `409` da troca, atrasam esses dias.
- **Rotina parada por mais de 36 horas antes da cobrança.** A troca agendada não é pedida ao gateway, e
  a renovação vem pelo preço antigo: aceita, com a troca empurrada para o ciclo seguinte e alerta. O
  upgrade pago cuja troca não chegou ao gateway tem a renovação recusada, com alerta.
- **`change-plan` registrado no gateway e commit local falho.** A troca fica pendente lá (`subu_`) sem
  o id aqui, e o próximo pedido acumula outra. O `subscription.plan_changed` dela chega sem trilha de
  pedido e é recusado com alerta, que é o aviso de que há uma troca órfã no gateway.
- **Checkout avulso descartado continua no gateway.** O descarte da cobrança da diferença do upgrade é
  só local: apagá-la no gateway não foi validado. Paga depois, ela não aplica nada e o operador é
  alertado para reembolsar.
- **Upgrade no anual.** Com um upgrade pago, outra troca é recusada até a renovação seguinte, o que no
  anual pode levar até 12 meses, inclusive para quem quiser subir ao Premium.
- **Regularização sem desconto dos dias de atraso.** Até 7 dias de `past_due` usados ficam de graça.
- **Preço do atendimento visível.** O Essencial ainda vê o preço na agenda e no resumo do cliente: o
  Profissional vende agregação, comissão e exportação, não o dado.
- **`billing:revoke` libera a bloqueada.** Revogar a assinatura manual deixa a clínica sem assinatura,
  em `active` no Essencial, qualquer que fosse o estado dela.
- **Alerta só por e-mail e log** até haver canal de alerta no painel de observabilidade.
- ⚖️ Tolerância, prazo de bloqueio, cancelamento sem reembolso proporcional, anual, arrependimento de 7
  dias e dias de teste creditados dependem de revisão jurídica dos termos.

---

*Referência de implementação: catálogo e módulos em `app/Enums/PlanCode.php`, `app/Enums/PlanModule.php`
e `app/Services/Billing/EntitlementService.php`; régua em `app/Enums/ClinicAccessStatus.php`,
`app/Services/Clinic/ClinicAccessService.php` e `app/Http/Middleware/ClinicAccessGate.php`; checkout em
`app/Services/Billing/CheckoutService.php` e `app/Services/Billing/BillingCatalogService.php`; cliente do
gateway em `app/Services/Billing/AbacatePay/HttpAbacatePayClient.php`, com o envio, o envelope, o ambiente
e a paginação em `AbacatePayTransport.php` e os DTOs em `AbacatePayMapper.php`; webhook em
`app/Http/Controllers/Api/Webhooks/AbacatePayWebhookController.php` e
`app/Services/Billing/AbacatePay/AbacatePayWebhookService.php`; ativação pelo
`app/Services/Billing/SubscriptionSynchronizer.php`, que usa o `GatewayCheckoutDecider` (conferência no
gateway e decisão sob lock), o `SubscriptionActivator` e o `SubscriptionCreditCalculator` (dias
creditados); ciclo de vida em `app/Services/Billing/SubscriptionLifecycleService.php` (renovação),
`SubscriptionPaymentFailureService.php` (falha de cobrança), `SubscriptionCancellationSyncService.php`
(cancelamento pelo gateway), `PaymentReversalService.php` e `BillingReconciliationService.php`; trocas em
`app/Services/Billing/PlanChangeService.php`, `UpgradeChargeService.php`, `ScheduledPlanChangeService.php`
e `GatewayPlanChangeService.php`; cancelamento pelo owner em
`app/Services/Billing/SubscriptionCancellationService.php`; e-mails em
`app/Services/Billing/BillingNoticeService.php`, com o aviso de prazo devido no `BillingNoticeSchedule` e a
montagem no `BillingNoticeComposer`, `app/Services/Clinic/ClinicNoticeService.php`,
`app/Services/Clinic/TrialReminderService.php` e `app/Notifications/Subscription*Notification.php`; rotina
em `app/Services/Billing/BillingRoutineService.php`; trilha em
`app/Repositories/Eloquent/BillingAuditRepository.php`; configuração em `config/billing.php` e
`config/services.php`. Testes em `tests/Feature/Billing/`.*
