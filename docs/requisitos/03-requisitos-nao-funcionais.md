# Requisitos Não Funcionais

Requisitos de qualidade do Luxclin, agrupados por categoria (`RNF-NN`). Prioridade e status seguem as
convenções do [README](README.md#14-convenções-deste-documento). A coluna **Onde está** aponta o artefato
ou o documento de arquitetura que detalha a decisão.

## Segurança

| ID | Requisito | Prioridade | Status | Onde está |
|---|---|---|---|---|
| RNF-01 | A autenticação deve usar OAuth2 com token de acesso de 1 hora e token de renovação de 7 dias, com rotação e detecção de reuso, sem expor as credenciais do cliente OAuth ao navegador e sem publicar as rotas `oauth/*` do Passport: a troca de credencial por sessão passa só pela API versionada | Essencial | Entregue | [03-autenticacao-passport.md](../arquitetura/03-autenticacao-passport.md); `Passport::ignoreRoutes()` no `AppServiceProvider` |
| RNF-02 | Toda rota interna deve decidir o acesso por permissão, nunca por papel (exceto o portal do cliente e o onboarding do owner), e um teste de arquitetura deve reprovar rota autenticada sem permissão | Essencial | Entregue | [04-autorizacao-spatie-teams.md](../arquitetura/04-autorizacao-spatie-teams.md); `RouteAuthorizationArchitectureTest` |
| RNF-03 | Toda rota pública sensível deve ter limite de requisições por IP ou por chave, e toda rota autenticada deve ter teto por usuário, separado entre leitura e escrita. O teto por usuário cobre o grupo autenticado de `routes/api.php`, o onboarding, o portal e as rotas autenticadas de `routes/api/auth.php` (saída, troca de senha e sessões), e um teste de arquitetura reprova rota autenticada sem ele; login e renovação, que são públicos, têm limite próprio (o login por IP e por e-mail, a renovação por sessão e por IP), e os webhooks têm limite por IP. As rotas internas da feature store têm teto por clínica e por IP contado só depois do token de serviço, para que uma rajada de token inválido não esgote o balde da clínica. Rota autenticada que abusada vira ataque tem teto próprio além do por usuário: a troca de senha por usuário (`password-change`) e o convite por clínica (`InviteSendLimiter`) | Essencial | Entregue | limiters em `AppServiceProvider`; `throttle:authenticated` em `routes/api.php`, `routes/api/auth.php`, `routes/api/onboarding.php` e `routes/api/portal.php`; `AuthenticatedRouteThrottleArchitectureTest` |
| RNF-04 | A API deve aceitar só as origens declaradas (CORS sem curinga) e responder com `X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy` e, em HTTPS, `Strict-Transport-Security`, sem expor a versão do servidor. O HSTS sai uma vez só, do nginx, com o mesmo valor no web e na API | Essencial | Entregue | `config/cors.php`; middleware `SecurityHeaders`; HSTS no nginx ([deploy.md, seção 14.5](../deploy.md)) |
| RNF-05 | O limite por IP das rotas públicas deve contar o IP real do cliente em produção, com o proxy reverso acrescentando o `X-Forwarded-For` e a API confiando só nos proxies declarados em `TRUSTED_PROXIES`, nunca em `*`. A configuração e a trava existem; falta a prova na produção publicada | Importante | Em andamento | `trusted_proxies` em `config/app.php`; comando `deploy:check-config`, que recusa `*`; topologia em [deploy.md, seção 14.6](../deploy.md) |
| RNF-06 | Fotos clínicas, documentos do paciente e o arquivo da exportação da lista de pacientes devem ser servidos só por link temporário ou assinado, nunca por URL pública permanente | Essencial | Entregue | `GET /clinical/photos/{photo}/{variant}`, `GET /clinical/documents/{document}` e `GET /clinical/exports/{export}` com middleware `signed`; no object storage, URL temporária de 15 minutos (`ClientExportUrl`) |
| RNF-07 | Respostas de erro devem seguir um formato único (`error`, `code`, `message`, `details`) e não revelar detalhes internos nem a existência de contas, nem pelo tempo de resposta do login. Identificador de rota que não é UUID responde `NOT_FOUND`, e não erro do servidor | Importante | Entregue | handlers em `bootstrap/app.php`; `whereUuid` nas rotas com id cru e guarda no `User::resolveRouteBindingQuery`; [02-multi-tenancy.md](../arquitetura/02-multi-tenancy.md), "O binding de rota com escopo" |
| RNF-32 | As dependências PHP de produção não devem ter alerta de segurança conhecido de severidade alta ou crítica: o CI audita o `composer.lock` e reprova o pull request com alerta high, critical ou sem severidade declarada, ou com pacote abandonado; alerta low ou medium não reprova | Essencial | Entregue | passo `Audit production dependencies` do job `Lint (Pint)` em `.github/workflows/ci.yml`; [17-ci-testes.md](../arquitetura/17-ci-testes.md), "O lint" |

## Privacidade e LGPD

| ID | Requisito | Prioridade | Status | Onde está |
|---|---|---|---|---|
| RNF-08 | Mudanças em dados de negócio devem ficar registradas na trilha de auditoria, com autor e data, mandando para o histórico só os campos previstos por model | Essencial | Entregue | [07-lgpd-privacidade.md](../arquitetura/07-lgpd-privacidade.md) |
| RNF-09 | Nenhum dado pessoal deve sair da aplicação para logs ou para a ferramenta de observabilidade, nem ficar legível no registro de jobs que falharam. Na ferramenta de observabilidade, os frames do stack trace saem sem nenhum argumento. No registro de jobs que falharam, a exceção é gravada sem os valores do SQL, sem o bloco de detalhe do banco (inteiro, mesmo quando o valor ocupa várias linhas) e sem os argumentos das chamadas no trace, e o payload dos jobs e das notificações com dado pessoal ou token vai cifrado | Essencial | Entregue | [15-observabilidade.md](../arquitetura/15-observabilidade.md) e [07-lgpd-privacidade.md](../arquitetura/07-lgpd-privacidade.md), "Jobs que falham"; `SentryScrubber`; `PiiScrubbingFailedJobProvider`; comando `failed-jobs:scrub-pii`; `QueuedNotificationEncryptionArchitectureTest` |
| RNF-10 | A análise preditiva deve usar só dados de pacientes com consentimento e nunca acessar o banco transacional diretamente | Essencial | Entregue | [16-feature-store-ml.md](../arquitetura/16-feature-store-ml.md); do lado do serviço de ML, RNF-26 |

## Multi-tenancy

| ID | Requisito | Prioridade | Status | Onde está |
|---|---|---|---|---|
| RNF-11 | Os dados de cada clínica devem ficar isolados: toda consulta de model de negócio é filtrada pela clínica do usuário autenticado, e usuário autenticado sem clínica não lê nem grava nada e é recusado (`FORBIDDEN`) pelos portões de clínica das rotas. O usuário, que não tem o filtro automático, é resolvido nas rotas só dentro da clínica de quem chama e lido só pelo repositório, e testes de arquitetura reprovam o caminho que fure essa barreira | Essencial | Entregue | [02-multi-tenancy.md](../arquitetura/02-multi-tenancy.md), "A barreira do User"; trait `HasTenantScope` e `CurrentClinicScope`; `UserTenantIsolationArchitectureTest` e `UserRouteBindingScopeTest` |
| RNF-12 | Papéis e permissões devem valer por clínica, de modo que a mudança na matriz de uma clínica não afete outra | Essencial | Entregue | [04-autorizacao-spatie-teams.md](../arquitetura/04-autorizacao-spatie-teams.md) |

## Desempenho e concorrência

| ID | Requisito | Prioridade | Status | Onde está |
|---|---|---|---|---|
| RNF-13 | Reservas simultâneas do mesmo recurso não devem gerar dois agendamentos: a validação ocorre em transação com bloqueio pessimista | Essencial | Entregue | [06-concorrencia-lock.md](../arquitetura/06-concorrencia-lock.md) |
| RNF-14 | Processamentos demorados devem rodar fora da requisição: o e-mail transacional (inclusive os avisos da assinatura e o recibo em PDF), o processamento do cadastro público da clínica e do autocadastro no portal, a geração da exportação da lista de pacientes, o lembrete do atendimento e as chamadas ao gateway que podem esperar (cancelar assinatura substituída ou inesperada, pedir a troca de plano) vão para fila Redis, com worker supervisionado e verificação de batimento; as rotinas diárias (materialização de features, ciclo do teste gratuito, reconciliação com o gateway, régua de acesso da assinatura, descarte dos cadastros públicos e dos autocadastros do portal vencidos e lembrete dos atendimentos de amanhã) e a expiração, de hora em hora, das exportações de pacientes rodam pelo scheduler, chamado pelo cron do host | Importante | Entregue | [09-fila-e-worker.md](../arquitetura/09-fila-e-worker.md) (decisão 7); comando `queue:heartbeat-check`; jobs em `app/Jobs/`; agenda em `routes/console.php` (`ml:build-features`, `clinic:process-trials`, `billing:reconcile`, `billing:process`, `clinic:discard-expired-registrations`, `portal:discard-expired-registrations`, `appointments:send-reminders`, `clients:expire-exports`); [deploy.md, seção 11](../deploy.md) |
| RNF-31 | A rota interna das unidades de avaliação não deve depender das estatísticas do planner do PostgreSQL: sem elas e sem `ANALYZE` depois da carga, nenhuma consulta da rota passa de 2 s nas três clínicas do histórico sintético, e a rota inteira responde a cada uma em menos de 2 s | Importante | Entregue | Teste por consulta: `EvaluationUnitsWithoutPlannerStatisticsTest` (`statement_timeout` de 2 s, exige superusuário do Postgres); tempo da rota inteira: medição registrada em [16-feature-store-ml.md](../arquitetura/16-feature-store-ml.md), "Por que o desfecho não depende das estatísticas do planner"; `FeatureSourceRepository::firstReturnProcedures` |

## Manutenibilidade

| ID | Requisito | Prioridade | Status | Onde está |
|---|---|---|---|---|
| RNF-15 | O backend deve seguir as camadas Controller, Service e Repository: regra de negócio só em Service e acesso ao banco só em Repository | Essencial | Entregue | [01-camadas.md](../arquitetura/01-camadas.md) |
| RNF-16 | Estados e tipos de domínio com valores fechados devem ser enums, com ramificação exaustiva | Importante | Entregue | `app/Enums/` |
| RNF-17 | A especificação OpenAPI da API deve ser versionada e mantida igual ao código, com o CI reprovando divergência | Importante | Entregue | [14-documentacao-da-api.md](../arquitetura/14-documentacao-da-api.md); `docs/api/openapi.yaml` |
| RNF-18 | O ambiente de desenvolvimento deve ser reproduzível em contêineres (aplicação, PostgreSQL, Redis, worker e servidor de e-mail de teste), com as portas publicadas só no loopback da máquina | Importante | Entregue | Laravel Sail; `docker-compose.yml`; `SETUP.md` |

## Testes e qualidade

| ID | Requisito | Prioridade | Status | Onde está |
|---|---|---|---|---|
| RNF-19 | O backend deve ter cobertura de testes de pelo menos 80% no total e 90% nos módulos de agendamento e financeiro, medida no CI | Essencial | Entregue | [17-ci-testes.md](../arquitetura/17-ci-testes.md) |
| RNF-20 | O frontend deve ter testes unitários com cobertura mínima de 25% de linhas, medida no CI | Importante | Entregue | `jest.config` do repositório `luxclin-frontend` |
| RNF-21 | O código dos três repositórios deve passar por lint e análise estática com portão de qualidade antes da integração. O backend e o frontend usam o SonarCloud; o serviço de análise preditiva não usa análise estática externa, por decisão, e o portão dele é o do próprio CI: `ruff check` e `ruff format --check`, `mypy` estrito, `pytest --cov` com piso de 85% e `poetry check --lock` (RNF-30). No backend, o portão do SonarCloud vale no PR para a `main` vindo de branch que não é a `develop` (hotfix); desde 17/11/2026 o PR de release (`develop` → `main`) não roda o Sonar, pelo limite de 50 mil linhas da organização no plano gratuito do SonarCloud, e o portão dele fica com o lint e os pisos de cobertura do CI (RNF-19) | Importante | Entregue | CI de cada repositório; SonarCloud (`sonar-project.properties` do backend e do frontend); no serviço de ML, [ADR 0007](https://github.com/GabrielKaring/luxclin-ml-service/blob/develop/docs/adr/0007-sem-analise-estatica-externa.md) |

## Usabilidade

| ID | Requisito | Prioridade | Status | Onde está |
|---|---|---|---|---|
| RNF-22 | A interface deve seguir um design system próprio (tokens, primitivos e componentes), ser responsiva e estar em português do Brasil | Importante | Entregue | `src/shared/ui` do repositório `luxclin-frontend` |

## Observabilidade

| ID | Requisito | Prioridade | Status | Onde está |
|---|---|---|---|---|
| RNF-23 | A API deve ter monitoramento de erros e desempenho, log estruturado com retenção de 30 dias e um endpoint de saúde que verifica banco, Redis e storage: banco ou Redis fora responde `503` (`unavailable`), storage fora responde `200` (`degraded`), e o estado do worker e da limpeza de tokens vem no corpo só como informação | Importante | Entregue | [15-observabilidade.md](../arquitetura/15-observabilidade.md); `GET /api/health` (`HealthController`, `HealthCheckService`); [deploy.md, seção 12](../deploy.md) |
| RNF-24 | O ambiente publicado deve alertar por e-mail quando a taxa de erro ou o tempo de resposta passarem do limite, e um monitor de disponibilidade deve consultar o endpoint de saúde a cada 5 minutos. O alerta ao operador por e-mail cobre as situações de cobrança que exigem ação manual (RF-15.13), e a rotina que elimina o teste gratuito vencido manda check-in a um monitor de cron, que acusa a execução perdida | Importante | Entregue | [15-observabilidade.md](../arquitetura/15-observabilidade.md), "O que está ligado no painel"; `OperatorAlertNotification`; `sentryMonitor('clinic-process-trials')` em `routes/console.php` |

## CI/CD e implantação

| ID | Requisito | Prioridade | Status | Onde está |
|---|---|---|---|---|
| RNF-25 | O sistema deve ser publicado por pipeline de CI/CD, com HTTPS, verificação de saúde após a publicação, reversão automática, configuração de produção conferida antes de subir e backup criptografado do banco com procedimento de restauração. A integração contínua (lint, testes e cobertura) roda em pull request para `main` e `develop` (exceto rascunho) e em push na `main`, fora de mudança só em Markdown. A publicação é numa VPS com `docker-compose.prod.yml`: o pipeline publica a imagem quando o CI termina verde num push da `main`, o `deploy/deploy.sh` espera o health e volta a tag e a config anteriores quando ele reprova, e o nginx redireciona o HTTP para HTTPS e manda HSTS. Na pilha, a rede de borda (nginx, front e ML) fica separada da rede do backend (aplicação, worker, WebSocket, banco e fila), o php-fpm só aceita o nginx, e o listener interno do nginx serve só a API versionada, a interna e o health; quando o compose muda, a publicação sobe a pilha inteira uma vez, sem passo manual na VPS. As actions dos workflows são fixadas pelo SHA do commit. Na subida do container, o comando `deploy:check-config` recusa configuração de produção insegura, inclusive o gateway de pagamento em Dev Mode e os módulos por plano desligados, a imagem recusa subir com `APP_ENV` diferente de `production`, e o `deploy/backup.sh` e o `deploy/restore.sh` fazem o backup criptografado e a restauração. A produção está publicada na VPS desde 19/10/2026, e a publicação também sincroniza o catálogo de preços com o gateway, filtra o dado pessoal das exceções antigas do registro de jobs que falharam e rematerializa as features da versão anterior. Falta ligar o destino do backup e provar a restauração na VPS | Essencial | Em andamento | `.github/workflows/ci.yml`; `.github/workflows/deploy.yml`; `docker-compose.prod.yml`; `deploy/deploy.sh`, `deploy/backup.sh` e `deploy/restore.sh`; [deploy.md, seção 14](../deploy.md) |

## Serviço de análise preditiva

Requisitos do serviço de análise preditiva, o
[`luxclin-ml-service`](https://github.com/GabrielKaring/luxclin-ml-service) (FastAPI, repositório e
publicação próprios). Na coluna **Onde está**, caminhos e ADR são daquele repositório. O detalhe de
cada decisão está nos [ADR](https://github.com/GabrielKaring/luxclin-ml-service/tree/develop/docs/adr)
e em [`docs/arquitetura`](https://github.com/GabrielKaring/luxclin-ml-service/tree/develop/docs/arquitetura)
do serviço; do lado da API valem o RNF-10 e o contrato das rotas internas descrito em
[16-feature-store-ml.md](../arquitetura/16-feature-store-ml.md).

| ID | Requisito | Prioridade | Status | Onde está |
|---|---|---|---|---|
| RNF-26 | O serviço de ML não deve acessar o banco transacional: lê só o que a API expõe nas rotas internas da feature store, por um gateway único. Toda rota de negócio exige a clínica no `X-Tenant-Id` (sem ele, `400`), e a resposta da fonte que declara outra clínica ou outra paciente é recusada. Na VPS, ele fica só na rede interna, sem porta publicada | Essencial | Entregue | ADR 0001, 0002 e 0014; `app/core/tenancy.py`; `app/gateways/feature_store.py`; [02-multi-tenancy.md](https://github.com/GabrielKaring/luxclin-ml-service/blob/develop/docs/arquitetura/02-multi-tenancy.md); serviço `ml` do `docker-compose.prod.yml` deste repositório |
| RNF-27 | As rotas `/api/ml` e o `/metrics` devem exigir token de serviço (`Authorization: Bearer`), aceitar mais de um token para trocar o segredo sem janela de falha e comparar em tempo constante; sem token configurado, respondem `503`. O `/health` fica aberto e só devolve o estado do processo | Essencial | Entregue | ADR 0010 e 0019; `app/core/security.py`; rotação no README do serviço; do lado da API, `config('services.ml_service')` |
| RNF-28 | Recomendação sustentada por amostra abaixo do piso de divulgação (`ML_PROPENSITY_MIN_DISCLOSURE_SAMPLE`, padrão 10) não deve ser publicada, nem o score nem a evidência, para não identificar paciente; o mesmo piso vale para os próximos procedimentos | Essencial | Entregue | ADR 0015 e 0020; `app/services/propensity_service.py` e `app/services/next_procedure_service.py` |
| RNF-29 | Nenhum dado pessoal deve entrar no log do serviço de ML: o log estruturado só acrescenta os campos de contexto de uma lista fechada (`request_id` e `tenant_id`), e o erro não tratado não devolve detalhe interno fora do ambiente local | Essencial | Entregue | ADR 0009; `app/core/logging.py`; [05-lgpd-e-logs.md](https://github.com/GabrielKaring/luxclin-ml-service/blob/develop/docs/arquitetura/05-lgpd-e-logs.md) |
| RNF-30 | O serviço de ML deve ter CI próprio (lint, formatação, checagem de tipos, testes com cobertura mínima de 85% e lockfile conferido) e publicação própria na VPS, disparada pelo CI verde de um push na `main`, com espera do health e reversão automática pelo `deploy.sh` da VPS | Importante | Entregue | `.github/workflows/ci.yml` e `.github/workflows/deploy.yml`; [08-pipeline-de-deploy.md](https://github.com/GabrielKaring/luxclin-ml-service/blob/develop/docs/arquitetura/08-pipeline-de-deploy.md) |
