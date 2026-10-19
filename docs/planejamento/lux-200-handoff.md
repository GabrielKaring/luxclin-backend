# Handoff versionado — LUX-200 (assinatura, checkout e módulos por plano)

> **Escrito em 2026-10-12**, para retomar a tarefa em outro computador. O ritual guarda o estado em
> `.claude/state/` (fora do git, em `.git/info/exclude`), então clone novo não traz handoff, plano, briefs nem
> sondagens. Este arquivo leva o que é preciso. O plano completo está em
> [`lux-200-assinatura-e-checkout.md`](lux-200-assinatura-e-checkout.md), sincronizado com o `plan.md` do ritual
> (v1.5) nesta mesma data.

## Onde a tarefa está

| Item | Estado |
|---|---|
| Jira | LUX-200, um card só (o front trabalha sob o mesmo card) |
| Trunk da pilha | `develop` (`c15693e`, não andou desde o início) |
| CP1 — alerta ao operador e lacunas do teste (CA 10–13) | `705fded`, PR #87 |
| CP2 — um teste gratuito por e-mail e por CNPJ | `5dbbf69`, PR #87 |
| CP3 — planos, assinatura manual e `/me` | `b05f5d1`, PR #87 |
| CP4 — régua de acesso por assinatura | `b3e7f5d`, PR #88 |
| CP5 — gate de módulo nas rotas, no `can()` e na matriz | `b7ff86e`, PR #90 |
| **CP6 — gate de módulo no domínio** | **implementado, SEM gates**, commitado como WIP para troca de máquina |
| CP7 a CP12 | não começados |

Pilha no GitHub (stack #89): `develop` ← #87 (CP1–CP3) ← #88 (CP4) ← #90 (CP5) ← camada do CP6
(`feat/lux-200-cp6-gate-de-modulo-no-dominio`, ainda sem PR).

## O que o CP6 entregou (na árvore, sem review nem QA)

Com `billing.enforce_modules` ligada, as superfícies sem rota passam a respeitar o plano:

- **Migration `2026_10_10_000005_add_financial_module_since_to_clinics_table`:** coluna `clinics.financial_module_since`
  com backfill. Legado Premium com atendimento → data do primeiro atendimento; teste, teste vencido e Profissional →
  `created_at`; Essencial e Premium encerrada → `null`.
- **`EntitlementService::refreshFinancialModuleSince`:** mantém o marco em grant, revoke, início/negação de teste e
  conversão (ganhar o módulo grava o instante; perder zera; Premium mantém).
- **Comissão (`CommissionService`, `ClinicalRecordService`):** só nasce com `financial` e para atendimento com
  `starts_at >= financial_module_since`; `tracksCommissionIn` é o predicado único (geração, relatório, exportação,
  extrato). `uses_commission` continua editável e sem efeito sem o módulo. Com a chave desligada, nada muda.
- **Painel:** sem código novo; o override do `hasPermissionTo` do CP5 já devolve `today.revenue: null` no Essencial.
- **Portal (`PortalRegistrationService`):** `POST /portal/register` e `/register/confirm` recusam clínica sem
  `client_portal`; o job recheca o plano e não cria intenção nem manda e-mail se houve downgrade no meio.
  `ClinicSubscriptionRepository::currentFor` lê sem o escopo do autenticado (bearer de outra clínica não esvazia mais
  a consulta).
- **ML (`FeatureStoreBuildService`, `BuildMlFeaturesCommand`, `ClinicRepository`):** `ml:build-features` só processa
  Premium com leitura liberada; `--clinic` fora do critério sai com exit 1 e o motivo
  (`ClinicOutsideFeatureStoreException`, nova).
- **Herdados do review do CP5:** memória por clínica dos módulos (invalidada por evento de model) com o `planModule()`
  checado antes de resolver o service (`User`, `AppServiceProvider`); um caminho só para ler a clínica no
  `EntitlementService` (`allowsPermission` removido); `PlanModule::requiredPlan()` com `match` explícito;
  `UserResource` no estilo fluente, igual ao `ClinicAccessResource`.
- **`ClinicFactory`:** `trial`, `trialExpired` e `subscribed` preenchem o marco.
- `docs/api/openapi.yaml` regenerado: **sem diferença** (nenhuma rota nem o `/me` mudou).

Sondagem de regressão do implementador: 643 testes existentes passaram; caem só os 3 de
`tests/Unit/Services/Ml/FeatureStoreBuildServiceTest.php`, porque o construtor agora recebe também
`EntitlementService` e `ClinicAccessService`. **Corrigir isso é do QA**, não do implementador.

### Tabela alvos × eixos — pontos SEM PROVA

1. Migration em sqlite (só rodou em pgsql; o job de docs do CI não migra).
2. Corrida entre dois grants gravando o marco (inferido: os dois caminhos travam a clínica).
3. `closePeriod` no Essencial (a rota é barrada antes; só chamada direta ao service provaria).
4. Memória dos módulos dentro de job (flush por job) e depois de rollback de transação.
5. `currentFor` sem escopo nos outros 5 leitores (inferido por leitura: todos passam a clínica do próprio usuário).

### Desvios do implementador que precisam de decisão do humano

1. **O ML exclui a clínica bloqueada mesmo com a chave desligada.** Contradiz "chave desligada, nada muda".
2. O `/register/confirm` responde 422 em `details.token` (formato que já existe para o teste vencido), e não em
   `details.clinic_id` como dizia o brief.
3. O `--clinic` fora do critério sai com exit 1 e o motivo.
4. `EntitlementService::allowsPermission` foi removido.
5. Produto: atendimento com data anterior à criação de uma clínica em teste não gera comissão (marco = `created_at`).

### Avisos para o QA do CP6

- Os 3 casos de `FeatureStoreBuildServiceTest` precisam do construtor novo.
- O caso do bearer de outra clínica no portal prova o `currentFor` sem escopo.
- A memória por clínica só é apagada por evento de model: update em massa não a apaga.
- No máximo 1–2 mutações, só em regra crítica (preferência do humano).

## Decisões do humano ainda pendentes (de CPs já publicados)

- **CP4 (PR #88):** `billing:revoke` em clínica bloqueada; `GET /clients` inteiro na bloqueada; documentos e fotos
  fora do alcance da bloqueada.
- **CP5 (PR #90):** o paciente recebe `module`/`required_plan` no `PLAN_UPGRADE_REQUIRED`.

## O que falta fazer

1. **Fechar o CP6:** `/luxclin:gates` (review e QA em paralelo) → `/luxclin:fix` se algo reprovar → commit do
   resultado na branch do CP6 → `gh stack submit --auto` e PR no molde do #86 → registrar o checkpoint.
2. **Parada obrigatória antes do CP7:** validação em Dev Mode da AbacatePay. Precisa de chave de API de Dev Mode e de
   endpoint HTTPS público (túnel ou `webhook.site`). As 7 perguntas estão no plano, seção "Pré-requisito do CP7".
3. **CP7** — checkout AbacatePay (`PlanCode::isSellable()` ganha leitor).
4. **CP8** — webhook: ativação e conversão.
5. **CP9** — webhook: ciclo de vida e reconciliação.
6. **CP10** — mudanças imediatas: upgrade e mensal→anual.
7. **CP11** — mudanças no fim do período: downgrade, cancelamento e reativação (na spec, `scheduled_change.interval`
   vira `nullable` e as subpropriedades ganham descrição).
8. **CP12** — e-mails e documentação: doc 04, `DemoAgendaSeeder:73` (`command->error` no lugar da exceção crua),
   deploy do catálogo (`RolesAndPermissionsSeeder`, `BillingPriceSeeder`, `BILLING_ENFORCE_MODULES`), os textos
   herdados do CP1/CP2 e os pré-existentes documentais (`CLAUDE.md` sobre cadastro público e job `docs`, doc 09 com
   "duas rotinas").

Fora do código: revisão jurídica dos Termos (tolerância, bloqueio, reembolso no anual, arrependimento do CDC, dias de
teste creditados) e da retenção da impressão antifraude. Deploy: `TRIAL_FINGERPRINT_KEY` (preencher antes de subir o
CP2) e `OPERATOR_ALERT_EMAIL` são variáveis novas de produção.

## Como retomar no outro computador

1. `git fetch` e `git checkout feat/lux-200-cp6-gate-de-modulo-no-dominio` (depois do push do humano).
2. Sem o `.claude/` no clone: rodar `/luxclin:adopt` (plugin 2.5.1 ou mais novo; em Windows nativo funciona) e conferir
   com `run-gate.sh --dry-run --files <teste>`.
3. Recriar o estado do ritual, porque o `dev-task.json` não viaja:
   ```bash
   dev-state.sh init "LUX-200 — assinatura, checkout e módulos por plano (AbacatePay)" backend
   dev-state.sh set task_key LUX-200
   dev-state.sh add-checkpoint 1 "Alerta ao operador e lacunas do teste gratuito (CA 10-13)" 705fded
   dev-state.sh add-checkpoint 2 "Um teste gratuito por clínica (antifraude)" 5dbbf69
   dev-state.sh add-checkpoint 3 "Planos, assinatura manual e /me" b05f5d1
   dev-state.sh add-checkpoint 4 "Régua de acesso por assinatura" b3e7f5d
   dev-state.sh add-checkpoint 5 "Gate de módulo nas rotas" b7ff86e
   dev-state.sh start-checkpoint 6
   ```
4. Copiar o plano para o ritual: `cp docs/planejamento/lux-200-assinatura-e-checkout.md .claude/state/plan.md`.
5. **O commit WIP do CP6 fica como base do review:** os gates do CP6 revisam o diff contra `b7ff86e`
   (`dev-state.sh snapshot --base b7ff86e`), não contra o `HEAD`, já que o código do CP6 já está commitado. O
   resultado dos gates (testes do QA e eventuais fixes) entra num commit seguinte na mesma branch.
6. Banco de dev: `sail artisan migrate` aplica a migration do CP6; se o banco for novo, seguir o `SETUP.md` e rodar
   os seeders (`RolesAndPermissionsSeeder`, `BillingPriceSeeder`, `TestUsersSeeder`).

## Regras do humano que valem para todo CP

- **Nada de docblock novo**; comentário só em linha, quando a regra não for óbvia. Docblock ausente não é achado.
- **Sem co-autoria:** commit sem `Co-Authored-By`, PR sem rodapé de IA.
- Fluxo da pilha (`gh stack`, extensão `github/gh-stack`): ao fim de cada CP com gates verdes, `git add -A` → commit →
  `add-checkpoint` → `gh stack submit --auto` → `gh pr edit` → `gh stack add feat/lux-200-cp<n+1>-<slug>`.
- Comentário de review num PR de baixo vira fix na branch daquele CP, depois `gh stack rebase` + `gh stack push`.
- Todo CP que muda rota ou o `/me` regenera `docs/api/openapi.yaml` (o Scribe infere tipo pelo exemplo).
- Todo `match` sem `default`; gravação só via Repository.
- O pint `--dirty` não enxerga o git dentro do container: passar os arquivos explicitamente.
- Não editar a árvore enquanto os gates rodam (o stage fica desatualizado).

## Armadilhas da AbacatePay (para o CP7 em diante)

- Use `https://docs.abacatepay.com/llms.txt` e as páginas `.md` via `curl -sL`; o `www.abacatepay.com/llms.txt` está
  desatualizado e o WebFetch resume demais.
- A documentação se contradiz (ciclo anual, `FAILED`/`CANCELLED`, PIX): a validação em Dev Mode decide.
- O HMAC do webhook usa chave **pública**; só o `webhookSecret` da query prova a origem. Nenhum evento ativa nada
  sozinho: o backend confirma no gateway.
- Reembolso de assinatura não sai pela API v2.

## Frontend

A sessão do `luxclin-frontend` implementa com mock pelas respostas de contrato do plano (CP7, "Respostas à sessão do
frontend"). Front: CP1–CP3 em PRs #71, #72, #74 (stack #73); CP4 do front em andamento; já recebeu as mudanças do
CP5. O CP6 não muda contrato. Quando um CP mudar algum nome (sobretudo CP7 e CP11), avisar o front.
