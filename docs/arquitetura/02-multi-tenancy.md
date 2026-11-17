# 2. Multi-tenancy com HasTenantScope

## O problema

O Luxclin é um SaaS: várias clínicas compartilham o mesmo banco de dados. O risco número um de
qualquer sistema multi-tenant com banco compartilhado é o **vazamento entre tenants** — a clínica A
enxergar pacientes, agendamentos ou dados financeiros da clínica B. Um único `where` esquecido em
uma query é suficiente para isso acontecer.

## A decisão: escopo global automático, não disciplina manual

Em vez de confiar que todo desenvolvedor lembrará de filtrar por `clinic_id` em toda query, o
projeto centraliza o filtro na trait `HasTenantScope`
(`app/Models/Concerns/HasTenantScope.php`), aplicada a **todo Model de negócio**. A regra do
filtro mora no `CurrentClinicScope` (`app/Models/Scopes/CurrentClinicScope.php`), que a trait
registra como global scope:

```php
class CurrentClinicScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $user = Auth::guard('api')->user();

        if ($user === null) {
            return;
        }

        $column = $model->getTable().'.clinic_id';

        if ($user->clinic_id === null) {
            $builder->whereIn($column, []);

            return;
        }

        $builder->where($column, $user->clinic_id);
    }
}

trait HasTenantScope
{
    public static function bootHasTenantScope(): void
    {
        static::addGlobalScope('tenant', new CurrentClinicScope);

        static::creating(function ($model): void {
            $user = Auth::guard('api')->user();

            if ($user === null) {
                return;
            }

            if ($user->clinic_id === null) {
                throw new AuthorizationException(...);
            }

            if (empty($model->clinic_id)) {
                $model->clinic_id = $user->clinic_id;
            }
        });
    }
}
```

Dois mecanismos em um:

1. **Global scope `tenant`** — todo `SELECT` gerado pelo Eloquent para esse model ganha
   automaticamente `WHERE <tabela>.clinic_id = ?` com a clínica do usuário autenticado. A regra
   mora no `CurrentClinicScope` (`app/Models/Scopes/`), que o binding de rota do `User` também
   usa (ver "A barreira do User").
2. **Hook `creating`** — todo registro criado recebe o `clinic_id` do usuário automaticamente,
   impedindo criação "sem dono" (ou, pior, com o tenant errado vindo do payload).

## Sem usuário é diferente de usuário sem clínica

Essa é a distinção que sustenta a trait, e confundir as duas é a diferença entre proteger e quebrar.

**Sem usuário autenticado** o escopo não se aplica, e isso é proposital: não há clínica de
referência para aplicar. É um contexto legítimo e frequente — a URL assinada da foto clínica
(`clinical.photos.serve`, que roda sob `middleware('signed')` e não sob `auth:api`), serviços
disparados por evento, seeders e comandos Artisan.

**Usuário autenticado sem `clinic_id`** é outra coisa: uma conta que não pertence a clínica
nenhuma. Ela não lê nada e não grava nada — a leitura devolve conjunto vazio e a escrita levanta
`AuthorizationException`, que o handler traduz para `403 FORBIDDEN`. Os portões de clínica das
rotas (`onboarding.completed`, `clinic.readable`/`clinic.writable` e `plan.module:`) seguem a mesma
regra e recusam essa conta com `403 FORBIDDEN` (documento 4, "A cadeia completa de um request
autenticado").

Até a LUX-196 as duas situações caíam no mesmo `if ($user?->clinic_id)`, e o resultado é que a
conta sem clínica navegava **sem escopo algum** — enxergando todas as clínicas. O que segurava a
porta era o middleware de papel, não o isolamento: bastaria conceder um papel a uma conta dessas,
ou criar uma rota autenticada sem `role:`, para a varredura acontecer em silêncio.

Detalhe de implementação que não é óbvio: negar tudo é `whereIn(coluna, [])`, não
`where(coluna, null)` — este último vira `IS NULL` e devolveria justamente as linhas órfãs.

## Detalhes que importam

- **O escopo depende do guard `api`.** Consequências práticas:
  - Em comandos Artisan, jobs sem contexto de request e no Tinker, **não há filtro** — código
    nesses contextos precisa escopar explicitamente por clínica.
  - Em testes, o filtro só passa a valer depois do `Passport::actingAs($user)`.
- **O nome da tabela é prefixado** (`$model->getTable().'.clinic_id'`) para a query não
  ficar ambígua em joins — sem isso, um join entre duas tabelas com `clinic_id` quebraria.
- **`empty($model->clinic_id)`** no hook `creating` significa que um valor já definido não é
  sobrescrito — útil em seeders, mas exige atenção: nunca aceite `clinic_id` vindo do payload de
  um request (mass assignment), senão o usuário escolhe o tenant que quiser.
- **Bypass consciente:** `Model::withoutGlobalScope('tenant')` existe e é legítimo em código
  administrativo — mas cada uso é um ponto de auditoria. Se aparecer em code review sem
  justificativa, é um achado crítico.

## O que a trait NÃO resolve sozinha

- **Route model binding:** `Route::get('/rooms/{room}', ...)` resolve o model **com** o escopo
  aplicado (um id de outra clínica resulta em 404, não em 403 — não revelamos que o recurso
  existe). O `User` não usa a trait e tem o binding escopado à parte (ver "A barreira do
  User"). Mas queries manuais com `DB::table()` ignoram o Eloquent e, portanto, o escopo — mais
  um motivo para a regra "banco só em Repository" (documento 1).
- **Autorização por papel:** a trait garante "só vejo dados da minha clínica", não "posso fazer
  esta ação". Isso é papel do Spatie Permission + Policies (documento 4).

## A barreira do User

O `User` guarda paciente, profissional e equipe, e cada um pertence a uma clínica pela coluna
`users.clinic_id`. Ele é o único model de negócio **sem** o `HasTenantScope`, e o isolamento dele
se apoia em três peças.

### Por que não há global scope no User

O usuário é procurado antes de existir clínica no contexto: o login e o Passport partem do e-mail
(`User::findForPassport`), o reset de senha e a troca de e-mail por link partem de um token, e o
grant `clinic_onboarding` parte do convite. O próprio guard `api` carrega o usuário autenticado
pelo provider `eloquent` (`retrieveById`). Um escopo global no User faria essa resolução depender
dela mesma: para saber a clínica é preciso achar o usuário, e para achar o usuário seria preciso
saber a clínica. Por isso o filtro de clínica do User é explícito, em dois pontos de entrada.

### O binding de rota com escopo

Os parâmetros `{user}`, `{client}` e `{professional}` das rotas autenticadas da equipe resolvem
um `User`, e o `User::resolveRouteBindingQuery` aplica a eles o mesmo `CurrentClinicScope` do
`HasTenantScope`.
O comportamento é o dos outros models:

- **ator autenticado no guard `api`:** id de outra clínica não resolve e a resposta é
  `404 NOT_FOUND`, antes de validação, permissão ou Policy;
- **ator autenticado sem `clinic_id`:** nada resolve (falha fechado);
- **id que não é UUID:** `404 NOT_FOUND`, sem consulta ao banco. O `HasUuids` faz essa guarda no
  `resolveRouteBindingQuery` dele, e sobrescrever o método no `User` a tirava: o Postgres recusava o
  valor na coluna `uuid` (`22P02`) e a resposta era `500`. A guarda voltou no método do `User`. As
  rotas que recebem o id cru, sem binding (`{id}` dos atendimentos e do portal, `{procedure}` dos
  lookups da agenda), declaram `whereUuid` pelo mesmo motivo;
- **sem usuário autenticado** (rota assinada, webhook, comando): sem escopo. Hoje nenhuma rota
  pública ou assinada recebe `User` por binding, e o canal `users.{id}` do broadcasting recebe o
  id como string.

O binding padrão continua sem os apagados (`SoftDeletes`), e o escopo vale também para uma rota
que use `->withTrashed()`, porque as duas resoluções passam pelo `resolveRouteBindingQuery`.

### O canal único pelo `UserRepository`

Fora do binding, toda leitura de usuário passa pelo `UserRepositoryInterface`, e o método recebe
`string $clinicId`. Para buscar um usuário por id dentro da clínica, use o `findForClinic`. As
exceções estão marcadas no próprio contrato com o atributo `#[WithoutClinic('motivo')]`
(`app/Repositories/Attributes/WithoutClinic.php`):

| Método | Por que não recebe a clínica |
|---|---|
| `find` | login, Passport, convite, reset de senha e troca de e-mail localizam a conta antes de haver clínica no contexto |
| `findByEmail` | login, Passport, reset de senha e convite partem do e-mail, que é único no sistema todo |
| `emailExistsIncludingTrashed` | o e-mail é único no sistema todo, inclusive entre contas apagadas, então a checagem enxerga todas as clínicas |
| `lockForUpdate` | trava a linha de um usuário já localizado: o próprio ator, o titular de um token ou o profissional já conferido na clínica |
| `lockForNoKeyUpdate` | trava profissionais já localizados na clínica, para serializar a escrita da agenda e da equipe |
| `markSetupTourCompleted` | grava no registro do próprio usuário autenticado |
| `create` | grava um usuário novo, sem ler os existentes; a clínica vem nos dados |

**O e-mail em uso responde para qualquer clínica, e o risco é aceito.** O `UniqueEmail`
(cadastro e edição de paciente, troca de e-mail) e o cadastro de equipe recusam com `422` o e-mail que
já pertence a uma conta de qualquer clínica, inclusive removida. Quem tem permissão de cadastrar
consegue, assim, saber se um endereço tem conta no Luxclin. É inerente ao desenho, não um vazamento a
fechar: o e-mail é a credencial do login e único no sistema todo (índice `users_email_unique`), e
aceitar o cadastro para recusar depois, fora da resposta, trocaria um oráculo por uma conta que a
clínica acha que criou. A resposta não diz qual clínica nem que papel a conta tem. Apontado no pentest
de 13/11/2026 e registrado aqui sem correção.

Os métodos que recebem uma instância de `User` (`update`, `delete`, `markEmailVerified`,
`setLoginLock`, `loadProfessionalListing`, `syncActiveProceduresAsProfessional`) não localizam
ninguém: operam sobre um usuário que já passou por um dos caminhos acima.

### O teste que cobra a barreira

Dois testes cobram a barreira no CI.

`tests/Unit/Architecture/UserTenantIsolationArchitectureTest.php` lê os tokens de `app/` e reprova:

- `User::` estático ou query crua na tabela `users` (`table`, `from` e os `join`) em qualquer
  ponto de `app/`, inclusive `app/Repositories/`. Conta como query crua também a tabela tirada do
  model (`DB::table((new User)->getTable())`) e a query aberta por um `new User` sem argumentos
  (`(new User)->newQuery()` e `newModelQuery()`). O `UserRepository` fica de fora porque é o canal
  que a regra seguinte cobre. As consultas atuais dos outros repositórios (`ClientRepository`,
  `ClinicPurgeRepository`, `AppointmentRepository`, `AppointmentActivityRepository`,
  `FeatureSourceRepository` e os concerns `QueriesProfessionalsInClinic` e
  `QueriesUsersByRoleInClinic`) ficam numa lista `arquivo::método`, cada entrada com o motivo;
- método do `UserRepositoryInterface` sem `string $clinicId`, sem parâmetro `User` e sem
  `#[WithoutClinic]`. Também reprova, sem `$clinicId` nem `#[WithoutClinic]`, o método em que o
  parâmetro `User` vem acompanhado de outro critério de busca (`string`, `int` ou sem tipo);
- chamada a método sem clínica do repositório fora da lista de chamadores autorizados
  (`arquivo::método->chamada`, cada entrada com o motivo).

As duas listas reprovam também a entrada morta, cuja chamada não existe mais, para não sobrar
autorização esquecida.

O mesmo arquivo traz um autoteste das três regras, com fontes de exemplo que precisam ser
acusadas e outras que não podem ser, para que o detector não fique cego sem ninguém perceber.

`tests/Feature/Authorization/UserRouteBindingScopeTest.php` percorre as rotas e confere que todo
parâmetro tipado `User` só resolve dentro da clínica do ator. Ele também cobra o 404 antes da
validação do corpo e o 404 ao ator sem clínica.

Limitações conhecidas:

- as duas listas têm granularidade de método (`arquivo::método` nas consultas da primeira regra,
  `arquivo::método->chamada` nos chamadores), então uma segunda consulta ou chamada dentro de um
  método já autorizado passa sem ser acusada. O `ClinicPurgeRepository::purge`, por exemplo, já
  tem duas consultas sob uma entrada só;
- um parâmetro `array` ao lado de `User` não conta como critério de busca (`findMany(User $actor,
  array $ids)` passaria), porque o tipo não distingue dados a gravar de ids a buscar;
- o binding filho (`scopeBindings`, ou `{parent}/{child:campo}`) resolve o `User` pela relação
  do pai, e o escopo só vale porque o `Model::resolveChildRouteBindingQuery` também chama o
  `resolveRouteBindingQuery` do `User`. Hoje não existe nenhum binding filho de `User`; se surgir
  um, o `UserRouteBindingScopeTest` precisa crescer para cobri-lo;
- a query aberta por instância só é acusada no `new User` sem argumentos: `(new User([...]))->newQuery()`
  e `$user->newQuery()` ou `$user->getTable()` numa instância existente passam sem ser acusados.

Precisa de um método sem clínica? Ele entra no contrato com o `#[WithoutClinic]` e o motivo, e o
chamador entra na lista do teste. As duas entradas ficam visíveis no diff, para o review decidir.

## Como testar o isolamento

Todo teste de feature relevante inclui o caso cross-tenant: cria a clínica A e a B, autentica na
A e comprova que registros da B não aparecem na listagem e retornam 404 no acesso direto por id.
Ver o documento 5 para o padrão completo.
