# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Commands

```bash
# Ambiente
sail up -d   # sobe laravel.test, pgsql, redis, worker e mailpit
sail down    # derruba os containers

# Testes
sail test                                  # toda a suite
sail test --filter "nome do teste"         # teste isolado
sail test tests/Feature/User/UserTest.php  # arquivo específico

# Code style (Laravel Pint)
sail bin pint          # corrige automaticamente
sail bin pint --test   # só verifica sem alterar

# Banco
sail artisan migrate:fresh --seed   # recria banco com dados de teste
sail artisan db:seed                # apenas roda os seeders
```


**Ambiente:** todo o desenvolvimento local roda via Laravel Sail (Docker); o Sail não vai para produção. O setup inicial (instalar dependências, gerar chave, migrations, Passport e seeders) está em [SETUP.md](SETUP.md), que é o caminho único. Suba os containers com `sail up -d` antes de qualquer comando `sail`.

## Arquitetura

### Stack e dependências-chave
- **Laravel 12** + PHP 8.3, PostgreSQL 17
- **Laravel Passport** (OAuth2 Password Grant) para autenticação
- **Spatie Permission** com *teams* ativado — cada clínica é um team
- **Spatie ActivityLog** — auditoria automática de mudanças nos models
- **Scribe** — documentação de API gerada a partir dos atributos PHP. O repositório versiona só a
  spec (`docs/api/openapi.yaml`); página, coleção e assets são gerados e ficam fora do git, e o job
  `docs` do CI falha se a spec commitada estiver atrasada. Ver `docs/arquitetura/14-documentacao-da-api.md`.

### Fluxo de autenticação (Passport Proxy)
O `AuthService` chama o `AccessTokenController` do Passport **diretamente via PSR-7**, sem fazer requisição HTTP interna. Isso evita problemas de resolução de hostname no Docker/Sail. O `client_id` e `client_secret` do Password Grant ficam nas variáveis `PASSPORT_PROXY_CLIENT_ID` / `PASSPORT_PROXY_CLIENT_SECRET` e nunca são expostos ao frontend. Tokens expiram em 1 hora; refresh tokens em 7 dias. A rotação do refresh token tem uma janela de graça (`auth.refresh_grace_seconds`, padrão 10s) em que reapresentar o mesmo token devolve o par já emitido, para que renovações concorrentes não derrubem uma sessão viva; reuso fora da janela invalida a cadeia. Além do password grant, existe o grant próprio `clinic_onboarding` (`app/OAuth/Grants/`), que troca o convite de onboarding por sessão para o owner que ainda não tem senha — grant novo exige a entrada correspondente em `oauth_clients.grant_types`, feita pelo `PassportSeeder`. Ver `docs/arquitetura/03-autenticacao-passport.md`.

### Multi-tenancy via `clinic_id`
Todo model de negócio deve usar a trait `HasTenantScope` (`app/Models/Concerns/HasTenantScope.php`). Ela aplica automaticamente `WHERE clinic_id = ?` em todas as queries e preenche o `clinic_id` na criação, usando o usuário autenticado via guard `api`. Ignorar essa trait significa vazar dados entre clínicas.

### Spatie Permission com Teams
O `clinic_id` do usuário é o *team ID* do Spatie. O middleware `SetPermissionTeamId` define isso em cada request. Em testes, é obrigatório chamar `app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id)` antes de atribuir roles — do contrário as permissões não ficam vinculadas à clínica correta. O mesmo vale fora de requisição HTTP: em comando artisan o middleware não roda, e o `ClinicProvisioningService` chama o `setPermissionsTeamId` explicitamente por isso. Ver `docs/arquitetura/08-provisionamento-clinica.md`.

### Rotas
Todas as rotas da API ficam em `routes/api.php` e são prefixadas com `/api/v1`. Sub-grupos temáticos são incluídos via `base_path('routes/api/<modulo>.php')`:
- `routes/api/auth.php` — login, refresh, logout, set-password. Não há cadastro público: conta de quem opera a clínica nasce por provisionamento (`clinic:provision`) ou por convite do admin
- `routes/api/portal.php` — registro e agendamento de clientes (público + `role:client`)
- `routes/api/financial.php` — comissões (`auth:api` + `role:admin|owner`)
- `routes/api/resources.php` — recursos físicos: salas, equipamentos e procedimentos (`auth:api` + `role:admin|owner`)

### Camada de serviços e repositórios
Controllers são finos: validam entrada via `FormRequest`, delegam para o `Service` correspondente e retornam `JsonResponse`. Toda lógica de negócio fica nos `Services/`.

**Acesso ao banco é exclusivo dos Repositories** (`app/Repositories/`). Services nunca chamam Eloquent diretamente — eles dependem de interfaces (`Repositories/Contracts/`) injetadas via `AppServiceProvider`. Cada Repository concreto fica em `Repositories/Eloquent/` e deve usar a trait `HasTenantScope` no model correspondente para garantir isolamento de tenant. A trait falha fechado: usuário autenticado sem `clinic_id` não lê nem grava nada (403), enquanto requisição **sem** usuário autenticado segue sem escopo — é o que mantém vivas a URL assinada de foto clínica, os serviços por evento e os comandos. Ver `docs/arquitetura/02-multi-tenancy.md`. A estrutura de binding `Interface → Implementação` já está preparada em `AppServiceProvider::register()`.

Contrato de **serviço** (não de repositório) fica em `app/Services/<Domínio>/Contracts/` — é o caso do `MxResolverInterface`, que sai de interface para o teste não depender de DNS real. `app/Repositories/Contracts/` é só para repositório.

### Estados e tipos de domínio: enums
Todo conjunto fechado de valores de domínio (status, tipo, modalidade) é um **backed enum de string** em `app/Enums/`, com o `value` igual à string persistida no banco — nunca `const` string solta no model nem literal cru espalhado pelo código. A exceção é o conjunto cujo valor persistido e de contrato já é numérico por alinhamento com uma semântica externa: aí o enum é int-backed, como o `Weekday`, cujos valores seguem o `Carbon::dayOfWeek` (domingo é 0) e trafegam assim no payload. O model faz o cast em `casts()` (`'status' => AppointmentStatus::class`), e Services, Repositories, Requests, Resources e Controllers trabalham com o enum, não com a string.

Ramificação por estado usa `match` sobre o enum **sem braço `default`** que engula o desconhecido: é isso que faz o PHP cobrar o case faltante (`UnhandledMatchError`) quando alguém adiciona um valor novo. Regras derivadas do estado (ex.: "quais status ainda são editáveis") vivem como método do próprio enum, não como array espalhado.

Vale para **todo código novo**. O que ainda usa `const` string (`ClinicalRecord`, `DataSubjectRequest`, `ClinicalRecordPhoto`, `commission_type`) está sendo migrado gradualmente pela LUX-158 — ao encostar num desses, prefira migrar o conjunto inteiro a acrescentar mais uma const.

### Roles e permissões
Cinco papéis definidos em `RolesAndPermissionsSeeder`: `owner`, `admin`, `professional`, `receptionist`, `client` — `owner` e `admin` recebem o conjunto completo de permissões; os outros três recebem recortes. O `TestCase::setUp` executa o seeder nos testes que declaram trait de banco (`RefreshDatabase`, `DatabaseTruncation`, `DatabaseMigrations` ou `DatabaseTransactions`); teste que não declara nenhuma delas não tem papel semeado — se precisar de papel, declare o trait.

Nenhuma rota usa `role:admin` sozinho — acesso administrativo é sempre `middleware('role:admin|owner')`, porque `owner` é o papel de quem é dono da clínica e não pode ter menos acesso que o administrador que ele cadastrou. Esquecer o `|owner` fecha a porta justamente para quem contratou o sistema. Permissões granulares usam `middleware('permission:<nome>')`.

### Respostas da API
Todas as respostas são JSON (middleware `ForceJsonResponse`). Formato de sucesso: `{"data": ...}`. Formato de erro padronizado via handlers em `bootstrap/app.php`:
```json
{"error": true, "code": "VALIDATION_ERROR", "message": "...", "details": {...}}
```
Códigos usados: `VALIDATION_ERROR` (422), `RESOURCE_CONFLICT` (409), `NOT_FOUND` (404), `UNAUTHENTICATED` (401), `INVALID_CREDENTIALS` (401), `ACCOUNT_LOCKED` (401), `REFRESH_TOKEN_REUSED` (401), `INVALID_SIGNATURE` (401), `FORBIDDEN` (403), `ONBOARDING_INCOMPLETE` (403), `TOO_MANY_REQUESTS` (429), `MAIL_CONFIGURATION_ERROR` (500).

### Testes
O projeto usa **Pest 3** com `RefreshDatabase` nos testes de Feature. Para autenticar nas asserções HTTP, use `Passport::actingAs($user)` — não crie tokens reais. O `RolesAndPermissionsSeeder` roda no `setUp` base para quem declara trait de banco; não é preciso chamá-lo manualmente, mas lembre de setar o `PermissionsTeamId` quando criar usuários com roles. Teste de unidade sem trait de banco não é semeado — é o que permite o `--parallel`, já que só quem declara o trait recebe banco próprio por processo.


### Boas práticas de desenvolvimento

- Nunca mantenha imports inline
- Sempre verificar se não existe nenhum código morto, sem nenhuma utilidade
- Evitar duplicidade de lógica, sempre que possivel verificar se ja não existe dentro da feature uma lógica duplicada. Caso uma lógica esteja duplicada em features diferentes, considerar criar Helpers globais, apeas de lógicas que fizerem sentido.
- Toda nova feature deve ter testes cobrindo.
- Após toda feature implementada, rodar `sail bin pint`
- Regras de negócio devem ficar somente em Services
- Acesso ao banco somente via Repositories (exceto migrations/seeders/factories)
- Resources e requests não devem ter regras, caso for necessário crie Rules e as import
- Estado ou tipo de domínio com valores fechados é enum em `app/Enums/`, nunca const string no model