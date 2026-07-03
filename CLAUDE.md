# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Commands

```bash
# Setup inicial (instala deps, gera chave, roda migrations, build do frontend)
composer setup

# Desenvolvimento (server + queue + logs + vite em paralelo)
composer dev

# Testes
composer test                              # toda a suite
sail test --filter "nome do teste"         # teste isolado
sail test tests/Feature/User/UserTest.php  # arquivo específico

# Code style (Laravel Pint)
./vendor/bin/pint          # corrige automaticamente
./vendor/bin/pint --test   # só verifica sem alterar

# Banco
sail artisan migrate:fresh --seed   # recria banco com dados de teste
sail artisan db:seed                # apenas roda os seeders
```


**Ambiente:** tudo roda via Laravel Sail (Docker). Suba os containers com `sail up -d` antes de qualquer comando `sail`.

## Arquitetura

### Stack e dependências-chave
- **Laravel 12** + PHP 8.3, PostgreSQL 17
- **Laravel Passport** (OAuth2 Password Grant) para autenticação
- **Spatie Permission** com *teams* ativado — cada clínica é um team
- **Spatie ActivityLog** — auditoria automática de mudanças nos models
- **Scribe** — documentação de API gerada a partir dos atributos PHP

### Fluxo de autenticação (Passport Proxy)
O `AuthService` chama o `AccessTokenController` do Passport **diretamente via PSR-7**, sem fazer requisição HTTP interna. Isso evita problemas de resolução de hostname no Docker/Sail. O `client_id` e `client_secret` do Password Grant ficam nas variáveis `PASSPORT_PROXY_CLIENT_ID` / `PASSPORT_PROXY_CLIENT_SECRET` e nunca são expostos ao frontend. Tokens expiram em 1 hora; refresh tokens em 7 dias.

### Multi-tenancy via `clinic_id`
Todo model de negócio deve usar a trait `HasTenantScope` (`app/Models/Concerns/HasTenantScope.php`). Ela aplica automaticamente `WHERE clinic_id = ?` em todas as queries e preenche o `clinic_id` na criação, usando o usuário autenticado via guard `api`. Ignorar essa trait significa vazar dados entre clínicas.

### Spatie Permission com Teams
O `clinic_id` do usuário é o *team ID* do Spatie. O middleware `SetPermissionTeamId` define isso em cada request. Em testes, é obrigatório chamar `app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id)` antes de atribuir roles — do contrário as permissões não ficam vinculadas à clínica correta.

### Rotas
Todas as rotas da API ficam em `routes/api.php` e são prefixadas com `/api/v1`. Sub-grupos temáticos são incluídos via `base_path('routes/api/<modulo>.php')`:
- `routes/api/auth.php` — login, registro, refresh, logout, set-password
- `routes/api/portal.php` — registro e agendamento de clientes (público + `role:client`)
- `routes/api/financial.php` — comissões (`auth:api` + `role:admin|owner`)
- `routes/api/resources.php` — recursos físicos: salas, equipamentos e procedimentos (`auth:api` + `role:admin|owner`)

### Camada de serviços e repositórios
Controllers são finos: validam entrada via `FormRequest`, delegam para o `Service` correspondente e retornam `JsonResponse`. Toda lógica de negócio fica nos `Services/`.

**Acesso ao banco é exclusivo dos Repositories** (`app/Repositories/`). Services nunca chamam Eloquent diretamente — eles dependem de interfaces (`Repositories/Contracts/`) injetadas via `AppServiceProvider`. Cada Repository concreto fica em `Repositories/Eloquent/` e deve usar a trait `HasTenantScope` no model correspondente para garantir isolamento de tenant. A estrutura de binding `Interface → Implementação` já está preparada em `AppServiceProvider::register()`.

### Roles e permissões
Quatro papéis definidos em `RolesAndPermissionsSeeder`: `admin`, `professional`, `receptionist`, `client`. O seeder é executado automaticamente antes de cada suite de testes (`TestCase::setUp`). Rotas admin usam `middleware('role:admin')`; permissões granulares usam `middleware('permission:<nome>')`.

### Respostas da API
Todas as respostas são JSON (middleware `ForceJsonResponse`). Formato de sucesso: `{"data": ...}`. Formato de erro padronizado via handlers em `bootstrap/app.php`:
```json
{"error": true, "code": "VALIDATION_ERROR", "message": "...", "details": {...}}
```
Códigos usados: `VALIDATION_ERROR` (422), `RESOURCE_CONFLICT` (409), `NOT_FOUND` (404), `UNAUTHENTICATED` (401), `FORBIDDEN` (403).

### Testes
O projeto usa **Pest 3** com `RefreshDatabase` nos testes de Feature. Para autenticar nas asserções HTTP, use `Passport::actingAs($user)` — não crie tokens reais. O `RolesAndPermissionsSeeder` já roda no `setUp` base; não é preciso chamá-lo manualmente nos testes, mas lembre de setar o `PermissionsTeamId` quando criar usuários com roles.


### Boas práticas de desenvolvimento

- Nunca mantenha imports inline
- Sempre verificar se não existe nenhum código morto, sem nenhuma utilidade
- Evitar duplicidade de lógica, sempre que possivel verificar se ja não existe dentro da feature uma lógica duplicada. Caso uma lógica esteja duplicada em features diferentes, considerar criar Helpers globais, apeas de lógicas que fizerem sentido.
- Toda nova feature deve ter testes cobrindo.
- Após toda feature implementada, rodar `sail artisan --pint`
- Regras de negócio devem ficar somente em Services
- Acesso ao banco somente via Repositories (exceto migrations/seeders/factories)
- Resources e requests não devem ter regras, caso for necessário crie Rules e as import