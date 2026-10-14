# Plano de implementação — LUX-200: assinatura, checkout e módulos por plano (AbacatePay)

> **Versão v1 — 2026-10-09.** Intake + plan mode, com 4 investigadores, red team de monetização e revisão do
> corte em checkpoints. Histórico de versões no fim.

## Contexto

Hoje a conversão do teste gratuito é manual (`clinic:convert-trial`) e o backend não tem nenhum conceito de
plano, assinatura ou cobrança (busca por billing/subscription/plano em `app/`, `config/`, `database/`, `routes/`:
zero). O Luxclin-OS define três planos por clínica com **módulos diferentes**, anual com ~2 meses de desconto,
fundadora 50% vitalícia e régua de inadimplência que termina em somente leitura sem apagar dado. A LUX-200
transforma isso em produto: a clínica em teste assina pelo checkout da AbacatePay, o pagamento converte, e o
backend passa a decidir **acesso pelo estado da assinatura** e **módulos pelo plano**, sem vazar módulo pago, sem
cobrar errado e sem apagar dado clínico.

A documentação atual da AbacatePay (`docs.abacatepay.com`, changelog até 29/09/2026) derrubou a premissa do card
("não há recurso de assinatura"): existe assinatura nativa, e o desenho parte dela.

## Objetivo

Uma clínica assina, troca de plano, cancela e é cobrada sozinha, e cada clínica usa só os módulos e o nível de
acesso que está pagando — com a regra inteira no backend, pronta para o card de frontend.

## Decisões do humano (2026-10-09)

| Decisão | Valor |
|---|---|
| Quem paga e gerencia | **Só o owner**: `billing.manage` fixa no owner, fora da matriz. Demais papéis recebem o nome do responsável |
| Tolerância | **7 dias** de acesso total (`past_due`) após o fim do período sem pagamento |
| Depois da tolerância | **Somente leitura 30 dias** (`suspended`), depois **bloqueio** (`blocked`: só `/me`, assinatura, exportações e LGPD). A cancelada segue a mesma escada a partir do fim do período pago (`canceled` → `blocked`). Nada é apagado |
| Teste libera | **Módulos do Profissional** (Premium fora até estar à venda); no fim, o backend recomenda o plano pelo uso |
| Organização | **Um card só (LUX-200)**, 12 CPs numa branch |
| Handoff | **Nos dois lugares**: `.claude/state/handoff-lux-200.md` (ritual, fora do git) + cópia do plano em `docs/planejamento/lux-200-assinatura-e-checkout.md` (commitada pelo humano) |
| Effort | Implementação em **high**: cada `luxclin-implementer` despachado com `effort: high`; a sessão de implementação roda `/effort high` |

Padrões assumidos no intake e não contestados: sem venda direta sem teste (CA 01 reescrito); upgrade imediato com
cobrança proporcional e downgrade no fim do ciclo (Finance System); módulo fora do plano não gera dado escondido;
fundadora por produto dedicado liberado pelo operador; assinatura manual/cortesia; antifraude de teste; e-mails de
fim de teste D-4/D-1/D0; CA 11 liberado de propósito; CA 13 com fallback para admin, senão retenção + alerta;
cancelamento com motivo, efeito no fim do período, sem reembolso proporcional no mensal (anual e arrependimento do
CDC ⚖️ com o advogado).

## Escopo

**Entra:** catálogo e entitlements; gate de módulo em toda a superfície; assinatura local como fonte da verdade do
acesso, com régua e gates de escrita/leitura; cliente AbacatePay, checkout, webhook com confirmação no gateway,
renovação, falha, cancelamento remoto, reconciliação; troca de plano, cancelamento, reativação, fundadora, cortesia
e comandos do operador; e-mails da régua e de fim de teste; alerta ao operador; CAs 10–13 herdados; antifraude de
teste; documentação e spec OpenAPI.

**Fica de fora:** telas (card de frontend a criar); NFS-e (SOP manual); boleto (assinatura da AbacatePay não aceita);
cupom público; Premium à venda; reajuste por IPCA; eliminação de clínica que já pagou e prazo de retenção
pós-cancelamento (LUX-139); reembolso pela API (não suportado para assinatura); conciliação por extrato bancário
(`/bank-statement`, follow-up); limite de unidades por clínica.

## Contexto verificado

| Afirmação | Como foi verificada |
|---|---|
| `develop` em dia com `origin` (0/0), HEAD `c15693e`, árvore limpa; LUX-259/260 mergeadas | `git fetch` + `git log` nos dois sentidos |
| Assinatura nativa: `POST /subscriptions/create` cria checkout `bill_` (1 produto com `cycle`); `subs_` nasce no pagamento; `retryPolicy {maxRetry 1–10, retryEvery 1–30}`; `cancel` imediato e irreversível; `change-plan` só no próximo ciclo, sem proração, uma pendência por vez; status remoto `ACTIVE`/`CANCELLED`; checkout de assinatura tem rotas próprias desde 23/09; `GET /subscriptions/get` filtra por `externalId`; cache de leitura 60 s | `docs.abacatepay.com/pages/subscriptions/*.md`, `changelog.md` |
| Eventos `subscription.completed` (traz `checkout.id`, `payment.id`, `paidAmount`, `customer.id`), `.renewed` (cada renovação tem outro `bill_`), `.payment_failed` (só `subscription.id`, `retryNumber`), `.cancelled` (`cancelledDueTo`), `.plan_changed`; payload `{id, event, apiVersion, devMode, data}`; `taxId` mascarado; sem datas de período | `pages/webhooks.md`, `pages/webhooks/events/subscriptions.md` |
| Entrega: 2xx em 30 s; reentrega com o mesmo `id` (7 tentativas, ~18 h) para timeout/5xx/408/429; outros 4xx não reentregam; **410 desativa**; reenvio manual do dashboard gera `id` novo | `pages/webhooks.md` |
| Origem só pelo `webhookSecret` na query; HMAC-SHA256 base64 do corpo com **chave pública publicada** (só integridade) | `pages/webhooks/security.md` |
| Reembolso de assinatura não suportado pela API v2; `refunded`/`disputed`/`lost` só existem para `checkout.*`/`transparent.*`; checkout não expira por padrão; um `bill_` pode gerar várias `subs_` | `changelog.md`, `webhooks.md`, `subscriptions/reference.md`, `concepts/checkout.md` |
| Documentação inconsistente (`ANNUALLY`×`YEARLY`, `FAILED`×`CANCELLED`, PIX na assinatura sim/não) | comparação entre páginas |
| Zero billing no backend; `ClinicAccessStatus` = trial/trial_expired/active (`isConvertible`, `allowsWrites`, match sem default); status efetivo do trial por data (`ClinicTrialService.php:77-85`); `convert()` por CNPJ com lock (`:39-59`); trilha `trial` via `TrialAuditRepository` | investigadores + revisão do corte |
| `match` que explodem com casos novos: `ClinicAccessStatus.php:17-20,25-28`, `ClinicTrialService.php:65-69,79-84`, `ProvisionClinicCommand::accessLabel` (`:93-98`); leitores de `allowsWrites`: `EnsureClinicWritable:26`, `PortalRegistrationService:196`, `MeController:64`, `ProvisionClinicCommand:45` | revisão do corte |
| `EnsureClinicWritable` deixa passar todo GET e usuário sem `clinic_id`; usado em `routes/api.php:67` e `portal.php:28`; privacy POST com `withoutMiddleware`; exportações GET em `clients.php:39`, `financial.php:26,34`; privacy GET (`privacy.php:21,27`) sem exceção | investigadores |
| Default de `clinics.access_status` é `active`; `clinic:provision` sem `--trial` cria `active`; `convert-trial` converte sem plano nem prazo; 193 arquivos de teste usam a factory `active` sem assinatura | red team + revisão do corte |
| Cadastro público (`auth/register-clinic`) cria clínica em trial **sem CNPJ** até `ClinicOnboardingService::setClinicData` (`:181-207`); o `CLAUDE.md` ainda diz "não há cadastro público" (achado pré-existente) | revisão do corte |
| Comissão nasce em `ClinicalRecordService::finalize` (`:150-158`) por `uses_commission`, na finalização (não na data do atendimento); `CommissionService::tracksCommissionIn` (`:179-183`) é o predicado de leitura; faturamento vem de `appointments.price`; painel devolve faturamento a quem tem `financial.view-reports` (`DashboardService.php:89-103`) | investigadores + red team |
| Portal: `patients.view-own-portal` é do `PermissionModule::Patients` (não há módulo portal); recusa em `PortalRegistrationService` (`:180-201`); o job (`:59-89`) só testa clínica nula; papel `client` global | revisão do corte + red team |
| ML: `FeatureStoreBuildService::resolveClinics` (`:42-53`) usa `activeIds()` por `is_active`, não por acesso | revisão do corte |
| Spatie 6: `permission:` passa por `canAny` → Gate; `Gate::before` do Spatie roda primeiro; `can()` direto em `DashboardService:91`, `CommissionService:192` | red team |
| Owner pode criar e desativar outro owner (`UserPolicy.php:14,30-36`); CNPJ editável em settings (`UpdateClinicSettingsRequest.php:51`, `settings.manage-clinic`) | red team |
| `Subscription` com `LogsActivity` + `clinic_id` obrigaria entrar em `ClinicPurgeRepository::LOGGED_CLINIC_MODELS` (`ClinicPurgeActivityCoverageTest`) | revisão do corte |
| Sentry já mascara `webhookSecret`? `PiiScrubber.php:63` mascara segredos de query (conferir a chave exata no CP8) | red team |
| Frontend ignora `clinic.access`/`TRIAL_EXPIRED`; `/me` precisa continuar 200; metadado de erro no topo, nunca string em `details`; 403 sem `code` próprio é lido como falta de permissão | investigador do frontend |
| Moldes: webhook Resend (`routes/api.php:31-32`, verificador + `WebhookSignatureVerdict`, na spec), cliente HTTP (`MlServiceClient`, abstrato com `Http*Client`), auditoria (`TrialAuditRepository`), lock (`lockForUpdate`, `Cache::lock`), erro de middleware (`TRIAL_EXPIRED`), anti-flood (`EnsureFeatureStoreToken:46-61`) | investigador de infraestrutura |
| Sem canal de alerta ativo (LUX-242); dinheiro do financeiro é `decimal(10,2)` | investigador de infraestrutura |
| CAs 10–13 da LUX-256 continuam na `develop` como o card descreve | investigador do ciclo de vida |
| **Validação em Dev Mode (13/10/2026)**: `ANNUALLY` (o `YEARLY` é recusado); `externalId` repetido no produto dá erro (`products/get?externalId=` funciona: o catalog-sync busca antes de criar); cliente com `taxId` repetido devolve o mesmo `cust_`; assinatura aceita `card.maxInstallments: 1` e recusa >1; **PIX Automático indisponível nesta loja** (assinatura só `CARD`); `checkout.completed` chega **além** do `subscription.completed` e **duplicado com `id` diferentes** (idempotência pelo efeito, por `bill_`/pagamento, não só pelo `id` do evento); `payment.id` com prefixo `card_` (não `char_`: não depender de prefixo); nenhuma data de período no evento, no `GET` nem no `nextChargeAt`; `retryPolicy` enviado é gravado na `subs_` mas não volta no create; `metadata` e `externalId` ecoados no evento; HMAC e `webhookSecret` conferem; `devMode: true` em tudo; trial: `checkout.completed` com `PENDING` antes de `subscription.trial_started` (sem `completed`), `trialEndsAt` = fim do dia seguinte UTC; `change-plan` **aceita trocar de ciclo** e acumula vários `subu_` pendentes, invisíveis no `GET`; `plan_changed` chega na hora com `pendingUpdateId`/`changeSource`; delete de checkout é lógico (some do `list`, `GET` por id segue `PENDING`); reembolso de assinatura pela API recusado; reembolso de ONE_TIME devolve corpo vazio e dispara `checkout.refunded` com `reason`; página hospedada sem campo de cupom | `.claude/state/abacatepay-devmode/resultados.md` + fixtures `*.json`/`evt-*.json` |

## Desenho

### 1. Catálogo e módulos

- `PlanCode` (`essencial`, `profissional`, `premium`; `isSellable()`: Premium = false; `modules()`).
- `PlanModule` (só os que têm gate): `financial` (comissões, relatórios e exportações financeiras, faturamento do
  painel, extrato do profissional), `client_portal` (cadastro público e rotas `role:client` de agenda/histórico;
  **LGPD do titular fica fora**), `predictive_analytics` (`/analytics`, build de features). Essencial = nenhum;
  Profissional = `financial` + `client_portal`; Premium = os três. Teste = Profissional.
- Mapa `PermissionName` → `PlanModule` (nulo para o que não tem gate); `patients.view-own-portal` → `client_portal`.
- `BillingInterval` (`monthly`, `annual`). `billing_prices`: plano, intervalo, `amount_cents`, `founder`,
  `external_id` versionado (ex.: `luxclin-profissional-mensal-v1`), `gateway_product_id`, `active`. Preço travado na
  assinatura (grandfathering). Iniciais (centavos): Essencial 14700/147000; Profissional 24700/247000; fundadora
  (4 produtos) Essencial 7350/73500, Profissional 12350/123500. Dinheiro do billing é inteiro em centavos.
- **Chave `billing.enforce_modules`**: `env('BILLING_ENFORCE_MODULES', APP_ENV === 'production')` — **ligada por
  padrão em produção** (falha fechada), desligada em local/teste. Desligada, toda clínica tem todos os módulos.
- **Plano efetivo** (com a chave ligada): trial/trial_expired → Profissional; assinatura (manual ou gateway) → o
  plano dela; **sem assinatura → Essencial** (nenhum módulo pago). A migração de dados dá assinatura manual Premium
  indefinida, marcada `legacy`, às clínicas `active` existentes (hoje só internas/demo), e os seeders de demo
  (`TestUsersSeeder`, `DemoAgendaSeeder`) concedem Premium — a demo do TCC não muda.

### 2. Estados de acesso e régua

`ClinicAccessStatus` + `past_due`, `suspended`, `canceled`, `blocked`; `allowsWrites()` (trial, active, past_due),
`allowsReads()` (todos menos `blocked`), `denialCode()` (`TRIAL_EXPIRED` para trial_expired;
`SUBSCRIPTION_INACTIVE` para suspended/canceled; `CLINIC_ACCESS_BLOCKED` para blocked) — todos `match` sem default.

```text
trial ─(14d)─> trial_expired ─(90d, regra LUX-256)─> eliminação (só quem nunca pagou)
  │                 │
  └──── pagamento ──┴─> active ─(fim do período sem pagamento)─> past_due ─(7d)─> suspended ─(30d)─> blocked
                          │  ▲                                       │               │                │
                          │  └──────── pagamento (renovação ou novo checkout) ───────┴────────────────┘
                          └─(cancelada pelo owner: acesso até o fim)─> canceled ─(30d)─> blocked
```

- **Status efetivo calculado por datas na leitura** (um `ClinicAccessService` único, extraído de
  `effectiveStatus/accessOf`): cron parado não dá acesso de graça. O cron diário persiste transições, dispara
  e-mails e reconcilia.
- Gate de escrita: `EnsureClinicWritable` com `denialCode()`. Gate de leitura: middleware irmão `clinic.readable`
  (nega no `blocked`) no grupo de `routes/api.php:67` e em `portal.php:28`, com exceções explícitas por
  `withoutMiddleware`: exportações (`clients.php:39`, `financial.php:26,34` — financeiras só se o plano tinha
  `financial`), lista mínima de clientes para chegar ao PDF, `privacy.php` inteiro. `/me` e `/billing/*` ficam fora
  dos dois gates.
- Assinatura manual sem data de fim = `active` indefinida (cortesia, legado); com `--until`, segue a régua.

### 3. Pagamento: o webhook é gatilho, o gateway é a verdade

A chave do HMAC é pública; só o `webhookSecret` prova a origem, e ele pode vazar (access log do proxy, dashboard).
Por isso **nenhum evento ativa ou estende nada sozinho**: o handler extrai os ids (`subs_`, `bill_`, `char_`) e
chama `SubscriptionSynchronizer::sync`, que **consulta o gateway** (`GET /subscriptions/get`,
`GET /subscriptions/checkouts/get`) e aplica o estado confirmado: `ACTIVE`, `checkoutId` igual ao `bill_` salvo,
`customerId`, produto, valor e `devMode` do ambiente; na renovação, o `bill_` da renovação `PAID`. A mesma função
serve a reconciliação diária e o botão "verificar pagamento". Idempotência: inbox por `id` do evento + extensão de
período uma vez por `char_` (cobre o reenvio manual com `id` novo).

- **Checkout** (`POST /billing/checkout {plan, interval}`): só owner; exige CNPJ (onboarding completo); recusa plano
  não vendável; `409 RESOURCE_CONFLICT` se já há assinatura de gateway ativa (aí é troca de plano); **lock por
  clínica**; reaproveita o checkout pendente do mesmo plano/intervalo, senão apaga os pendentes no gateway antes de
  criar; cada checkout guarda a **finalidade** (`new`, `interval_switch`, `reactivation`, `upgrade_charge`);
  customer por CNPJ + e-mail do owner; cartão em **1 parcela**; `retryPolicy` cobrindo a tolerância (padrão: 4
  tentativas a cada 2 dias); produto de fundadora se a clínica tem a flag. Nunca ativa pelo `completionUrl`. Com
  assinatura no gateway, o **CNPJ congela** (só o operador troca).
- **Ativação**: `sync` confirmado → assinatura local ativa; período = pagamento + intervalo + **dias restantes do
  teste** (se pagou durante o teste) ou + dias pagos restantes (troca de intervalo/reativação); converte
  `trial`/`trial_expired` pela regra do `convert` **por `clinic_id`** (cancela a eliminação); restaura
  past_due/suspended/canceled/blocked; grava pagamento e trilha; apaga checkouts pendentes. E-mail e chamadas ao
  gateway na fila, depois do commit.
- **Assinatura inesperada** (`bill_` que não estava esperando, ou segunda `subs_` do mesmo `bill_`): cancela a
  nova no gateway + alerta para reembolso manual. **Clínica inexistente** (eliminada): 200, cancela no gateway, alerta.
- **Renovação**: período estendido uma vez por `char_`; âncora segue a do gateway (confirmar em Dev Mode se a
  renovação paga na retentativa mantém a âncora; se mantém, `novo_fim = fim_anterior + intervalo`, com
  `addMonthNoOverflow`); preço esperado = do plano agendado quando o downgrade já vale; renovação paga que chega
  depois de cancelamento local **sempre estende** (foi cobrada) + alerta.
- **Falha**: registra tentativa; a régua corre pelo relógio local (falha antes do fim local não derruba nada).
- **Cancelamento remoto** (tentativas esgotadas ou dashboard): a `subs_` morre; regularizar = novo checkout; dentro
  da tolerância mantém a fundadora.
- **Reembolso e contestação de assinatura** não têm webhook: comandos do operador `billing:refund` (registra,
  cancela no gateway, encerra o período pago) e `billing:chargeback` (suspende, tira fundadora). Reconciliação por
  extrato fica de follow-up.

### 4. Troca de plano, cancelamento e reativação

- **Upgrade** (mesmo intervalo): cobrança avulsa da diferença proporcional aos dias restantes (checkout `ONE_TIME`
  com produto ad hoc, confirmado em Dev Mode); confirmada no gateway, libera na hora e chama `change-plan` (novo
  valor no próximo ciclo). **Diferença abaixo de `billing.min_proration_cents` (R$ 5): o upgrade vale na renovação**
  (nunca grátis). Upgrade com downgrade pendente = desfaz o pendente, sem cobrança.
- **Mensal → anual**: checkout anual (`interval_switch`) pago agora; a mensal só é cancelada no gateway depois da
  anual confirmada; dias pagos restantes creditados; mudança agendada local limpa. **Anual → mensal**: só cancelando
  no fim e assinando de novo.
- **Downgrade**: agendado para o fim do período (`change-plan` + mudança local agendada), desfazível; a resposta
  lista os módulos que somem e lembra de exportar.
- **Cancelamento** (`reason` de enum obrigatório + comentário): cancela no gateway **na hora** (nunca cobrar
  depois), acesso até o fim, depois `canceled`; registra quem pediu e avisa **todos os owners**.
- **Reativação**: novo checkout; dentro do período pago, os dias restantes são creditados.
- **Fundadora**: flag dada pelo operador; checkout e troca usam o produto fundador equivalente; perde a flag ao
  entrar em `suspended`/`canceled`/`blocked`, exceto se reassinar dentro da tolerância.

### 5. Módulos fora do plano

- **Rotas**: middleware `plan.module:<módulo>` **antes** do `permission:` (a clínica sem o módulo recebe
  `PLAN_UPGRADE_REQUIRED` qualquer que seja o papel) em `financial.php` inteiro (inclui `/commissions` do
  profissional), `analytics.php` e grupo autenticado do portal. Teste de arquitetura: rota com permissão de módulo
  pago (ou do grupo do portal) exige o `plan.module` correspondente.
- **Defesa em profundidade**: sobrescrever no `User` o ponto de checagem do Spatie (`hasPermissionTo`/
  `checkPermissionTo`, confirmar na versão instalada; **não** `Gate::before`) para negar permissão de módulo fora do
  plano — cobre `can()` direto no código.
- **Domínio**: comissão gerada só com `financial` **e** atendimento com `starts_at >= financial_module_since`
  (início do período contínuo com o módulo; impede finalizar rascunhos antigos depois de um upgrade);
  `tracksCommissionIn` vira o predicado único; faturamento do painel escondido; cadastro e confirmação do portal
  recusados e o job rechecа; `ml:build-features` só para Premium com leitura liberada.
- **Saída**: `data.permissions` do `/me` mascarada pelo plano (só no `MeController`; o `UserResource` serve outras
  rotas); matriz de `/settings/permissions` com disponibilidade por módulo e update recusando módulo fora do plano;
  **nada é revogado no banco** (downgrade não destrói a matriz).
- Risco residual aceito: preço do atendimento visível na agenda e no resumo do cliente (`AppointmentResource:19`,
  `ClientRepository:144`) — o Profissional vende agregação, comissão e exportação, não o dado.

### 6. Contrato para o frontend

- `/me` continua **200 em todo estado**, sem chamada ao gateway, tolerante a nulo. `data.clinic.access` ganha
  `current_period_end`, `grace_ends_at`, `blocked_at` (mantém `status`, `trial_ends_at`, `deletion_at`). Novos:
  `data.clinic.plan {code, interval, source (trial|gateway|manual|legacy), modules[], founder, scheduled_change,
  recommended}` e `data.clinic.billing {can_manage, contact_name}`. `data.permissions` mascarada.
- `/api/v1/billing/*` (auth, throttle, `onboarding.completed`, `permission:billing.manage`, fora dos gates de
  acesso): `GET plans`, `GET subscription` (com pagamentos e recibos), `POST checkout`, `POST checkout/verify`,
  `POST subscription/change`, `DELETE subscription/scheduled-change`, `POST subscription/cancel`.
- Webhook `POST /api/webhooks/abacatepay` (fora do `/v1`, limiter próprio, na spec como o do Resend).
- Erros novos com metadado no topo: `PLAN_UPGRADE_REQUIRED` (403, `module`, `required_plan`),
  `SUBSCRIPTION_INACTIVE` (403, `status`, `blocked_at`), `CLINIC_ACCESS_BLOCKED` (403, `status`); gateway fora no
  checkout: `503 SERVICE_UNAVAILABLE`.

### 7. Respostas do webhook

| Situação | Resposta |
|---|---|
| Segredo não configurado no ambiente | **503** + `Log::error` + alerta (o gateway reentrega por 18 h) |
| `webhookSecret` errado | 401 `INVALID_SIGNATURE` + `warning` |
| Secret certo, HMAC errado | 401 + `warning` |
| `devMode` diferente do ambiente | 200 ignorado + `warning` |
| Evento repetido (mesmo `id`) ou efeito já aplicado (mesmo `char_`) | 200 |
| Gateway ainda não confirma (`PENDING`, cache de 60 s) ou API do gateway fora | 503 (reentrega) |
| Gateway contradiz o evento (não existe, outro cliente, outro valor) | 200 `rejected` + alerta |
| Assinatura/checkout desconhecido ou clínica inexistente | 200 + inbox `unmatched` + cancelamento no gateway quando couber + alerta |
| Erro interno | 500 |
| Tipo não tratado (`payout.*`, `transfer.*`, `transparent.*`, `checkout.refunded/disputed/lost`) | 200 `ignored` (refund/disputa: + alerta para o operador usar o comando) — **nunca 410** |

`webhookSecret` comparado com `hash_equals` e retirado da query antes de qualquer log; HMAC sobre o corpo bruto;
inbox `billing_webhook_events` (único por provedor + `id`, status `received/processed/ignored/unmatched/rejected/
failed`), payload podado após 90 dias (tem dado pessoal).

## Matriz de abuso e casos de borda

| # | Caso | Defesa | CP |
|---|---|---|---|
| 1 | Forja o webhook (secret vazado; HMAC é público) | evento só dispara `sync`, que confirma no gateway | 8 |
| 2 | Evento de Dev Mode na produção | `devMode` conferido no evento e no gateway | 8 |
| 3 | Reentrega do mesmo evento | inbox com `id` único | 8 |
| 4 | Reenvio manual pelo dashboard (`id` novo) | extensão uma vez por `char_`; `sync` idempotente | 8–9 |
| 5 | Eventos fora de ordem | `sync` aplica o estado atual do gateway, não o do evento | 8–9 |
| 6 | Volta da página de sucesso sem pagar | ativação só por `sync` | 7–8 |
| 7 | Dois checkouts abertos, paga os dois | lock + reaproveita/apaga pendentes; segunda `subs_` = inesperada, cancelada + alerta | 7–8 |
| 8 | Paga link antigo (não expira) depois de ativa, de cortesia ou da eliminação | pendentes apagados ao ativar/conceder/eliminar; inesperada ou clínica inexistente → cancela + alerta | 7–8 |
| 9 | Paga por outra clínica | checkout criado no servidor pela clínica do usuário; correlação pelo `bill_` salvo | 7 |
| 10 | Paga menos (cupom, produto trocado) | `sync` confere produto e valor; divergente → `rejected` + alerta | 8 |
| 11 | Webhook perdido (> 18 h) | reconciliação diária + "verificar pagamento" | 9 |
| 12 | Paga no dia em que o teste seria eliminado | purge pula clínica com checkout pendente, assinatura ou pagamento (relido no lock); FK `restrict` em assinatura e pagamento | 4, 8 |
| 13 | Usa sem pagar após o vencimento | past_due 7d → suspended 30d → blocked | 4 |
| 14 | Escreve por rota esquecida em somente leitura | gate de escrita no grupo + teste de arquitetura | 4 |
| 15 | Consulta tudo de graça para sempre | `clinic.readable` nega no `blocked`, allowlist mínima | 4 |
| 16 | Cron parado = acesso grátis | status efetivo por datas | 4 |
| 17 | 31/01 + 1 mês, UTC × fuso da clínica | `addMonthNoOverflow` em UTC, exibição no fuso, teste com relógio congelado | 4, 9 |
| 18 | PIX/retentativa paga com atraso | past_due absorve; `retryPolicy` cobre a tolerância; âncora do gateway | 7, 9 |
| 19 | Paga sempre no 7º dia para ganhar dias | renovação não reancora na data do pagamento (se o gateway mantiver a âncora) | 9 |
| 20 | Clínica suspensa gera custo (portal, ML) | portal e ML barrados por estado e plano | 4, 6 |
| 21 | Titular sem LGPD com a clínica bloqueada | privacy fora de todos os gates (clínica e titular) | 4–5 |
| 22 | Clínica bloqueada sem levar os dados | exportações na allowlist | 4 |
| 23 | Clínica `active` sem assinatura fica grátis | sem assinatura = Essencial; migração explícita; `provision`/`convert` exigem plano e prazo | 3 |
| 24 | Chave de módulos esquecida desligada em produção | padrão ligado em produção | 3 |
| 25 | Essencial chama rota paga direto | `plan.module` → 403 `PLAN_UPGRADE_REQUIRED` | 5 |
| 26 | Rota paga nova nasce sem gate | teste de arquitetura | 5 |
| 27 | `can()` direto no código escapa do gate | override do ponto de checagem do Spatie | 5 |
| 28 | Faturamento no painel do Essencial | escondido sem `financial` | 6 |
| 29 | Deixa prontuários em rascunho e finaliza após upgrade | comissão só para atendimento com `starts_at >= financial_module_since` | 6 |
| 30 | Upgrade de 1 dia grátis + downgrade em todo fim de ciclo | sem upgrade grátis: abaixo do mínimo vale na renovação | 10 |
| 31 | Upgrade no 1º dia do anual sem pagar diferença | libera só após pagar a diferença | 10 |
| 32 | Mensal→anual confundida com duplicada | finalidade no checkout; mensal cancelada só após anual confirmada | 10 |
| 33 | Re-upgrade com downgrade pendente | desfaz o pendente, sem cobrança | 10 |
| 34 | Renovação depois de downgrade agendado | preço esperado = plano agendado | 9, 11 |
| 35 | Cancela e é cobrado depois | cancelamento remoto imediato; renovação que escapar estende + alerta | 9, 11 |
| 36 | Ex-sócio owner cancela | registro de quem pediu + aviso a todos os owners; reativação sem perder dias | 11 |
| 37 | Troca de CNPJ depois de assinar quebra a correlação | correlação por `clinic_id`; CNPJ congelado com assinatura | 7–8 |
| 38 | Paciente se cadastra no portal de clínica Essencial | recusa no cadastro/confirmação + recheck no job | 6 |
| 39 | Downgrade apaga a matriz customizada | máscara sem revogar | 5 |
| 40 | Novo teste com e-mail novo / CNPJ novo / após eliminação | impressão (HMAC) de e-mail normalizado (Gmail sem `+` e pontos) e CNPJ a cada informação, sobrevive à eliminação | 2 |
| 41 | Trial vencido escreve no onboarding (CA 11) | liberado de propósito (só cadastro), com teste | 1 |
| 42 | Clínica que já pagou cai na eliminação | purge exige nunca ter tido assinatura/pagamento | 4 |
| 43 | Trial sem destinatário nunca eliminado (CA 13) | fallback admin; sem destinatário, retenção + alerta | 1 |
| 44 | Reembolso/chargeback de assinatura sem webhook | comandos do operador; alerta quando chega `checkout.refunded/disputed` | 9 |
| 45 | Usa preço de fundadora sem ser | produto dedicado só por flag do operador, sem cupom público | 3, 7 |
| 46 | Fundadora perde desconto por cartão vencido | mantém se reassinar dentro da tolerância | 4, 7 |
| 47 | Operador dá cortesia com assinatura de gateway ativa | `billing:grant` recusa; reconciliação compara produto e valor | 3, 9 |
| 48 | Cortesia esquecida | `--until` ou `--indefinite` explícito; `billing:status` lista | 3 |
| 49 | Parcelamento em 12x no mensal | cartão em 1 parcela | 7 |
| 50 | Paga no meio do teste e perde os dias | dias restantes do teste creditados | 8 |
| 51 | Alerta que ninguém vê | e-mail ao operador com anti-flood + `Log::error` (Sentry) | 1 |
| 52 | Gateway fora no checkout | 503, sem estado parcial | 7 |
| 53 | Preço muda | preço travado na assinatura | 3, 9 |
| 54 | Owner de outra clínica vê assinatura alheia | `HasTenantScope`; rotas pela clínica do usuário | 3, 7 |
| 55 | Chave de API com permissão demais | `deploy.md` lista só as permissões necessárias | 12 |
| 56 | Clínica em teste "queima" CNPJ de terceiros trocando o CNPJ em settings, e a empresa dona perde o teste | **Risco aceito** (humano, 09/10/2026). A empresa pode assinar normalmente; o operador pode conceder um período manual (`clinic:convert-trial --plan --until` para clínica em teste; `billing:grant --until` para as demais — desvio do CP3) | 2, 3 |
| 57 | Oráculo "este CNPJ/e-mail já passou pelo Luxclin" (uma resposta por clínica em teste) | **Risco aceito**: soma pouco ao oráculo que já existe (`TAKEN`) | 2 |
| 58 | Dois cadastros simultâneos com aliases do mesmo e-mail ganham os dois o teste | Serialização por impressão (lock) na conferência e na gravação | 2 |

## Pré-requisito do CP7: validação em Dev Mode (fora da máquina de checkpoints)

> **13/10/2026, decisão do humano (2ª):** **sem parada.** O CP9 começa com o formato documentado (fixtures provisórias, leitura tolerante); a conferência dos eventos reais vira o primeiro passo do CP12.
>
> **13/10/2026, decisão do humano (1ª, substituída):** a parada passa a ser **antes do CP9**. Passos 1–14, 18a, 18c e 19 feitos e
> registrados em "Contexto verificado"; o que depende de relógio (1ª cobrança pós-trial, `payment_failed`,
> cancelamento por tentativas, renovação semanal, expiração, cancelamento) e a P3 (suporte) só afetam o CP9–CP11.
> Pendentes com data em `.claude/state/abacatepay-devmode/resultados.md`.

Humano + Planner, antes do CP7, porque a documentação se contradiz. Precisa de chave de API de Dev Mode e endpoint
HTTPS público (túnel ou `webhook.site`). Payloads reais salvos em `.claude/state/abacatepay-devmode/` (fixture do
QA); respostas registradas no `plan.md` (Contexto verificado). **Roteiro pronto, com os comandos `curl` e as
novidades da doc de 10/10/2026 (`retryPolicy` padrão 3/1, `subscription.trial_started`, status `EXPIRED`):**
`.claude/state/abacatepay-devmode/roteiro.md`.
1. Assinatura aceita PIX? Como a renovação por PIX chega ao cliente?
2. Nome real do ciclo anual e status reais da assinatura; o que `GET /subscriptions/get` devolve (há data de período?).
3. A renovação paga numa retentativa mantém a âncora do ciclo ou reancora na data do pagamento?
4. O pagamento de checkout de assinatura dispara também `checkout.completed`? Reembolso pelo dashboard dispara algum evento?
5. O `externalId` aparece no evento e no `GET`? A página hospedada deixa digitar cupom?
6. Produto ad hoc + checkout `ONE_TIME` funciona com cartão e PIX? Existe `card.maxInstallments` no checkout de assinatura?
7. Checkout de assinatura expira? `paidAmount`/`payment.id` no `renewed` simulado.

## Checkpoints

| # | Título | Entrega | Como se prova |
|---|---|---|---|
| CP1 | Alerta ao operador + lacunas do teste (CA 10–13) | alerta por e-mail com anti-flood; storage da eliminação com nova tentativa; destino da clínica sem destinatário; onboarding vencido liberado | exportações 200 com conteúdo; arquivo que falhou apagado na rodada seguinte; fallback/retenção + alerta; onboarding vencido gravando |
| CP2 | Um teste por clínica | impressão de e-mail e CNPJ que sobrevive à eliminação | 2º cadastro com o mesmo e-mail (inclusive alias Gmail) ou CNPJ não ganha os 14 dias |
| CP3 | Planos, assinatura manual e `/me` | catálogo, plano efetivo, chave, `billing.manage`, cortesia/fundadora/legado por comando | `/me` com plano/módulos para trial, manual, legado e sem assinatura; chave ligando/desligando; só owner com `billing.manage` |
| CP4 | Régua de acesso | estados novos, efetivo por datas, gates de escrita e leitura, trilha, rotina, guarda do purge | escada active→past_due→suspended→blocked (e canceled→blocked) com relógio congelado, com e sem cron; exceções da allowlist |
| CP5 | Gate de módulo nas rotas | `plan.module`, erro, máscara no `/me` e na matriz, override do Spatie, teste de arquitetura | 403 `PLAN_UPGRADE_REQUIRED` em financial/analytics/portal no Essencial; matriz preservada após downgrade |
| CP6 | Gate de módulo no domínio | comissão por `financial_module_since`, painel, portal público e job, build do ML | nenhuma comissão sem módulo nem de atendimento anterior ao módulo; painel sem faturamento; portal recusa; build pula |
| CP7 | Checkout AbacatePay | cliente da API, `catalog-sync`, checkout com lock/finalidade, leitura de planos e assinatura | com `Http::fake`: URL devolvida, pendente reaproveitado/apagado, 409/422/403/503, CNPJ congelado |
| CP8 | Webhook: ativação e conversão | verificador, inbox, `sync` confirmado no gateway, conversão do teste, inesperadas, `unmatched` | pagamento converte o teste com dias creditados; evento forjado com secret válido não ativa; reentrega/reenvio sem efeito duplo; tabela de respostas |
| CP9 | Webhook: ciclo de vida e reconciliação | renovação, falha, cancelamento remoto, comandos de reembolso/chargeback, reconciliação | renovação estende uma vez por `char_` sem reancorar; régua após falha; reembolso encerra; reconciliação ativa pagamento sem webhook |
| CP10 | Mudanças imediatas | upgrade proporcional, abaixo do mínimo na renovação, mensal→anual | nada libera antes de pagar; mensal cancelada só após anual confirmada; desfaz downgrade pendente |
| CP11 | Mudanças no fim do período | downgrade agendado, cancelamento, reativação | downgrade e cancelamento valem no fim; nenhuma cobrança após cancelar; aviso a todos os owners; reativação credita dias |
| CP12 | E-mails e documentação | e-mails da régua e de fim de teste; docs, spec, `CLAUDE.md` | cada e-mail uma vez por marco; review dos docs |

**Regra do humano para todo CP (09/10/2026): nada de docblock novo** (classe, método, migration). Comentário só
quando a regra não for óbvia pelo código, e em linha. Docblock ausente ou removido não é achado de review: o
humano os remove à mão.

**Regra para todo CP que mexe em rota ou no `/me`:** regenerar `docs/api/openapi.yaml` (o CI falha com deriva) e
ajustar as tabelas dos testes de arquitetura de rota (`RoutePermissionMatrixTest`, `RouteAuthorizationArchitectureTest`).
Gravação só via Repository (`ServiceEloquentWriteArchitectureTest`). Trilha `billing` explícita (sem `LogsActivity`
nos models de billing).

### CP1 — Alerta ao operador + lacunas herdadas do teste (CA 10–13)

- **Comportamento:** `OperatorAlerter` manda e-mail para `config('billing.operator_alert_email')` (usa o envio
  existente; anti-flood por `Cache::add` no molde do `EnsureFeatureStoreToken`) e loga `error` (Sentry). (CA 12)
  arquivo que falha ao apagar na eliminação vai para `pending_file_deletions` (global) e é apagado de novo na rotina
  seguinte; o evento `purged` registra o que foi apagado de fato. (CA 13) clínica `trial_expired` sem owner ou com
  e-mail bloqueado avisa um admin com e-mail válido; sem nenhum, fica **retida** e gera alerta (uma vez por janela),
  listada por comando. (CA 11) passos de onboarding continuam fora de `clinic.writable` **de propósito** — decisão
  no doc 18. (CA 10) QA reforça `ClinicTrialWriteRestrictionTest` para 200 com conteúdo.
- **Onde, provavelmente:** `ClinicPurgeService::deleteFiles` (`:64-86`), `TrialRoutineService::run` (`:24-37`),
  `ClinicTrialService::notifyOwnerOfDeletion` (`:157-186`), `TrialRoutineOutcome` (+ `label`), migration
  `pending_file_deletions`, `app/Services/Observability/OperatorAlerter.php`, `app/Notifications/OperatorAlertNotification.php`,
  `config/billing.php` (só a chave do alerta neste CP), doc 18. Teste que muda de sentido: `ClinicTrialRoutineTest.php:309`.
- **Fica de fora:** antifraude (CP2); billing.

### CP2 — Um teste por clínica (antifraude)

- **Comportamento:** `trial_fingerprints` guarda HMAC (chave do app) de e-mail normalizado (minúsculas; Gmail sem
  `+alias` e pontos) e de CNPJ, gravado **a cada vez que um é informado** (cadastro, passo de dados, troca em
  settings) e mantido na eliminação. Confirmação de cadastro com e-mail já usado em teste de outra clínica cria a
  clínica **sem os 14 dias** (`trial_expired` imediato, e-mail explica); passo de CNPJ com CNPJ já usado encerra o
  teste na hora (caso novo em `ClinicDocumentRefusal`/trilha `trial`); `clinic:provision --trial` também confere.
- **Onde, provavelmente:** migration + model + repository (com contrato), helper em `app/Support/`,
  `ClinicRegistrationService` (`process`/`confirm`), `ClinicOnboardingService::setClinicData`, settings da clínica,
  `ClinicProvisioningService::provision`, `ClinicPurgeRepository` (não apaga), doc 07 (retenção ⚖️).
- **Fica de fora:** telefone/IP; recusar cadastro.

### CP3 — Planos, assinatura manual e `/me`

- **Comportamento:** plano efetivo por clínica (seção 1 do desenho); `/me` com `clinic.plan` e `clinic.billing`;
  `billing.manage` só no owner; comandos `billing:grant {clínica} --plan --interval --until|--indefinite` (recusa
  se há assinatura de gateway ativa), `billing:revoke`, `billing:founder --enable|--disable`, `billing:status`;
  migração de dados: assinatura manual Premium indefinida `legacy` para as clínicas `active` existentes;
  `clinic:provision` sem `--trial` e `clinic:convert-trial` exigem `--plan` e prazo e criam assinatura manual;
  seeders de demo concedem Premium.
- **Onde, provavelmente:** enums `PlanCode`, `PlanModule`, `BillingInterval`, `SubscriptionSource`; `config/billing.php`;
  migrations `billing_prices`, `clinic_subscriptions` (com as colunas de período/status/agendamento/ids de gateway
  que os CPs seguintes usam; FK `restrictOnDelete`), `clinics.founder_pricing`, `clinics.financial_module_since`;
  models com `HasTenantScope`; repositories com contrato + binding; `app/Services/Billing/EntitlementService.php`;
  `PermissionName` (case, `module`, `label`, `inMatrix=false`) + `PermissionModule::Billing` + `ClinicRole::defaultPermissions`
  (owner explícito); comandos; `MeController`/`UserResource`; seeder de preços; factories `ClinicSubscription`/`BillingPrice`
  e estado `subscribed()` na `ClinicFactory`. Testes afetados: `PermissionMatrixTest.php:73` (11 → 12 módulos).
- **Fica de fora:** gates (CP4–6); gateway (CP7+).
- **Herdados do CP2 (decisão do humano, 10/10/2026):**
  1. **Deadlock teórico.** `ClinicProvisioningService.php` ~`:100` toma o lock de CNPJ antes de inserir a clínica,
     enquanto o onboarding (`ClinicOnboardingService` ~`:187`) e as settings (`ClinicSettingsService` ~`:86-88`)
     gravam o CNPJ antes de pedir o lock em `documentInformed`. Com o `clinic:provision` e um owner gravando o
     mesmo CNPJ ao mesmo tempo, o Postgres aborta um com 40P01. O lock de CNPJ é redundante com o índice único de
     `clinics.document` (`probe-race-cnpj`): **remova o lock de CNPJ** em `createTenant` e em `documentInformed`,
     mantendo o de e-mail. Ajuste no doc 18 a frase "A criação trava o e-mail e depois o CNPJ".
  2. **Pré-existente.** O `clinic:provision` não trata `QueryException` (violação de unicidade ou deadlock) e quebra
     com erro cru. Trate com mensagem clara e código de saída de falha, no mesmo CP em que o comando passa a
     exigir `--plan`.
- **Implementado em 10/10/2026, ainda sem gates.** O humano pediu só a implementação nesta sessão; review e QA
  ficam para outra sessão. Desvios que o implementador relatou e que os gates precisam validar:
  1. **A matriz fica com 11 módulos.** `billing` não entra em `/settings/permissions` (`PermissionModule::matrix()`
     novo); o owner tem `billing.manage` no banco, mas a matriz não mostra; dar `billing.manage` ao admin pela
     matriz devolve 422. A `PermissionMatrixTest.php:73` **não** muda (o plano previa 11 → 12).
  2. **`plan.source` é `null`** na clínica sem assinatura (Essencial). O contrato do front não previa esse caso.
  3. **`billing:grant` recusa clínica em teste** e manda usar `clinic:convert-trial --plan --until`: conceder sem
     converter deixaria um `trial_expired` com assinatura, e a FK `restrict` quebraria a eliminação.
  4. **`--interval` é opcional** em todos os comandos: assinatura manual pode ter `interval: null`.
  5. **`recommended`**: `profissional` se a clínica gerou comissão ou tem cliente com conta no portal (`client` com
     senha), senão `essencial`; fora do teste, `null`.
  6. **Spec:** `scheduled_change` sai tipado como `string` no `openapi.yaml`, porque o Scribe infere pelo exemplo
     `null`. A descrição diz que é objeto. É candidato a achado de review.
  7. **Status da assinatura** é enum próprio (`SubscriptionStatus`: `active`, `ended`), com índice único parcial de
     uma `active` por clínica. O CP4 amplia.
  8. Docs além da frase pedida: doc 08 (seção "Clínica em teste gratuito"), doc 18 (linha 23 e conversão) e o
     runbook do `deploy.md`, com as opções novas dos comandos.
  9. Banco de dev: migrations do CP2 e do CP3 aplicadas (backfill de 11 `legacy`); seeders `RolesAndPermissions`,
     `BillingPrice` e `TestUsers` rodados.
  - **Testes que mudam de sentido (lista do implementador, para o QA):** `ClinicRolesTest.php:79,140,152`;
    `PermissionMatrixTest.php:133`; `MeClinicTest.php:98`; `ClinicTrialCommandsTest.php` (8 casos: helper `:27`,
    `:80`, `:104`, `:134`, `:136`); `ProvisionClinicCommandTest.php` (5 casos, helper `:23`);
    `EmailCanonicalizationTest.php:284,302,309`; `ClinicTrialRoutineTest.php:584,745`. Sem prova: outra clínica
    no `/me`, corrida real do `QueryException`, duas concessões simultâneas contra o índice parcial e o fim do
    deadlock com o lock de CNPJ removido (ver `.claude/state/cp3/axes.md`).
- **Gates, rodada 1 (10/10/2026):** review FAIL por um IMPORTANTE: o `catch (QueryException)` genérico do
  `clinic:provision` engole todo erro de banco sem `report()` e diz "nada foi criado" depois do commit do tenant.
  Junto, 7 MENORES: doc 04, `scheduled_change` tipado `string` na spec, `enforce_modules` sem padrão fechado no
  `config()`, `grantUnlessSubscribed` sem a guarda de teste, `billing:status` (UTC, status gravado, `recommended`
  calculado à toa), `PlanCode::label` sem leitor e o nome da clínica na mensagem do grant. QA PASS com 134 casos
  e 2 mutações mortas. Os oito itens voltaram ao implementador.
- **Decisão em aberto para o humano:** o `/me` do papel `client` (paciente do portal) recebe `clinic.plan`
  (`founder`, `recommended`) e `clinic.billing.contact_name` (nome do owner). O review sugere omitir. Contra:
  o portal pode precisar de `plan.modules` para avisar "portal indisponível" a partir do CP5. Pré-existente: o
  `/me` já expõe ao `client` o CNPJ, o `uses_commission` e o `access` da clínica.
- **Gates, rodada 2 (10/10/2026):** review PASS (os 8 achados resolvidos, sem regressão) e QA PASS (139 casos em
  12 arquivos). O fix tirou o `catch` do comando e classificou as falhas no `ClinicProvisioningService` em volta só
  do `createTenant`; a guarda de clínica em teste foi para o `grantTo`. Os 4 MENORES que sobraram foram distribuídos
  no CP5, CP7, CP11 e CP12. CP3 fechado e commitado pelo humano (`b05f5d1`).
- **Ao fechar o CP3 (pedido do humano, 09/10/2026):** o Planner atualiza `.claude/state/frontend-brief-lux-200.md`
  com o contrato real do `/me`: um JSON tirado de resposta de verdade (trial, manual e sem assinatura), os valores
  possíveis de cada campo e o que divergiu do planejado. A atualização entra como seção "Atualização do CP3" e é
  entregue ao humano junto com o relatório de fechamento, pronta para mandar ao front.

### CP4 — Régua de acesso por assinatura

- **Comportamento:** seção 2 do desenho: estados novos com `allowsReads()`/`denialCode()`; `ClinicAccessService`
  único (extraído de `ClinicTrialService::effectiveStatus/accessOf`); `EnsureClinicWritable` com `denialCode()`;
  `EnsureClinicReadable` (alias `clinic.readable`) + exceções explícitas; `/me` com `current_period_end`,
  `grace_ends_at`, `blocked_at`; trilha `billing` (`ActivityLogName::Billing`, `BillingActivity`,
  `BillingAuditRepository` no molde do `TrialAuditRepository`); `billing:process` diário (persiste transições,
  tira fundadora após a tolerância, apaga checkouts pendentes de clínica eliminável); `isDueForPurge` exige nunca
  ter tido assinatura, pagamento ou checkout pendente. Testável com assinatura manual `--until`.
- **Onde, provavelmente:** `ClinicAccessStatus`, `ClinicTrialService` (`:61-85`), `ClinicAccess`/`ClinicAccessResource`,
  `EnsureClinicWritable`, novo middleware + alias em `bootstrap/app.php:59-66`, `routes/api.php:67`, `portal.php:28`,
  `clients.php:39`, `financial.php:26,34`, `privacy.php:21-28`, `PortalRegistrationService:196`,
  `ProvisionClinicCommand::accessLabel`, `MeController` (descrições do Scribe), `routes/console.php`, `CLAUDE.md`
  (códigos). Testes afetados: `ClinicTrialWriteRestrictionTest` (datasets), `MeClinicAccessTest`.
- **Fica de fora:** e-mails (CP12); gateway.
- **Implementado em 10/10/2026 (sessão v9).** Desvios relatados, para os gates validarem:
  1. `canceled` é alcançável por dado via `clinic_subscriptions.canceled_at` na assinatura vigente (status
     `active`); o `SubscriptionStatus` não foi ampliado, para não mexer no índice parcial. CP9/CP11 podem rever.
  2. `billing:revoke` numa clínica bloqueada deixa a clínica sem assinatura, logo `active` no Essencial: o operador
     consegue liberar uma bloqueada revogando a assinatura. **Decisão do humano em aberto.**
  3. A fundadora só sai pela rotina; com a rotina parada a flag fica, sem efeito até o checkout.
  4. O gate de acesso roda antes do `permission:` (na bloqueada, quem não tem a permissão recebe
     `CLINIC_ACCESS_BLOCKED`, não `FORBIDDEN`).
  5. A "lista mínima de clientes" é o `GET /clients` existente, sem mudar o formato.
  6. `clinic:provision --until` mostra "active até <fim>".
  - **Não entregue (falta), vai para o CP7/CP8:** o purge recusar clínica com pagamento ou checkout pendente e a
    rotina apagar checkouts pendentes de clínica eliminável, porque `billing_checkouts` (CP7) e `billing_payments`
    (CP8) ainda não existem.
- **Gates, rodada 1 (10/10/2026):** review PASS (nenhum crítico ou importante; os 6 desvios aceitos). Menores
  distribuídos no CP5, CP6 e CP12. **Decisões do humano pedidas pelo review:**
  1. `billing:revoke` em clínica com status efetivo diferente de `active` libera a clínica (sem assinatura =
     `active` no Essencial). Recomendação: o `revoke` recusar (ou exigir confirmação) quando o status efetivo não
     for `active`.
  2. `GET /clients` na bloqueada devolve o `ClientResource` inteiro (não é "mínima"). A favor: portabilidade do
     cadastro, sem endpoint novo. Contra: a bloqueada consulta o cadastro de pacientes de graça.
  3. Observação de produto (matriz #22 parcial): a bloqueada não leva documentos clínicos nem fotos (o PDF não os
     inclui; `/clients/{c}/documents` e a timeline ficam atrás do gate).
  - Ressalva para CP9/CP11: se o cancelamento passar a gravar `status=ended`, o `currentFor` devolve nulo e a
    clínica cai em `active`/Essencial em vez de `canceled`. O cancelamento precisa manter a assinatura `active`
    com `canceled_at` até o fim do período (ou o `ClinicAccessService` precisa ler a encerrada).

### CP5 — Gate de módulo nas rotas

- **Comportamento:** seção 5 (rotas, defesa em profundidade, saída): `EnsurePlanModule` (alias `plan.module`)
  antes do `permission:`; `PlanModuleUnavailableException` renderizada como `PLAN_UPGRADE_REQUIRED`; override do
  ponto de checagem do Spatie no `User`; máscara de permissões no `MeController`; matriz com disponibilidade e
  update recusando módulo fora do plano; teste de arquitetura de rota paga.
- **Onde, provavelmente:** middleware + alias, `routes/api/{financial,analytics,portal}.php`, `bootstrap/app.php`,
  `app/Models/User.php`, `MeController`, `PermissionMatrixResource:30`, `Rules/MatrixPermission.php:17`.
- **Fica de fora:** superfícies sem rota (CP6).
- **Herdado do CP3:** o mapa `PermissionName` → `PlanModule` (`patients.view-own-portal` → `client_portal`) nasce
  aqui; o CP3 não o criou porque ficaria sem leitor.
- **Herdado do CP3 (decisão do humano, 10/10/2026):** o `/me` do papel `client` **omite** `clinic.plan` e
  `clinic.billing`, junto com a máscara de permissões do `/me`. O portal não depende desses blocos, porque reage aos
  códigos de erro (brief do front, seção 4.5). Atualize a seção "Ainda não definido" do brief do front numa
  "Atualização do CP5".
- **Herdados do review do CP4 (menores, sem nova rodada no CP4):**
  1. Estender a omissão do `client` às datas novas de `access` (`current_period_end`, `grace_ends_at`,
     `blocked_at`): elas mostram ao paciente a situação comercial da clínica.
  2. `ClinicAccessGate::denial`: as mensagens chegam ao paciente no portal ("pagamento em atraso"); para o `client`,
     usar texto neutro ("Portal indisponível no momento. Fale com a clínica."). A mensagem do `Blocked` diz "por
     falta de pagamento" também para quem chegou ao bloqueio por cancelamento: texto que sirva aos dois. Os braços
     `Suspended`/`Canceled` quase idênticos podem se juntar.
  3. `ClinicAccessStatus::followsSubscription()` é exatamente `! isConvertible()`: uma fonte só.
  4. `ClinicAccessService::statusAt` recebe `$now`, mas o ramo `Trial` usa `isTrialRunning` (relógio real): passar
     o `$now` adiante.
  5. `ProvisionClinicCommand::accessLabel` no `--resend` de clínica bloqueada mostra "blocked até <data passada>".
- **Implementado em 10/10/2026 (sessão v9).** Desvios relatados, para os gates validarem:
  1. Ordem do grupo do portal: `role:client` → `onboarding.completed` → `clinic.readable` → `clinic.writable` →
     `plan.module` → `permission:` (antes o `permission:` vinha logo depois do `role:client`), para o paciente de
     clínica bloqueada receber `CLINIC_ACCESS_BLOCKED`, não `PLAN_UPGRADE_REQUIRED`.
  2. A matriz recusa módulo fora do plano com **422 `VALIDATION_ERROR`** em `details.permissions.N`, não 403.
  3. **Congelamento na matriz:** a permissão de módulo fora do plano que o papel já tinha fica gravada mesmo quando
     o pedido a omite (o front reenviaria a matriz sem os itens travados e revogaria tudo). Contrato novo para o
     front.
  4. Para o `client`, os gates de acesso tiram `blocked_at`/`deletion_at` (ficam `status` e o texto neutro).
  5. `PLAN_UPGRADE_REQUIRED` do `client` é igual ao da equipe (`module`, `required_plan`): mostra ao paciente o plano
     da clínica. **Decisão aberta para o humano** (o front não exibe isso ao paciente).
  6. `accessLabel` corrigido em todos os estados (não só no `blocked`).
  - Matriz: cada módulo ganha `available` e `required_plan` no GET.
  - Pré-existente: o portal devolve ao paciente `ONBOARDING_INCOMPLETE` com texto para a equipe.
- **Gates, rodada 1 (10/10/2026):** review PASS (nenhum crítico ou importante; desvios 1, 2, 3, 4 e 6 aceitos; o 5
  vai ao humano). Efeito colateral do congelamento (desvio 3), para o humano saber: enquanto o módulo está fora do
  plano, a permissão congelada não pode ser revogada e volta a valer no instante do upgrade. No desvio 5, o paciente
  também recebe `required_plan` nas rotas internas (`/commissions`, `/analytics`) no Essencial. Menores
  distribuídos no CP6 e no CP12.

### CP6 — Gate de módulo no domínio

- **Comportamento:** comissão só com `financial` e `starts_at >= financial_module_since` (`EntitlementService`
  mantém o marco ao ganhar/perder o módulo); `tracksCommissionIn` como predicado único (geração, relatório,
  exportação, extrato); painel sem faturamento sem `financial`; portal: recusa no cadastro/confirmação e recheck no
  job; `ml:build-features` só para Premium com leitura liberada. `uses_commission` continua editável, sem efeito sem o módulo.
- **Onde, provavelmente:** `ClinicalRecordService` (`:150-158`), `CommissionService` (`:132`, `:179-192`),
  `DashboardService` (`:89-103`), `PortalRegistrationService` (`:54`, `:112`, `:180-201`) + `ProcessPortalRegistration`,
  `FeatureStoreBuildService::resolveClinics` (`:42-53`) + query no `ClinicRepository`.
- **Fica de fora:** rota interna do feature store (quem chama é só o serviço de ML com token; o build já filtra).
- **Herdado do CP3:** a migration de `clinics.financial_module_since` nasce aqui, junto com quem mantém o marco.
- **Herdado do review do CP4:** num endpoint público (`POST /portal/register`, `/register/confirm`), um bearer token
  de outra clínica aplica o `HasTenantScope` dessa outra clínica à consulta da `ClinicSubscription`: volta vazia,
  dá `Active` e contorna a recusa por suspensão. O CP6 usa o mesmo caminho para o plano: ler a assinatura sem o
  escopo do usuário autenticado (por `clinic_id` explícito) no portal público.
- **Herdados do review do CP5:**
  1. O override do `hasPermissionTo` (CP5) já esconde o faturamento do painel no Essencial com a chave ligada
     (`DashboardService:91`): o CP6 confere e não duplica.
  2. Performance: com a chave ligada, cada `can()` de permissão paga concedida custa 2 consultas (`clinics->find` +
     `currentFor`), sem memória na requisição, e o `app(EntitlementService::class)` é resolvido a cada `can()`
     verdadeiro (inclusive no `seesFullPatientIdentity()` por item do `ClientResource`). Checar o `planModule()`
     antes de resolver o service e guardar os módulos da clínica por requisição.
  3. `EntitlementService`: `allowsPermission` lê a clínica pelo repositório e `visiblePermissions` pela relação;
     um caminho só.
  4. `PlanModule::requiredPlan()` depende da ordem de `PlanCode::cases()`: tornar explícito.
  5. `UserResource` (parâmetro bool `withSubscriptionDates`) × `ClinicAccessResource::withoutSubscriptionDates()`
     (fluente): o mesmo interruptor em dois estilos.

### CP7 — Checkout AbacatePay

- **Contrato fechado com o front em 13/10/2026 (brief v2, "Atualização de 13/10"):** o 409 do checkout só vale para assinatura de gateway ativa sem `canceled_at` (com cancelamento agendado o checkout é reativação); `GET /billing/subscription` devolve `data: null` só sem assinatura **e** sem checkout pendente — com pendente e sem assinatura, objeto com `plan`/`status` efetivos, `interval`/`current_period_end` null, `payments: []`; `status: active` com `pending_checkout` é válido.
- **Decisões do humano sobre o CP6 (13/10/2026):** desvio 1 aceito (o ML exclui a bloqueada mesmo com a chave
  desligada: a chave governa só os **módulos**, a régua de acesso nunca dependeu dela); desvios 2, 3 e 4 aceitos
  pela recomendação do review. **Desvio 5: sem limite desde a criação** — fix no CP6 (#91), rodada 2:
  `financial_module_since` nulo com o módulo = sem limite inferior (a clínica nunca perdeu o módulo desde que
  nasceu); perder o módulo grava um instante (não volta a nulo); ganhar depois de ter perdido grava o instante do
  ganho. O abuso do upgrade (rascunhos antigos finalizados depois do upgrade) continua barrado.
- **Herdado (decisão do humano, 13/10/2026): corrigir nesta task, sem card novo.** `PremiumForExistingClinicsTest`,
  caso "semeia a agenda de demonstração…", falha de forma intermitente com `appointments_professional_no_overlap`
  no `DemoAgendaSeeder:251`, dependente do relógio real. Pré-existente ao CP6. Achar a causa (depuração
  sistemática) e corrigir neste CP.
- **Herdado do review do CP6:** a ativação pelo gateway precisa rodar a mudança dentro de `EntitlementService::trackFinancialModuleSince` (o `refreshFinancialModuleSince` saiu no fix do desvio 5)
  (senão a clínica que assina Profissional pelo checkout fica sem comissão); o mesmo vale no CP8 e no CP10.
- **Aviso ao front (pedido de 13/10/2026):** ao fechar, registrar a forma da recusa do Premium no checkout numa seção "Atualização do CP7" do `.claude/state/frontend-brief-lux-200.md` (v2) e mandar mensagem curta à sessão do frontend.

- **Ajustes da validação em Dev Mode (13/10/2026):** `billing:catalog-sync` busca por `externalId`
  (`products/get?externalId=`) antes de criar, porque o repetido dá erro; ciclo anual é `ANNUALLY`; checkout de
  assinatura com `methods: ["CARD"]` (PIX Automático indisponível; `method` do `GET /billing/subscription` fica
  `card` até alguém habilitar) e `card.maxInstallments: 1`; `metadata` com `clinic_id` e finalidade; leitura do
  checkout por `subscriptions/checkouts/get` (a rota `/checkouts/get` recusa checkout de assinatura); apagar
  pendente é lógico (o `GET` por id continua `PENDING`): o estado local manda, não o `GET`. Fixtures reais em
  `.claude/state/abacatepay-devmode/` para os testes com `Http::fake`.
- **Comportamento:** seção 3, "Checkout": cliente da API; `billing:catalog-sync` (cria no gateway os produtos que
  faltam, idempotente por `externalId`); `POST /billing/checkout` com lock, reaproveitamento, finalidade, 1 parcela,
  `retryPolicy`, fundadora; `GET /billing/plans` (vendáveis, preços, módulos, recomendado: Profissional se gerou
  comissão ou teve cliente no portal durante o teste); `GET /billing/subscription`; CNPJ congelado com assinatura
  de gateway (settings recusa; só o operador troca).
- **Onde, provavelmente:** `app/Services/Billing/Contracts/PaymentGatewayInterface.php`,
  `app/Services/Billing/AbacatePay/HttpAbacatePayClient.php` (molde `MlServiceClient`: Bearer, timeouts, sem
  redirect, validação de contrato, exceção sem segredo), `PaymentGatewayUnavailableException` (503),
  `config/services.php` + `.env.example`, migration `billing_checkouts`, `routes/api/billing.php` (no grupo de
  `routes/api.php:57`, fora do de `:67`), controllers/requests/resources em `Api/V1/Billing`, `CheckoutService`,
  limiter `billing-checkout`, binding no `AppServiceProvider`, `UpdateClinicSettingsRequest`/Rule do CNPJ.
- **Contrato combinado com o frontend** (`.claude/state/frontend-brief-lux-200.md`, v1, 09/10/2026):
  - `completionUrl` e `returnUrl` do checkout = `config('app.frontend_url')` + **`/billing/return`** (a sessão do
    frontend trocou o `/assinatura/retorno` em 10/10/2026: o front usa rotas em inglês, `/billing`,
    `/billing/plans` e `/billing/return`), com o caminho em `config/billing.php`;
  - `POST /billing/checkout` → **201** `{"data": {"checkout_url": ...}}`; sem CNPJ → **422** com `details.document`;
  - `GET /billing/plans` → lista com `code`, `name`, `modules`, `recommended` e `prices[{interval, amount_cents}]`,
    já com o preço de fundadora quando couber;
  - `GET /billing/subscription` → plano, intervalo, estado, `current_period_end`, `cancel_at_period_end`,
    `scheduled_change`, `payments[{paid_at, amount_cents, method, receipt_url}]` e o checkout pendente.
  Se algum nome mudar, atualize o brief do frontend numa seção "Atualização do CP7".
- **Respostas à sessão do frontend (10/10/2026), que viraram contrato** (o front já mocka por elas; mudar
  qualquer uma exige avisar o front):
  - **CP5, `PLAN_UPGRADE_REQUIRED`:** `module` com os valores de `PlanModule` (`financial`, `client_portal`,
    `predictive_analytics`); `required_plan` é o **code** (`profissional`, `premium`), nunca o nome.
  - **CP4:** `SUBSCRIPTION_INACTIVE` traz no topo `status` (o `access.status`: `suspended` ou `canceled`) e
    `blocked_at`; `CLINIC_ACCESS_BLOCKED` traz só `status` (`blocked`); o `TRIAL_EXPIRED` de hoje já traz
    `deletion_at` no topo.
  - **CP6, painel:** `GET /api/v1/dashboard` continua 200; sem o módulo `financial`, `data.today.revenue` vem
    `null` (a chave fica), igual ao que já acontece sem `financial.view-reports`.
  - **CP7, `GET /billing/subscription`:** `{"data": {plan, interval, status, current_period_end,
    cancel_at_period_end, scheduled_change, payments: [{paid_at, amount_cents, method, receipt_url}],
    pending_checkout: {checkout_url, plan, interval, created_at} | null}}`; `method` é enum minúsculo `card` |
    `pix` (`pix` só se a validação em Dev Mode confirmar); clínica sem assinatura nenhuma → **200 com
    `data: null`** (nunca 404).
  - **CP7, semântica das datas (segunda pergunta do front, 10/10/2026):** `current_period_end` é sempre o fim do
    período pago e não muda ao longo da escada (no passado em `past_due`/`suspended`/`canceled`/`blocked`; null em
    manual sem fim); `cancel_at_period_end` = `canceled_at` preenchido, e **continua true depois do fim** (só a
    reativação, que é assinatura nova, zera).
  - **CP7, `GET /billing/plans`:** só os planos vendáveis; o Premium **não** vem, e o front monta o "em breve".
  - **CP9, `POST /billing/checkout/verify`:** corpo vazio (age sobre o checkout pendente da clínica); responde 200
    com o mesmo corpo do `GET /billing/subscription`; 429 `TOO_MANY_REQUESTS` com `Retry-After`.
  - **CP10/CP11, `POST /billing/subscription/change`:** upgrade → **201** `{"data": {checkout_url, amount_cents}}`;
    downgrade e upgrade abaixo do mínimo → **200** `{"data": {scheduled_change, lost_modules}}` (`lost_modules`
    com valores de `PlanModule`, vazio no upgrade).
  - **CP11, `POST /billing/subscription/cancel`:** responde 200 com o corpo do `GET /billing/subscription`. Lista
    de `reason` **provisória** (fecha no CP11): `too_expensive`, `missing_features`, `not_using`,
    `switching_provider`, `closing_business`, `other`.
- **Herdados do CP4:** (1) o checkout confere o status efetivo antes de usar o preço de fundadora
  (`ClinicAccessStatus::losesFounderPricing`), porque a flag só sai pela rotina; (2) com `billing_checkouts`
  criada, `isDueForPurge` passa a recusar clínica com checkout pendente e o `billing:process` apaga os checkouts
  pendentes de clínica eliminável (o CP8 faz o mesmo para `billing_payments`).
- **Herdado do CP3:** `PlanCode::isSellable()` ainda não tem leitor. Ganha leitor aqui, no `GET /billing/plans` e na
  recusa de plano não vendável no checkout.
- **Fica de fora:** webhook (CP8); trocas (CP10–11).

### CP8 — Webhook: ativação e conversão

- **Comportamento:** seções 3 e 7: rota, verificador (`WebhookSignatureVerdict`, match sem default), inbox
  idempotente, `SubscriptionSynchronizer::sync` confirmando no gateway, `subscription.completed` ativando/
  convertendo (com dias do teste creditados)/restaurando, `convert` por `clinic_id` com `findForUpdate`,
  assinatura inesperada e clínica inexistente (cancela no gateway + alerta), `unmatched`, poda da inbox,
  `webhookSecret` fora dos logs (conferir `PiiScrubber`).
- **Onde, provavelmente:** `app/Http/Controllers/Api/Webhooks/AbacatePayWebhookController.php`,
  `app/Services/Billing/AbacatePay/AbacatePaySignatureVerifier.php`, migrations `billing_webhook_events` e
  `billing_payments` (FK `restrict`), `SubscriptionSynchronizer`, `ClinicTrialService::convert`, rota ao lado de
  `routes/api.php:31` com limiter `billing-webhook`, atributos Scribe.
- **Fica de fora:** renovação/falha/cancelamento (CP9).

### CP9 — Webhook: ciclo de vida e reconciliação

- **Decisões do humano (13/10/2026, modo escolha):** (1) **regularizar `past_due`/`suspended` = checkout novo**:
  `POST /billing/checkout` aceito nesses estados mesmo com a `subs_` antiga ainda ativa no gateway; a antiga só é
  cancelada no gateway **depois** que a nova for confirmada (sem cobrança em dobro; se a antiga renovar paga no meio,
  tratar como renovação e a nova como inesperada/reembolso, com alerta). (2) **Âncora da renovação paga em retentativa =
  fim anterior + intervalo** (`addMonthNoOverflow`/`addYearNoOverflow`), conferida no CP12. Fixtures do `renewed`,
  `payment_failed` e `cancelled` são **provisórias** (formato documentado; leitura tolerante ao `payment` presente ou
  ausente no `payment_failed`, contradição E3).

- **Pergunta do front (13/10/2026), fecha aqui:** como o owner regulariza `past_due`/`suspended`. Hoje o checkout dá 409 enquanto a `subs_` do gateway está ativa sem `canceled_at` (as retentativas ainda correm). Decidir: (a) existe URL da AbacatePay para trocar o cartão da assinatura? (perguntar ao suporte junto com a P3); (b) checkout novo aceito em `past_due`/`suspended` cancelando a `subs_` antiga só depois do novo pago (sem cobrança em dobro); (c) depois das tentativas esgotadas (`subscription.cancelled` → `canceled_at`), o checkout novo regulariza. Atualizar o brief do front em "Atualização do CP9".

- **Herdado do review do CP7:** `CheckoutService::purposeFor` dá 409 para assinatura de gateway sem `canceled_at` em qualquer status. Quando o gateway cancelar por tentativas esgotadas (`subscription.cancelled`, `max_payment_retries_exceeded`), gravar `canceled_at` (ou relaxar a regra), senão a clínica não regulariza pelo checkout.

- **Comportamento:** `renewed` (via `sync`; uma vez por `char_`; âncora conforme a validação; preço esperado do
  plano agendado; renovação após cancelamento local estende + alerta); `payment_failed` registra; `cancelled`
  atualiza a `subs_`; `checkout.refunded/disputed` → alerta; comandos `billing:refund` e `billing:chargeback`;
  `billing:reconcile` diário (pendentes pagos, `subs_` canceladas lá, produto/valor divergente) e
  `POST /billing/checkout/verify` (throttle forte) chamando o mesmo `sync`.
- **Onde, provavelmente:** `SubscriptionSynchronizer`, handlers, comandos, `routes/console.php`.
- **Fica de fora:** conciliação por extrato (follow-up).

- **Decisões do humano na rodada 1 do CP9 (13/10/2026, modo escolha):** chargeback cancela a assinatura no gateway
  (aceito); `canceled` só quando `canceled_at <= current_period_end`, o cancelamento pelo gateway depois do fim segue a
  régua do atraso (aceito); **renovação perdida coberta pelo `billing:reconcile`** (aplica a renovação paga que faltou);
  **estorno de pagamento de assinatura antiga só registra** (marca o pagamento, trilha, alerta; não toca na vigente);
  **regularização: início no pagamento** (a decisão de descontar os dias de atraso foi revista na rodada 2: a assinatura
  nova nasce no gateway na data do pagamento e não ancora para trás, então o período local a partir do fim vencido
  ficaria D dias atrás da cobrança em todo ciclo; risco aceito: até 7 dias de `past_due` usados ficam de graça); **`cancel_at_period_end` só quando `canceled_at <= current_period_end`**.

### CP10 — Mudanças imediatas: upgrade e mensal→anual

- **Aviso ao front (pedido de 13/10/2026):** ao fechar, registrar a recusa de anual→mensal em "Atualização do CP10" do brief do front e avisar a sessão do frontend.

- **Comportamento:** seção 4, "Upgrade" e "Mensal → anual", via `POST /billing/subscription/change`.
- **Onde, provavelmente:** `PlanChangeService`, cobrança avulsa no `PaymentGatewayInterface`, handler de
  `checkout.completed` da cobrança avulsa (via `sync` da cobrança), colunas de mudança agendada.
- **Fica de fora:** downgrade e cancelamento (CP11).

- **Decisão do humano no CP10 (13/10/2026, modo escolha): pedir o `change-plan` só na véspera.** A troca agendada
  (upgrade abaixo do mínimo no CP10; downgrade no CP11) fica só local; a rotina diária pede o `change-plan` ~1 dia
  antes da renovação. Desfazer vale até a véspera (o `change-plan` da AbacatePay acumula `subu_` e não há como retirar
  um). Pedido falho perto da data → (revisto na rodada 3 do CP10) a renovação no preço antigo é aceita e a troca passa
  para a cobrança seguinte; só o upgrade pago com `change-plan` falho segue recusado com alerta.
  Implementar na rodada 2 do CP10; o CP11 reaproveita.

### CP11 — Mudanças no fim do período: downgrade, cancelamento e reativação

- **Herdados do review da rodada 4 do CP10 (decisão do humano: corrigir aqui):** (1) piso de 8 dias em
  `GatewayPlanChangeService::nextChargeAt` sem margem — somar 1×`retry_every_days` (a última retentativa cai exatamente
  em cobrança + 8 dias; aviso atrasado reabre o problema da retentativa recusada); (2) `SubscriptionLifecycleService::
  postponeScheduledChange` dispara trilha e alerta falsos quando a reconciliação recupera renovação antiga e a troca
  agendada ainda é futura — só empurrar quando a data muda/já passou; (3) `BillingRefusedRenewalRepository::record` com
  `firstOrCreate` fora de lock dá 500 na reentrega simultânea — usar `insertOrIgnore`/`upsert`. Risco conhecido a
  documentar (CP12): cobrança que o Luxclin não registra deixa até 8 dias de 409 no upgrade a cada ciclo, sem alerta.

- **Herdado do review do CP10 (pré-existente CP8/CP9, Importante):** com crédito maior que a janela de retentativas
  (~8 dias), o gateway cancela por tentativas esgotadas antes do fim local e a clínica cai na régua da cancelada (sem os
  7 dias de tolerância, perde a fundadora). Corrigir aqui: gravar o motivo do cancelamento e tratar
  `max_payment_retries_exceeded` sempre pela régua do atraso (ou dimensionar o `retryPolicy`). Também: troca agendada
  com dias creditados vale na renovação do gateway (fim − R), antes do `effective_at` exibido — considerar no downgrade.

- **Contrato fechado com o front em 13/10/2026:** no `cancel`, `comment` é opcional (ausente ou `null`; vazio vira `null`); limite de tamanho fecha aqui.
- **Aviso ao front (pedido de 13/10/2026):** ao fechar, registrar a resposta do `DELETE scheduled-change` e a lista final de `reason` em "Atualização do CP11" do brief do front e avisar a sessão do frontend.

- **Comportamento:** seção 4, "Downgrade", "Cancelamento" e "Reativação": `POST /billing/subscription/change`
  (downgrade), `DELETE /billing/subscription/scheduled-change`, `POST /billing/subscription/cancel`; aplicação no
  fim do período pela rotina; aviso a todos os owners.
- **Onde, provavelmente:** `PlanChangeService`, `CancellationService`, enum `CancellationReason`, `billing:process`.
- **Herdado do CP3:** na spec e no Scribe do `MeController`, `scheduled_change.interval` deve ser `nullable` e as
  subpropriedades (`plan`, `interval`, `effective_at`) precisam de descrição.

- **Decisões do humano na rodada 1 do CP11 (13/10/2026, modo escolha):** o plano menor do downgrade é resolvido **na
  leitura** assim que o fim do período passa (a rotina só grava a mudança e o marco); a reativação em outro plano
  **converte os dias pagos pelo preço** dos dois planos (aceito; avisar o front).

### CP12 — E-mails e documentação

- **Organização (decisão do humano, 13/10/2026):** CP12 único, código primeiro (e-mails + herdados de código), gates;
  depois documentação e, por último, a conferência dos eventos reais do Dev Mode (1ª cobrança 14/10 ~21h BRT; semanal
  20/10 ~09:22 BRT; trocar a URL do webhook.site antes de 20/10 09:10 BRT).
- **Decisões de e-mail (humano, 13/10/2026, modo escolha):**
  - Destinatários: **todos os owners ativos** com e-mail entregável; sem nenhum, um admin ativo; sem nenhum, alerta ao
    operador. Vale para todos os e-mails de cobrança e do teste.
  - Falha de pagamento: **uma vez por ciclo** (1ª falha do período).
  - D+5 contado do **fim do período local**; aviso de bloqueio **único, 7 dias antes** de `blockedAt`.
  - Pagamento confirmado: **PDF anexo** (recibo simples via `DompdfRenderer`): dados do Luxclin e da clínica (nome,
    CNPJ), valor, plano, ciclo, período, data, forma de pagamento, id do pagamento, "Este documento não é nota fiscal".
    Em **todo** pagamento confirmado (ativação, reativação, regularização, renovação, diferença do upgrade, anual).
  - Estorno → e-mail de cancelamento efetivado; chargeback → e-mail de suspensão com texto próprio.
  - Teste: D-4, D-1 e D0 no fuso da clínica (rotina das 04:00), todos com o plano recomendado na hora do envio; D0 no
    `expire`; clínica que já assinou não recebe.
  - Cancelada: cancelamento efetivado, aviso de bloqueio e bloqueio (cancelada em atraso segue a régua do atraso).
  - Downgrade aplicado: na gravação, com os módulos perdidos e lembrete de exportar. Upgrade agendado aplicado na
    renovação: e-mail único de renovação com plano novo.
  - Marca: tabela com índice único (clínica, marco, chave do ciclo); protocolo de 3 passos do `ClinicTrialService`.
  - Nenhum e-mail depois do bloqueio. pt-BR, tom do `TrialDeletionWarningNotification`. Link de falha/D+5: `/billing`
    com "Regularizar".

- **Correções da rodada 1 de gates do CP12 (humano, 14/10/2026, modo escolha):**
  1. D0 do teste que falha no despacho conta como `Failed`: `clinic:process-trials` sai 1 e alerta o operador (a clínica vence mesmo assim).
  2. Estorno/contestação: o `PaymentReversalService` passa o tipo de estorno direto ao aviso; o texto segue o pagamento estornado, não o último.
  3. Aviso de evento (recibo, falha, cancelamento agendado/efetivado, plano menor) que falha no despacho ganha **nova tentativa pela rotina**: fica pendente e o `billing:process` tenta de novo no dia seguinte (sem duplicar o que já saiu).
  4. D+5 contado em **dias no fuso da clínica**, como os lembretes do teste.
  5. Texto do cancelamento efetivado ("segue até X" × "só consulta") decidido **no instante do evento** e passado ao e-mail, não no `isFuture` da montagem.
  6. Aviso de eliminação do teste (CP1) passa à regra de destinatários do CP12: todos os owners ativos → admin ativo → alerta.
  - Desvios aprovados: upgrade com e-mail único e recibo; avisos de prazo só para assinatura paga pelo gateway; recibo depende de `MAIL_LEGAL_LINE` (vai ao `deploy.md`).
- **Correções da rodada 2 de gates do CP12 (humano, 14/10/2026, modo escolha):** (1) aviso de eliminação com envio parcial grava a marca com quem já recebeu, como o `ClinicNoticeService`; (2) `payload` da marca zerado ao gravar o envio (minimização LGPD); (3) segundo evento do mesmo marco e ciclo com pendente atualiza o `payload` em vez de manter o do primeiro; (4) falha geral do `retryPendingNotices` sem rótulo no campo `clinicId` do `BillingNoticeEntry`. Para o doc 19: falha dentro da fila (SMTP/PDF no worker) fica fora da retentativa da rotina (só os `tries` do job).
- **Correções da rodada 3 de gates do CP12 (humano, 14/10/2026, modo escolha):** (1) comentário do `ClinicNoticeMarkRepository::record` sem ambiguidade e na largura do arquivo; (2) despacho parcial do aviso de eliminação com a clínica assinando antes da marca também sai com falha (não 0); (3) a nova tentativa não sobrescreve com payload antigo o payload de um evento mais novo do mesmo marco e ciclo.
- **Review de docs, rodada 2 (humano, 14/10/2026, modo escolha):** o `subscription.payment_failed` gravava a trilha e mandava o e-mail de falha sem consultar o gateway, contra a regra "nenhum evento tem efeito sem confirmação no gateway". Decisão: **confirmar no gateway antes de gravar e avisar** (mudança de código; reabre os gates de código do CP12). Os docs descrevem o comportamento novo.
- **Conferência do Dev Mode dispensada (humano, 14/10/2026):** a V1 precisa fechar até 21/10/2026 com o deploy; não se espera a renovação semanal de 20/10 nem a falha. Fica como risco aceito: `subscription.renewed`, `subscription.payment_failed` (com e sem objeto `payment`, contradição da doc) e `subscription.cancelled` por tentativas esgotadas seguem o formato da documentação (`pages/webhooks/events/subscriptions`), sem evento real. Observado em 14/10: a 1ª cobrança depois de um trial do gateway chega como `checkout.completed` PAID com o mesmo `bill_` (o Luxclin não usa trial do gateway).
- **Herdados do review da rodada 3 do CP11 (Menores):** (1) `PlanChangeService::settledSubscription` — quando
  `applyDue` devolve null, reler a assinatura (corrida com a rotina das 04:15 que aplica o downgrade entre a leitura sem
  lock e o lock); (2) `BillingPaymentRepository::latestPeriodAmountInPlan` casa o pagamento ao plano pelo valor (preço
  ativo ou não) — risco em reajuste futuro; caminho robusto é gravar `billing_price_id` no pagamento; (3)
  `app/Support/Scribe/NullObjectResponseFields.php` depende dos internos do Scribe — documentar em
  `docs/arquitetura/14-documentacao-da-api.md` e conferir a cada upgrade. Pré-existente: mensagem do 409 do `kindOf`
  ("não pode ser desfeita") quando o pedido é de upgrade sobre downgrade já cobrado.

- **Herdados do CP9 para a conferência do CP12:** formato real do `renewed`/`payment_failed`/`cancelled` (fixtures
  `tests/Support/abacatepay/provisorias/`), se `subscriptions/checkouts/get` lê o `bill_` de renovação (senão toda
  renovação vira 503 + alerta), formato e filtro `startDate` de `subscriptions/checkouts/list`, 404 × 400 do
  `subscriptions/get`, status remoto fora de ACTIVE/CANCELLED, âncora na retentativa (suporte), dedupe do
  `payment_failed` (o e-mail por falha depende dele), `readableDate` aceitando datas relativas; `CancelReplacedSubscription`
  sem `failed()`; renovação de assinatura desconhecida só alerta.
- **Herdados do CP10 para a conferência do CP12:** se a AbacatePay encadeia a âncora (dias 29–31) — o código assume
  encadear; rotina `billing:reconcile` parada por mais de 36 h antes da cobrança (a troca agendada não é pedida e a
  renovação vem no preço antigo, recusada com alerta); `subu_` órfão quando o `change-plan` passa no gateway e o commit
  local falha; delete de checkout ONE_TIME; assinatura anual com upgrade pago bloqueia outra troca por até 12 meses
  (relevante quando o Premium entrar à venda).
- **Pré-existente apontado no CP10:** a recuperação de renovação perdida (`BillingReconciliationService`) só dispara com o fim local vencido; com dias creditados a recuperação atrasa até R dias e o upgrade fica em 409 nesse intervalo. Avaliar no CP11/CP12 usar a próxima cobrança calculada pela âncora.
- **Pré-existente apontado no CP11:** `BillingReconciliationService::retryDays()` em 8 dias × piso de 10 do `nextChargeAt` — alinhar.
- **Primeiro passo do CP12 (decisão do humano, 13/10/2026; comentário no card LUX-200):** busca dos eventos reais
  pendentes do Dev Mode no webhook de teste (1ª cobrança pós-trial, `payment_failed` 1 e 2, `subscription.cancelled`
  por tentativas esgotadas e pelo cancelamento manual, renovação semanal, expiração do checkout pendente, reembolso pelo
  painel) e comparação com as fixtures provisórias dos testes do CP9–CP11; respostas do suporte (âncora na retentativa,
  URL de troca de cartão, PIX Automático). Divergência vira correção antes do merge e do deploy da stack.

- **Herdados do CP8 (review):** `deploy.md` diz que a loja da AbacatePay é exclusiva do Luxclin (o webhook cancela assinatura desconhecida); mascarar `webhookSecret` no formato de log do proxy (o gateway põe o segredo na URL; ler por header não resolve); doc de billing: o descarte de checkout segura a linha durante o delete no gateway (até ~10 s) e o webhook concorrente pode chegar a ~30 s com gateway lento; caso raro de delete ok no gateway + commit local falho (próximo `open` recebe 404 → 503); e-mail de pagamento confirmado.

- **Comportamento:** e-mails ao owner (pagamento confirmado com recibo, falha com link, D+5 da tolerância,
  suspensão, aviso de bloqueio, bloqueio, cancelamento agendado e efetivado, downgrade aplicado, upgrade confirmado,
  fim de teste D-4/D-1/D0 com o plano recomendado), um por marco (marca persistida). Docs: novo
  `docs/arquitetura/19-assinatura-e-cobranca.md`; atualizar 18, 08, 07, 15; `deploy.md` (env, registro do webhook
  e eventos, permissões mínimas da chave, `catalog-sync`, chave de módulos, scheduler, segredo fora do access log
  do proxy); `CLAUDE.md` (códigos, rotas, billing, corrigir "não há cadastro público"); spec.
- **Onde, provavelmente:** `app/Notifications/Billing*`, `billing:process`, `TrialRoutineService` (lembretes).
- **Herdados do CP1 (decisão do humano em 2026-10-09: corrigir aqui, sem nova rodada no CP1):**
  1. `docs/arquitetura/18-teste-gratuito-ciclo-de-vida.md` ~`:137-138`: a célula do onboarding está quebrada em
     duas linhas; no GFM a segunda vira uma linha nova da tabela. Junte a célula numa linha só.
  2. Doc 18 ~`:33-34`: "de um owner ou ... de um admin" precisa de "ativo".
  3. Doc 18 ("Relê com lock", "O e-mail sai antes da marca") e linha `estado mudou…` do runbook no `deploy.md`:
     completar o risco residual. Uma execução manual simultânea à do agendador pode mandar 2 e-mails no mesmo
     dia, e a conversão entre a escolha e o despacho também deixa o e-mail enviado sem marca.
  4. `app/Services/Clinic/ClinicTrialService.php` ~`:149-153` (docblock): a falha no despacho não deixa nem
     e-mail nem marca; o "qualquer falha deixa e-mail sem marca" está errado.
  5. `TrialRoutineOutcome::Unchanged` na conversão durante o despacho: o comando mostra "estado mudou antes do
     processamento, nada feito", mas o e-mail já saiu. Use um rótulo/resultado verdadeiro para quem opera.
  6. Atualize a cópia versionada `docs/planejamento/lux-200-assinatura-e-checkout.md` para a versão corrente
     deste `plan.md`.
- **Herdados do CP2 (decisão do humano, 10/10/2026):**
  1. `docs/arquitetura/07-lgpd-privacidade.md` ("As impressões de quem já teve teste", "conferir se ele já teve
     teste", "depois da eliminação do anterior") e o docblock de `ClinicProvisioningService` ~`:72-73` ("em teste se
     o e-mail ainda não teve um") ainda dizem "já teve teste". A regra é "já passou pelo Luxclin", como diz o doc 18.
  2. E-mail de confirmação: "sem um **novo** período de teste" soa estranho para quem veio de um `provision` sem
     `--trial`. Use um texto neutro. A resposta HTTP continua cega, e o QA afirma "sem um novo período de teste" no
     `ClinicTrialReuseTest`: se mudar, avise o QA.
  3. `docs/deploy.md`, linha da `TRIAL_FINGERPRINT_KEY`: "antes da primeira clínica criada no ambiente" só vale
     para ambiente novo. Troque pela instrução robusta "preencha antes de subir esta versão".
  4. Docs 07/18: as clínicas anteriores ao deploy não têm impressão, porque não há preenchimento retroativo. Diga isso.
- **Herdados do CP3:** `docs/deploy.md` precisa dizer que, em ambiente existente, o `db:seed
  --class=RolesAndPermissionsSeeder` roda de novo (sem `billing.manage` no catálogo o `clinic:provision` falha com
  `permissionCatalogMissing`), documentar o `BillingPriceSeeder` e a `BILLING_ENFORCE_MODULES` (comentada no
  `.env.example` de propósito: declarada vazia, desligaria a chave em produção).
  Também: no doc 04 (`:69-70`), quebrar a linha larga e corrigir "é assim que permissão nova do catálogo chega ao
  dono", que agora só vale para a matriz ou para o que entra explicitamente nos defaults do owner. No
  `DemoAgendaSeeder` (`:73`), trocar a exceção crua em clínica em teste por `$this->command->error(...)`, como o
  ramo "nenhuma clínica" já faz.
- **Herdados do review do CP4:** doc 18 cita `ClinicTrialService::allowsWrites` como fonte única (agora é o
  `ClinicAccessService`) e diz "método seguro passa sem consultar o banco" (o `clinic.readable` consulta);
  `deploy.md`, tabela do scheduler sem o `billing:process` (04:15); `docs/arquitetura/README.md:40` sem
  `SUBSCRIPTION_INACTIVE`/`CLINIC_ACCESS_BLOCKED`; descrição do Scribe para `blocked` no `MeController` sem o
  `GET /clients` (regenerar a spec).
- **Herdado do review do CP5:** a lista de códigos do `docs/arquitetura/README.md` ganha `PLAN_UPGRADE_REQUIRED`.
  A spec por endpoint não documenta `PLAN_UPGRADE_REQUIRED` (nem `TRIAL_EXPIRED`/`SUBSCRIPTION_INACTIVE`/
  `ONBOARDING_INCOMPLETE`): decidir se o doc 14 explica os 403 transversais num lugar só.
- **Fica de fora:** WhatsApp; mensagens de reativação pós-cancelamento (E4).

## Riscos e decisões em aberto

- ⚖️ **Termos**: tolerância 7 dias, bloqueio após 30 dias de leitura, cancelamento sem reembolso proporcional no
  mensal, anual, arrependimento de 7 dias (CDC), dias de teste creditados. → advogado.
- ⚖️ Retenção da impressão antifraude (LGPD) e guarda pós-cancelamento (LUX-139).
- Documentação da AbacatePay inconsistente → validação em Dev Mode antes do CP7; leitura tolerante a campos novos.
- PIX na assinatura pode não existir → se só cartão, PIX fica para follow-up.
- Âncora de renovação após retentativa desconhecida → se o gateway reancorar, o local espelha o gateway (vazamento
  limitado à janela de retentativa) e o caso 19 vira risco aceito.
- Alerta depende de e-mail ao operador até a LUX-242.
- Preços são hipótese → catálogo versionado troca sem migração.

## Critérios de aceite (reescritos — aplicar no Jira após aprovação)

| CA | Texto | CP |
|---|---|---|
| CA 01 | Pagamento aprovado ativa a assinatura da clínica existente sem intervenção manual; não há provisionamento por pagamento | CP8 |
| CA 02 | Reentrega e reenvio manual não duplicam ativação, período nem pagamento | CP8, CP9 |
| CA 03 | Estado de assinatura consultável e transições na trilha `billing` | CP4, CP8 |
| CA 04 | Falha de pagamento: 7 dias de acesso total, 30 de somente leitura, depois bloqueio; dado preservado | CP4, CP9 |
| CA 05 | Regularização restaura o acesso na hora, sem perda de dado nem configuração | CP8, CP9 |
| CA 06 | Webhook confere origem (`webhookSecret`) e integridade (HMAC), e confirma o pagamento no gateway antes de qualquer efeito | CP8 |
| CA 07 | Cobertura Pest de todos os CAs | todos |
| CA 08 | Fim do teste: o owner tem status e o caminho do checkout; os demais papéis, o nome do responsável; `/me` sempre 200 | CP3, CP4, CP7 |
| CA 09 | Pagamento de clínica em `trial`/`trial_expired` converte pela regra do `convert` (por clínica), cancelando a eliminação | CP8 |
| CA 10–13 | Herdados da LUX-256 (exportação 200 com conteúdo; onboarding vencido liberado de propósito; storage com nova tentativa; destino da clínica sem destinatário) | CP1 |
| CA 14 | Módulo fora do plano recusado em rota, efeito de fundo e saída de dado; não gera dado escondido; downgrade não apaga dado | CP5, CP6 |
| CA 15 | Upgrade imediato só depois de pagar a diferença proporcional; downgrade no fim do ciclo; mensal→anual com crédito | CP10, CP11 |
| CA 16 | Cancelamento pelo owner com motivo, efeito no fim do período, nenhuma cobrança posterior | CP11 |
| CA 17 | Um teste por e-mail/CNPJ; assinatura inesperada e valor divergente alertados; clínica que pagou nunca é eliminada pela rotina do teste | CP2, CP4, CP8 |
| CA 18 | E-mails da régua e de fim de teste, um por marco | CP12 |
| CA 19 | Chave `billing.enforce_modules`: ligada por padrão em produção; desligada mantém o comportamento atual | CP3, CP5 |

## Depois da aprovação (nesta sessão, sem tocar em código)

1. Atualizar a LUX-200 no Jira: descrição (assinatura nativa, decisões de 09/10, escopo) e os CAs acima.
2. Propor e, com OK, criar o card de frontend (planos, checkout, assinatura, redirecionamento do CA 08, banners por
   estado, tratamento de `PLAN_UPGRADE_REQUIRED`/`SUBSCRIPTION_INACTIVE`/`CLINIC_ACCESS_BLOCKED`).
3. `dev-state.sh init "LUX-200 assinatura e checkout" backend` + `set task_key LUX-200`; gravar este plano em
   `.claude/state/plan.md`.
4. Gravar `.claude/state/handoff-lux-200.md` (v1, template do ritual) e a cópia versionada em
   `docs/planejamento/lux-200-assinatura-e-checkout.md` (você commita).
5. **Não** despachar implementador: a implementação começa na sessão com `/effort high`, pelo handoff, com a branch
   `feat/lux-200-assinatura-e-checkout` criada por você a partir da `develop` atualizada.

## Verificação ponta a ponta

- Por CP: gates do ritual (review + QA em paralelo); testes do CP pelo comando do módulo; CI roda a suíte inteira.
- Fim a fim em Dev Mode (após o CP11): túnel HTTPS → webhook de Dev Mode → clínica em teste cria checkout → paga
  com `4242 4242 4242 4242` → `/me` `active` + plano + dias do teste creditados; evento forjado com o secret
  certo e `subs_` inexistente → `rejected`; renovação com `4000000000000002` → `past_due`; `billing:process` com
  data simulada → `suspended` → `blocked`; novo checkout → `active` sem perda de dado; upgrade, downgrade e
  cancelamento conferidos no dashboard da AbacatePay.

## Histórico de versões

- **v1.7 (2026-10-13):** retomada em outra máquina; CP6 fechado em 3 rodadas (`6aee7f5`, `f8511f2`, `d935607`, PR #91), com o desvio 5 decidido (marco sem limite desde a criação) e o seeder corrigido; brief do front v2; validação em Dev Mode parcial (13/10) e parada movida para antes do CP9; CP7 aberto.

- **v1.6 (2026-10-12):** CP4 (`b3e7f5d`) e CP5 (`b7ff86e`) fechados; CP6 implementado e commitado como WIP, sem
  gates, para o humano trocar de computador. Cópia em `docs/planejamento/` sincronizada com esta versão e handoff
  versionado em `docs/planejamento/lux-200-handoff.md`.

- **v1.5 (2026-10-10):** CP3 commitado (`b05f5d1`). Decisões do humano: o `/me` do `client` omite `plan`/`billing`
  no CP5; não haverá card de frontend separado, e tudo fica na mesma branch da LUX-200.

- **v1.4 (2026-10-10):** CP3 fechado depois de 2 rodadas de gates. O IMPORTANTE do `catch` genérico foi corrigido.
  Os menores restantes foram para o CP5 (o `/me` do `client`, que depende da decisão do humano), o CP7
  (`isSellable`), o CP11 (o `interval` nullable na spec) e o CP12 (doc 04 e `DemoAgendaSeeder`). O brief do front
  ganhou a "Atualização do CP3".

- **v1.3 (2026-10-10):** CP3 implementado, **sem gates** (pedido do humano). Os desvios do implementador estão
  na seção do CP3, o mapa permissão → módulo passou ao CP5, `financial_module_since` ao CP6 e o deploy do
  catálogo ao CP12.

- **v1.2 (2026-10-10):** CP1 (`705fded`) e CP2 (`5dbbf69`) commitados. Os herdados do CP2 entraram no CP3
  (deadlock do lock de CNPJ, erro cru do `clinic:provision`) e no CP12 (textos). Riscos 56–58 na matriz. Regra do
  humano: nada de docblock novo. Contrato do CP7 combinado com o brief do frontend. Pausa antes do CP3.

- **v1.1 (2026-10-09):** CP1 fechado após 3 rodadas; 5 menores de texto do CP1 levados ao CP12 (seção "Herdados
  do CP1"); a cópia em `docs/planejamento/` é atualizada no CP12.

- **v1 (2026-10-09):** intake, decisões do humano, documentação da AbacatePay, 4 investigadores, red team de
  monetização e revisão do corte (12 CPs).
