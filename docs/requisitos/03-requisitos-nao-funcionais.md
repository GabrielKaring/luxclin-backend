# Requisitos Não Funcionais

Requisitos de qualidade do Luxclin, agrupados por categoria (`RNF-NN`). Prioridade e status seguem as
convenções do [README](README.md#14-convenções-deste-documento). A coluna **Onde está** aponta o artefato
ou o documento de arquitetura que detalha a decisão.

## Segurança

| ID | Requisito | Prioridade | Status | Onde está |
|---|---|---|---|---|
| RNF-01 | A autenticação deve usar OAuth2 com token de acesso de 1 hora e token de renovação de 7 dias, com rotação e detecção de reuso, sem expor as credenciais do cliente OAuth ao navegador | Essencial | Entregue | [03-autenticacao-passport.md](../arquitetura/03-autenticacao-passport.md) |
| RNF-02 | Toda rota interna deve decidir o acesso por permissão, nunca por papel (exceto o portal do cliente e o onboarding do owner), e um teste de arquitetura deve reprovar rota autenticada sem permissão | Essencial | Entregue | [04-autorizacao-spatie-teams.md](../arquitetura/04-autorizacao-spatie-teams.md); `RouteAuthorizationArchitectureTest` |
| RNF-03 | Toda rota pública sensível deve ter limite de requisições por IP ou por chave, e toda rota autenticada deve ter teto por usuário, separado entre leitura e escrita. Hoje o teto por usuário cobre o grupo autenticado de `routes/api.php`, o onboarding, o portal, a saída e a troca de senha; login e renovação, que são públicos, têm limite próprio (o login por IP e por e-mail, a renovação por sessão e por IP). Ficam de fora as rotas de sessões (`GET /auth/sessions`, `DELETE /auth/sessions` e `DELETE /auth/sessions/{id}`), que só exigem autenticação | Essencial | Em andamento | limiters em `AppServiceProvider`; `throttle:authenticated` em `routes/api.php`, `routes/api/auth.php`, `routes/api/onboarding.php` e `routes/api/portal.php` |
| RNF-04 | A API deve aceitar só as origens declaradas (CORS sem curinga) e responder com `X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy` e, em HTTPS, `Strict-Transport-Security`, sem expor a versão do servidor | Essencial | Entregue | `config/cors.php`; middleware `SecurityHeaders` |
| RNF-05 | O limite por IP das rotas públicas deve contar o IP real do cliente em produção, com o proxy reverso acrescentando o `X-Forwarded-For` e a API confiando só nos proxies declarados | Importante | Em andamento | [deploy.md, seção 13](../deploy.md); depende da publicação em produção |
| RNF-06 | Fotos clínicas e documentos do paciente devem ser servidos só por link temporário ou assinado, nunca por URL pública permanente | Essencial | Entregue | `GET /clinical/photos/{photo}/{variant}` e `GET /clinical/documents/{document}` com middleware `signed` |
| RNF-07 | Respostas de erro devem seguir um formato único (`error`, `code`, `message`, `details`) e não revelar detalhes internos nem a existência de contas | Importante | Entregue | handlers em `bootstrap/app.php` |

## Privacidade e LGPD

| ID | Requisito | Prioridade | Status | Onde está |
|---|---|---|---|---|
| RNF-08 | Mudanças em dados de negócio devem ficar registradas na trilha de auditoria, com autor e data, mandando para o histórico só os campos previstos por model | Essencial | Entregue | [07-lgpd-privacidade.md](../arquitetura/07-lgpd-privacidade.md) |
| RNF-09 | Nenhum dado pessoal deve sair da aplicação para logs ou para a ferramenta de observabilidade | Essencial | Entregue | [15-observabilidade.md](../arquitetura/15-observabilidade.md); `SentryScrubber` |
| RNF-10 | A análise preditiva deve usar só dados de pacientes com consentimento e nunca acessar o banco transacional diretamente | Essencial | Entregue | [16-feature-store-ml.md](../arquitetura/16-feature-store-ml.md) |

## Multi-tenancy

| ID | Requisito | Prioridade | Status | Onde está |
|---|---|---|---|---|
| RNF-11 | Os dados de cada clínica devem ficar isolados: toda consulta de model de negócio é filtrada pela clínica do usuário autenticado, e usuário autenticado sem clínica não lê nem grava nada | Essencial | Entregue | [02-multi-tenancy.md](../arquitetura/02-multi-tenancy.md); trait `HasTenantScope` |
| RNF-12 | Papéis e permissões devem valer por clínica, de modo que a mudança na matriz de uma clínica não afete outra | Essencial | Entregue | [04-autorizacao-spatie-teams.md](../arquitetura/04-autorizacao-spatie-teams.md) |

## Desempenho e concorrência

| ID | Requisito | Prioridade | Status | Onde está |
|---|---|---|---|---|
| RNF-13 | Reservas simultâneas do mesmo recurso não devem gerar dois agendamentos: a validação ocorre em transação com bloqueio pessimista | Essencial | Entregue | [06-concorrencia-lock.md](../arquitetura/06-concorrencia-lock.md) |
| RNF-14 | Processamentos demorados devem rodar fora da requisição: o e-mail transacional e o processamento do cadastro público vão para fila Redis, com worker supervisionado e verificação de batimento; as rotinas diárias (materialização de features, ciclo do teste gratuito e descarte de cadastros vencidos) rodam pelo scheduler, chamado pelo cron do host | Importante | Entregue | [09-fila-e-worker.md](../arquitetura/09-fila-e-worker.md) (decisão 7); comando `queue:heartbeat-check`; agenda em `routes/console.php`; [deploy.md, seção 10](../deploy.md) |

## Manutenibilidade

| ID | Requisito | Prioridade | Status | Onde está |
|---|---|---|---|---|
| RNF-15 | O backend deve seguir as camadas Controller, Service e Repository: regra de negócio só em Service e acesso ao banco só em Repository | Essencial | Entregue | [01-camadas.md](../arquitetura/01-camadas.md) |
| RNF-16 | Estados e tipos de domínio com valores fechados devem ser enums, com ramificação exaustiva | Importante | Entregue | `app/Enums/` |
| RNF-17 | A especificação OpenAPI da API deve ser versionada e mantida igual ao código, com o CI reprovando divergência | Importante | Entregue | [14-documentacao-da-api.md](../arquitetura/14-documentacao-da-api.md); `docs/api/openapi.yaml` |
| RNF-18 | O ambiente de desenvolvimento deve ser reproduzível em contêineres (aplicação, PostgreSQL, Redis, worker e servidor de e-mail de teste) | Importante | Entregue | Laravel Sail; `SETUP.md` |

## Testes e qualidade

| ID | Requisito | Prioridade | Status | Onde está |
|---|---|---|---|---|
| RNF-19 | O backend deve ter cobertura de testes de pelo menos 80% no total e 90% nos módulos de agendamento e financeiro, medida no CI | Essencial | Entregue | [17-ci-testes.md](../arquitetura/17-ci-testes.md) |
| RNF-20 | O frontend deve ter testes unitários com cobertura mínima de 25% de linhas, medida no CI | Importante | Entregue | `jest.config` do repositório `luxclin-frontend` |
| RNF-21 | O código dos dois repositórios deve passar por lint e análise estática com portão de qualidade antes da integração | Importante | Entregue | CI de cada repositório; SonarCloud (`sonar-project.properties`) |

## Usabilidade

| ID | Requisito | Prioridade | Status | Onde está |
|---|---|---|---|---|
| RNF-22 | A interface deve seguir um design system próprio (tokens, primitivos e componentes), ser responsiva e estar em português do Brasil | Importante | Entregue | `src/shared/ui` do repositório `luxclin-frontend` |

## Observabilidade

| ID | Requisito | Prioridade | Status | Onde está |
|---|---|---|---|---|
| RNF-23 | A API deve ter monitoramento de erros e desempenho, log estruturado com retenção de 30 dias e um endpoint de saúde que verifica banco, fila e limpeza de tokens | Importante | Entregue | [15-observabilidade.md](../arquitetura/15-observabilidade.md); `GET /api/health` |
| RNF-24 | O ambiente publicado deve alertar por e-mail quando a taxa de erro ou o tempo de resposta passarem do limite, e um monitor de disponibilidade deve consultar o endpoint de saúde a cada 5 minutos | Importante | Planejado | [15-observabilidade.md](../arquitetura/15-observabilidade.md); depende da publicação em produção |

## CI/CD e implantação

| ID | Requisito | Prioridade | Status | Onde está |
|---|---|---|---|---|
| RNF-25 | O sistema deve ser publicado em nuvem por pipeline de CI/CD, com HTTPS, verificação de saúde após a publicação e procedimento de reversão; a integração contínua (lint, testes e cobertura) já roda em pull request para `main` e `develop` (exceto rascunho) e em todo push para essas branches | Essencial | Em andamento | `.github/workflows/ci.yml`; [deploy.md](../deploy.md) |

## Serviço de análise preditiva

O serviço de análise preditiva fica em repositório próprio, com CI, testes e observabilidade próprios, e
seus requisitos não funcionais são mantidos na documentação dele. Do lado da API valem o RNF-10 e o
contrato das rotas internas descrito em [16-feature-store-ml.md](../arquitetura/16-feature-store-ml.md).
