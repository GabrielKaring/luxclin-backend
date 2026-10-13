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

## Pré-requisito do CP7: validação em Dev Mode (fora da máquina de checkpoints)

Humano + Planner, antes do CP7, porque a documentação se contradiz. Precisa de chave de API de Dev Mode e endpoint
HTTPS público (túnel ou `webhook.site`). Payloads reais salvos em `.claude/state/abacatepay-devmode/` (fixture do
QA); respostas registradas no `plan.md` (Contexto verificado):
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

### CP5 — Gate de módulo nas rotas

- **Comportamento:** seção 5 (rotas, defesa em profundidade, saída): `EnsurePlanModule` (alias `plan.module`)
  antes do `permission:`; `PlanModuleUnavailableException` renderizada como `PLAN_UPGRADE_REQUIRED`; override do
  ponto de checagem do Spatie no `User`; máscara de permissões no `MeController`; matriz com disponibilidade e
  update recusando módulo fora do plano; teste de arquitetura de rota paga.
- **Onde, provavelmente:** middleware + alias, `routes/api/{financial,analytics,portal}.php`, `bootstrap/app.php`,
  `app/Models/User.php`, `MeController`, `PermissionMatrixResource:30`, `Rules/MatrixPermission.php:17`.
- **Fica de fora:** superfícies sem rota (CP6).

### CP6 — Gate de módulo no domínio

- **Comportamento:** comissão só com `financial` e `starts_at >= financial_module_since` (`EntitlementService`
  mantém o marco ao ganhar/perder o módulo); `tracksCommissionIn` como predicado único (geração, relatório,
  exportação, extrato); painel sem faturamento sem `financial`; portal: recusa no cadastro/confirmação e recheck no
  job; `ml:build-features` só para Premium com leitura liberada. `uses_commission` continua editável, sem efeito sem o módulo.
- **Onde, provavelmente:** `ClinicalRecordService` (`:150-158`), `CommissionService` (`:132`, `:179-192`),
  `DashboardService` (`:89-103`), `PortalRegistrationService` (`:54`, `:112`, `:180-201`) + `ProcessPortalRegistration`,
  `FeatureStoreBuildService::resolveClinics` (`:42-53`) + query no `ClinicRepository`.
- **Fica de fora:** rota interna do feature store (quem chama é só o serviço de ML com token; o build já filtra).

### CP7 — Checkout AbacatePay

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

- **Comportamento:** `renewed` (via `sync`; uma vez por `char_`; âncora conforme a validação; preço esperado do
  plano agendado; renovação após cancelamento local estende + alerta); `payment_failed` registra; `cancelled`
  atualiza a `subs_`; `checkout.refunded/disputed` → alerta; comandos `billing:refund` e `billing:chargeback`;
  `billing:reconcile` diário (pendentes pagos, `subs_` canceladas lá, produto/valor divergente) e
  `POST /billing/checkout/verify` (throttle forte) chamando o mesmo `sync`.
- **Onde, provavelmente:** `SubscriptionSynchronizer`, handlers, comandos, `routes/console.php`.
- **Fica de fora:** conciliação por extrato (follow-up).

### CP10 — Mudanças imediatas: upgrade e mensal→anual

- **Comportamento:** seção 4, "Upgrade" e "Mensal → anual", via `POST /billing/subscription/change`.
- **Onde, provavelmente:** `PlanChangeService`, cobrança avulsa no `PaymentGatewayInterface`, handler de
  `checkout.completed` da cobrança avulsa (via `sync` da cobrança), colunas de mudança agendada.
- **Fica de fora:** downgrade e cancelamento (CP11).

### CP11 — Mudanças no fim do período: downgrade, cancelamento e reativação

- **Comportamento:** seção 4, "Downgrade", "Cancelamento" e "Reativação": `POST /billing/subscription/change`
  (downgrade), `DELETE /billing/subscription/scheduled-change`, `POST /billing/subscription/cancel`; aplicação no
  fim do período pela rotina; aviso a todos os owners.
- **Onde, provavelmente:** `PlanChangeService`, `CancellationService`, enum `CancellationReason`, `billing:process`.

### CP12 — E-mails e documentação

- **Comportamento:** e-mails ao owner (pagamento confirmado com recibo, falha com link, D+5 da tolerância,
  suspensão, aviso de bloqueio, bloqueio, cancelamento agendado e efetivado, downgrade aplicado, upgrade confirmado,
  fim de teste D-4/D-1/D0 com o plano recomendado), um por marco (marca persistida). Docs: novo
  `docs/arquitetura/19-assinatura-e-cobranca.md`; atualizar 18, 08, 07, 15; `deploy.md` (env, registro do webhook
  e eventos, permissões mínimas da chave, `catalog-sync`, chave de módulos, scheduler, segredo fora do access log
  do proxy); `CLAUDE.md` (códigos, rotas, billing, corrigir "não há cadastro público"); spec.
- **Onde, provavelmente:** `app/Notifications/Billing*`, `billing:process`, `TrialRoutineService` (lembretes).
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

- **v1 (2026-10-09):** intake, decisões do humano, documentação da AbacatePay, 4 investigadores, red team de
  monetização e revisão do corte (12 CPs).
