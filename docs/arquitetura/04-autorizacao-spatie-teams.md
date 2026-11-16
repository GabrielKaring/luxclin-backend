# 4. Autorização: Spatie Permission com teams

## O problema

Multi-tenancy resolve "quais dados eu enxergo" (documento 2), mas não "o que eu posso fazer".
Um recepcionista e um administrador da mesma clínica enxergam os mesmos pacientes, porém têm
poderes diferentes. E há uma sutileza: o **mesmo usuário** poderia ter papéis diferentes em
clínicas diferentes — o papel não é um atributo global do usuário, é um vínculo usuário‑clínica.

## A decisão: Spatie Permission com o recurso *teams*

O pacote `spatie/laravel-permission` com `teams` ativado adiciona uma dimensão a cada atribuição
de role/permission: o **team ID**. No Luxclin, o team ID **é o `clinic_id`** — ou seja, "Gabriel é
`admin`" nunca existe sozinho; o que existe é "Gabriel é `admin` **na clínica X**".

### O middleware que define o contexto

Para o Spatie saber em qual team operar, cada request autenticado passa pelo middleware
`SetPermissionTeamId` (`app/Http/Middleware/SetPermissionTeamId.php`):

```php
public function handle(Request $request, Closure $next): Response
{
    $user = $request->user('api');

    if ($user && $user->clinic_id) {
        $this->registrar->setPermissionsTeamId($user->clinic_id);
    }

    return $next($request);
}
```

Sem esse passo, qualquer verificação `hasRole()`/`can()` consultaria o team errado (ou nenhum) e
falharia de forma silenciosa. É o mesmo princípio do `HasTenantScope`: o contexto de tenant é
definido **uma vez, em um lugar só**, e todo o resto do código o assume.

## Os papéis

Cinco papéis, em dois tipos:

| Role | Onde vive | Uso |
|------|-----------|-----|
| `owner` | por clínica | Dono da clínica — a matriz inteira, fixa, mais `billing.manage` |
| `admin` | por clínica | Administrador |
| `professional` | por clínica | Profissional de saúde |
| `receptionist` | por clínica | Recepção |
| `client` | global | Cliente/paciente (portal) |

- **Os quatro papéis de equipe são por clínica** (`roles.clinic_id` = clínica, enum `ClinicRole`).
  Cada clínica tem o próprio `admin`, com o próprio conjunto de permissões, e mexer no da clínica A
  não muda nada na B. O `RoleRepository::provisionClinicRoles` cria os quatro com os defaults de
  `ClinicRole::defaultPermissions()`, e é chamado em todo lugar que cria clínica: no
  provisionamento (documento 8), no `afterCreating` da `ClinicFactory` e no `TestUsersSeeder` e no
  `DemoAgendaSeeder`; o `RolesAndPermissionsSeeder` também o chama, para reprovisionar toda clínica
  existente.
- **O `client` é global** (`clinic_id` nulo) e só tem `patients.view-own-portal`. O vínculo dele
  continua por clínica, no pivô: o papel é um só, o paciente pertence a uma clínica.
- **Não existe papel de equipe global.** O Spatie resolve papel por nome com
  `clinic_id IS NULL OR clinic_id = team` e fica com o primeiro: um `admin` global ao lado do
  `admin` da clínica seria ambíguo. Banco criado antes dessa regra tem papéis globais de equipe e
  precisa de `migrate:fresh --seed`.
- **Reprovisionar não desfaz a matriz.** Papel editável que já existe mantém o conjunto que a
  clínica escolheu; só papel recém-criado recebe o default. O `owner` é a exceção: é sempre
  ressincronizado com os defaults dele (a matriz inteira e `billing.manage`). Permissão nova chega
  ao dono de toda clínica quando entra na matriz ou quando é posta de forma explícita nos defaults do
  owner, como o `billing.manage`; a que fica fora da matriz e dos defaults dele não chega. Para os
  outros três, permissão nova nasce desligada nas clínicas existentes. Quando ela precisa chegar a
  outro papel das clínicas existentes, a concessão é uma migração de dados, como a do
  `patients.export`, que liga a permissão também para o `admin` de cada clínica.

## Quem atende: perfil, não papel

Quem atende na clínica é quem tem registro em `professional_profiles` nela, qualquer que seja o
papel. O papel diz só o que a pessoa pode fazer. Uma recepcionista ou um admin com perfil aparece na
listagem de profissionais e pode ser escolhido no agendamento, e continua com as permissões do
próprio papel. O owner nasce com perfil no provisionamento, por isso atende desde o início.

O critério mora no `QueriesProfessionalsInClinic`, que consulta o perfil da clínica informada, e
não o tenant ambiente. Ele é usado em quatro pontos:

- `UserRepository::professionalsForClinic`: a listagem de `GET /professionals`, inclusive inativos;
- `UserRepository::isProfessionalInClinic`: a `ProfessionalPolicy` (`PUT /professionals/{id}` e as
  ausências), que responde 404 a quem não tem perfil, e a regra `IsClinicProfessional`
  (`professional_id` do agendamento interno e do portal, e `professional_ids` do procedimento), que
  responde 422 com "não atende nesta clínica", e a disponibilidade interna, que devolve lista vazia
  a quem não tem perfil, como ao inativo;
- `SetupGuideRepository::hasActiveProfessional`: o passo `team` do guia fica concluído com um
  usuário ativo, com perfil e que não seja o owner. O convite pendente conta, porque a conta nasce
  ativa;
- `ProcedureRepository::activeProfessionals` e `bookableOnline`: só quem tem perfil, além de ativo e
  vinculado ao procedimento, aparece em `GET /procedures/{id}/professionals`, gera horário na
  disponibilidade do portal e entra como alternativa quando o profissional escolhido no portal não
  está livre. O procedimento cujos vinculados não têm perfil sai do portal.

Trocar o papel de quem atende não muda quem atende, e por isso não manda os agendamentos dela para
revisão. Só desativar a conta faz isso.

O `POST /professionals` cria a conta com o papel de `role` (`professional` quando omitido; `owner`
não é aceito). Papel diferente de `professional` dá acesso de equipe, por isso a
`ProfessionalPolicy::create` exige também `users.manage`, além do `professionals.manage` da rota.

O `PUT /professionals/{id}` segue a mesma divisa. Editar o owner, nos dados ou nas ausências (que
passam pelo mesmo gate `update-professional`), é gerir a conta de quem responde pela clínica, e a
`ProfessionalPolicy::update` exige `users.manage` para isso: sem ela, 403 `FORBIDDEN`, sem gravar.
Mudar o status do owner continua proibido a todos.

**O último admin ativo.** A clínica não fica sem admin ativo. Perder o admin é ser desativado, pelo
`PUT /professionals/{id}` (corpo só de status ou completo) ou pelo `PUT /users/{id}`, ou ser rebaixado
pelo `PUT /users/{id}` para `receptionist` ou `professional`, mantendo-se ativo. Promover a `owner` não
conta, porque o owner tem a matriz inteira: o papel que mantém a administração é decidido pelo
`ClinicRole::keepsClinicAdministration()`. Se o alvo é o único admin ativo, a resposta é 422
`VALIDATION_ERROR` com "A clínica deve ter ao menos 1 admin ativo." em `is_active` (desativação) ou em
`role` (rebaixamento), sem gravar nada. A regra é
uma só, no `UserService` (`lockAndKeepAnActiveAdmin`), chamada pelo `update` e pelo
`updateWithActivation`, por onde passam as duas rotas. A ordem das travas é a mesma nos três caminhos,
o que evita deadlock entre eles:

1. a linha do alvo (`UserRepository::lockInClinicAndRefresh`), relida depois de travada: o admin que
   outra requisição já desativou depois de ser lido conta como inativo, e desativá-lo de novo é sem
   efeito, sem 422;
2. só quando a chamada tira o admin de alguém ativo, uma trava consultiva do PostgreSQL por clínica
   (`UserRepository::lockActiveAdminsForTransaction`), até o fim da transação, e então a contagem.

Com a segunda trava, duas operações simultâneas sobre os dois únicos admins (duas desativações, ou
um rebaixamento e uma desativação) se enfileiram, e a segunda conta já sem a primeira e recebe o
422. Sem ela, cada uma contava dois admins ativos antes de a outra gravar, e as duas passavam.

**Consequência das permissões.** Os padrões do `receptionist` não trazem `medical-records.*` nem
`financial.view-own-commissions`. A recepcionista que atende aparece na agenda, mas não abre o
prontuário nem vê a própria comissão até a clínica liberar essas permissões para o papel em
`/settings/permissions`. É uma decisão de produto, e o código não concede nada por ter perfil.

## O catálogo de permissões

O catálogo é o enum `PermissionName` (`app/Enums/`): o `value` é o nome em `permissions.name` e
o que vai no middleware. Cada caso diz o módulo (`PermissionModule`), o rótulo em pt-BR e se entra
na matriz (`inMatrix()`). Duas ficam fora da matriz: `patients.view-own-portal`, que é do `client`,
e `billing.manage` (módulo `billing`), que é assinar, trocar e cancelar o plano e só o owner tem.
Ela está nos defaults do owner de forma explícita, não por ser parte da matriz, e não aparece em
`/settings/permissions`: nem como módulo, nem no conjunto de papel nenhum, e o update a recusa.
O seeder cria as permissões a partir do enum, então permissão nova é um caso novo no enum, e não
uma string no seeder.

Os defaults reproduzem o acesso que cada papel tinha quando as rotas ainda decidiam por papel: o
`admin` tem a matriz inteira menos `appointments.view-own`, que é a agenda do próprio profissional;
o `professional` e o `receptionist` têm recortes. A lista é o `match` de
`ClinicRole::defaultPermissions()`, sem `default`. Duas mudanças de acesso vieram junto: o owner
passou a abrir o painel do profissional (`/dashboard/professional`) por ter a matriz inteira, e ele
já podia atuar como profissional; e o `GET /clients` passou de `patients.view` para
`patients.view|medical-records.view`, e quem só tem a segunda, como o profissional, lista apenas os
pacientes que já atendeu, com agendamento em andamento ou concluído. `medical-records.full-access`
amplia esse alcance para a clínica inteira, como `patients.view`, na lista e no cadastro (detalhe,
agendamentos, resumo e alertas), mas não abre a rota sozinho: sem `patients.view` nem
`medical-records.view`, a resposta é 403.

**Conteúdo clínico: uma regra só.** A linha do tempo e a comparação de sessões do prontuário, as
notas clínicas (`/clients/{id}/notes`), os documentos (`/clients/{id}/documents`) e o PDF do
prontuário (`/clients/{id}/medical-record.pdf`) passam todos pelo
`ClinicalAccess::ensureCanAccessClient` (`app/Services/Clinical/`): só com
`medical-records.full-access` ou com o paciente atendido pelo próprio usuário. Aqui `patients.view`
não amplia nada, porque abre o cadastro, não o prontuário: um papel com `patients.view` e
`medical-records.view`, sem `full-access`, recebe 404 `NOT_FOUND` nessas rotas para o paciente que
não atendeu, como o de outra clínica. A regra vale para a leitura e para a escrita de notas e
documentos. Os papéis padrão não mudam: owner e admin têm `full-access`, o `professional` só via
os atendidos e a recepção não tem `medical-records.*`. Os alertas ficam de fora de propósito: a
rota deles aceita `patients.edit` para a recepção gerenciar o alerta, e seguem o alcance do
cadastro. A URL assinada do arquivo (`GET /clinical/documents/{document}`) também fica fora: ela só é
emitida pela listagem e pelo envio de documentos, que passam pela regra, e vale pela assinatura. O
cadastro (`ClientService`) e o conteúdo clínico usam as mesmas duas checagens do `ClinicalAccess`
(paciente da clínica e paciente atendido) e diferem só no que amplia o alcance: `patients.view` ou
`full-access` no cadastro, só `full-access` no clínico.

## Rota decide por permissão, não por papel

Toda rota interna usa `middleware('permission:<nome>')` com um nome do catálogo, e decisão dentro
do código pergunta `$user->can('<nome>')` — é o caso de quem vê CPF sem máscara
(`patients.view-identity`) e de quem altera registro clínico de outro autor
(`medical-records.full-access`). Assim a matriz editável alcança tanto o acesso à rota quanto a
regra do Service.

A busca de `GET /clients?search=` segue a máscara do CPF. Quem não tem `patients.view-identity`
(`User::seesFullPatientIdentity()`) vê o CPF parcial e só acha o paciente por CPF digitando os 11
dígitos exatos; com menos, a parte numérica da busca casa só com o telefone, e o nome continua
parcial. Sem isso, buscar pedaços de dígitos revelaria o CPF inteiro, um trecho por vez. Quem tem
`patients.view-identity` mantém a busca parcial por CPF.

O check-in é o caso em que as duas camadas se somam. A rota exige `appointments.check-in`, que o
`professional` tem por padrão, e o `AppointmentSchedulingService` restringe o alcance: sem
`appointments.view-all`, o ator só faz check-in no agendamento em que ele é o profissional, e o de
outro profissional responde 404, como agendamento inexistente, sem mudar o status. Quem tem
`appointments.view-all` (recepção, admin e owner, por padrão) faz check-in em qualquer agendamento
da clínica. A checagem roda sobre a linha já travada, antes da validação do status, para que o 422
de status não revele que o agendamento existe.

A leitura da agenda segue o mesmo recorte. `GET /appointments` e `GET /appointments/{id}` aceitam
`appointments.view-all|appointments.view-own`, e o `professional` entra pela segunda. Sem
`view-all`, a lista sai só com os agendamentos do próprio ator, em qualquer status, e o
`professional_id` da query é ignorado sem erro; o detalhe de agendamento de outro profissional
responde 404, como o inexistente e o de outra clínica. Sem nenhuma das duas, 403. A regra mora num
ponto só do `AppointmentSchedulingService`, usado pela lista, pelo detalhe e pelo check-in. A
disponibilidade (`/appointments/availability`) e os lookups do agendamento
(`/procedures/{procedure}/professionals|rooms`) continuam só com `appointments.view-all`, porque
servem a quem marca para qualquer profissional.

A lista de atendimentos não finalizados (`GET /appointments/unfinished`) é o aviso de quem atende,
não da agenda, e por isso exige `medical-records.create`: a recepção, com os padrões do papel, recebe
403. Ela traz os agendamentos `in_progress` cujo término passou há mais de 60 minutos, tolerância
fixada no `AppointmentSchedulingService`; finalizar o prontuário conclui o atendimento e o tira da
lista. O alcance é o do prontuário: com `medical-records.full-access` (owner e admin, por padrão) a
clínica inteira, e sem ela só os do próprio profissional. Saem no máximo 50, por `starts_at`
ascendente, e `meta.total` conta todos os do recorte.

O preço do agendamento segue a mesma ideia, decidido por `User::seesAppointmentPrice()`: ele sai
para quem tem `financial.view-reports`, `appointments.view-all` ou `patients.view-own-portal`, ou
seja, quem vê o financeiro, quem gere a agenda (a recepção inclusive, porque é ela quem informa o
valor) e o paciente no portal, nos próprios agendamentos. Para os demais, como o `professional`
pelos padrões do papel, o `price` do `AppointmentResource` e do `ClientAppointmentResource` sai
`null`, com a chave presente, em todas as rotas que os devolvem (agenda, detalhe, criação, edição,
confirmação, cancelamento, falta, check-in, `GET /clients/{client}/appointments` e portal). A mesma
regra vale para a soma dos preços: o `total_investment` de `GET /clients/{client}/summary` sai
`null`, anulado no `ClientService`, e a linha "Investimento total" some do PDF do prontuário,
anulada no `MedicalRecordExportService`. O `CommissionResource` não muda: a profissional continua
vendo o preço e o valor da própria comissão.

Só dois gates continuam por papel, porque neles a pergunta é **quem é**, não **o que pode**:

- `role:client` no portal e nos pedidos de privacidade do titular;
- `role:owner` no onboarding da clínica.

O mesmo critério mantém por papel as Policies que protegem o owner: só um `owner` cria ou altera
outro `owner` (`UserPolicy`), e ninguém ativa ou desativa o owner nem a si mesmo
(`ProfessionalPolicy`).

O `RouteAuthorizationArchitectureTest` percorre as rotas de `api/v1` e reprova `role:` que não
seja exatamente `role:client` ou `role:owner`, e rota autenticada sem `permission:` fora das da
própria conta, do onboarding e do titular.

## A matriz editável

`GET /api/v1/settings/permissions` devolve o catálogo agrupado por módulo e o conjunto de cada um
dos quatro papéis de equipe da clínica do ator. `PUT /api/v1/settings/permissions/{role}` troca o
conjunto inteiro de um papel. As duas exigem `settings.manage-team`.

- **O owner não é editável.** O PUT dele responde 403. Isso garante que a clínica sempre tem
  alguém com a matriz inteira: o admin pode tirar de si mesmo o `settings.manage-team` sem trancar
  ninguém para fora.
- **A ordem das respostas é deliberada.** O `{role}` tem `whereIn` com os valores de `ClinicRole`,
  então papel fora dos quatro, inclusive `client`, não casa com a rota e responde 404 antes da
  autenticação. O 403 do owner sai no Service, depois do FormRequest: owner com corpo inválido
  responde 422.
- **Quem edita só mexe no que tem.** Conceder ao papel uma permissão que o editor não tem responde
  `422` em `details.permissions.N`, na posição do item; revogar do papel uma permissão que o editor
  não tem responde `422` em `details.permissions`. Manter no papel o que o editor não tem é
  permitido, então reenviar o conjunto atual sempre passa. Com `422`, nada é gravado nem vai para a
  trilha. A regra é do `PermissionMatrixService` e pergunta `$actor->can()`; o owner tem a matriz
  inteira e não é afetado. Sem ela, um admin a quem a clínica tirou uma permissão a devolveria a si
  mesmo concedendo-a ao próprio papel.
- **Vale na próxima requisição.** O cache do Spatie tem chave global. O `RoleRepository` o limpa
  com `DB::afterCommit`, tanto na troca de conjunto quanto no provisionamento: limpar dentro da
  transação deixaria outra requisição recarregar o cache com o estado anterior ao commit.

## Permissão e plano

A permissão diz o que o papel pode; o plano da clínica diz se o módulo existe para ela. Quatro
permissões são de módulo pago (`PermissionName::planModule()`): `financial.view-reports` e
`financial.view-own-commissions` (módulo `financial`), `analytics.view` (`predictive_analytics`) e
`patients.view-own-portal` (`client_portal`). Com a chave `billing.enforce_modules` ligada, a clínica
sem o módulo não usa a permissão, qualquer que seja o papel:

- **Na rota**, o `plan.module:<módulo>` roda antes do `permission:` e responde
  `403 PLAN_UPGRADE_REQUIRED`, com `module` e `required_plan`. O `RouteAuthorizationArchitectureTest`
  reprova rota com permissão de módulo pago, ou rota autenticada do portal, sem ele. Rota de equipe
  que só existe com o módulo, mas usa permissão comum, declara o `plan.module:` na própria rota: é o
  caso da fila de pedidos de vínculo do portal (`/portal-link-requests`, `patients.edit`), que fica
  atrás do `plan.module:client_portal`.
- **No código**, o `User::hasPermissionTo` nega a permissão de módulo fora do plano, então
  `$user->can()` também a nega.
- **No `/me`**, `data.permissions` vem sem ela.
- **Na matriz**, o GET traz `available` e `required_plan` por módulo, e o PUT recusa com `422` em
  `details.permissions.N` a permissão nova de módulo fora do plano. A que o papel já tinha fica gravada
  mesmo quando o PUT a omite: o downgrade não destrói a matriz, e a permissão volta a valer no
  instante do upgrade.

Os planos, a chave e o resto do gate de módulo estão no
[documento 19](19-assinatura-e-cobranca.md), "Planos e módulos".

## A trilha de permissões

As mudanças de permissão e de papel vão para o `activity_log` com `log_name = permissions`
(`ActivityLogName::Permissions`), gravadas pelo `PermissionAuditRepository` dentro da mesma
transação da mudança, com o ator como causer. As descrições são o enum `PermissionActivity`:

| `description` | Subject | `properties` | Quando |
|---|---|---|---|
| `role.permission_granted` / `role.permission_revoked` | a `Clinic` | `role`, `permission`, `old`, `new` (booleanos) | uma entrada por permissão que mudou num PUT da matriz |
| `user.role_assigned` | o `User` | `old` (nulo), `new` | criação de usuário pela gestão de usuários ou pelo cadastro de profissional |
| `user.role_changed` | o `User` | `old`, `new` | edição de usuário em que o papel mudou de fato |

O subject da matriz é a clínica, e não o papel, porque `activity_log.subject_id` é uuid e
`roles.id` é inteiro; o papel vai em `properties.role`. Ficam fora da trilha o `client` atribuído
no cadastro do portal e o `owner` atribuído no provisionamento, que não são decisão de permissão da
equipe. A trilha não carrega PII: só nomes de papel e de permissão.

## Interação com testes

Como o vínculo role↔usuário carrega o team ID, atribuir uma role em teste exige definir o team
**antes**:

```php
app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);
$user->assignRole('admin');
```

Com o team definido, `assignRole('admin')` resolve o `admin` daquela clínica. Sem isso a role é
gravada com team errado/nulo e o teste falha com 403 difícil de diagnosticar. A `ClinicFactory`
provisiona os quatro papéis ao criar a clínica; clínica criada por outro caminho precisa de
`provisionClinicRoles`. O `RolesAndPermissionsSeeder` roda no `setUp` base (`tests/TestCase.php`)
para todo teste que declara trait de banco, e cria o catálogo e o `client`. Teste que não declara
trait de banco não é semeado; se precisar de papel, declare o trait.

## A cadeia completa de um request autenticado

```
Bearer token
  → auth:api (Passport valida e resolve o usuário)         [documento 3]
  → SetPermissionTeamId (define o team = clinic_id)         [este documento]
  → onboarding.completed (clínica com o cadastro concluído)  [documento 8]
  → clinic.readable / clinic.writable (régua de acesso)      [documentos 18 e 19]
  → plan.module: (módulo pago do plano, quando a rota é de um) [documento 19]
  → permission: middleware (corte por permissão)
  → HasTenantScope filtra as queries por clinic_id          [documento 2]
  → Policy (regra fina por recurso, quando aplicável)
```

Os três portões de clínica (`onboarding.completed`, `clinic.readable`/`clinic.writable` e
`plan.module:`) falham fechado como o `HasTenantScope`: usuário autenticado sem `clinic_id` recebe
`403 FORBIDDEN` no próprio portão (`App\Http\Middleware\Concerns\ResolvesUserClinic`), em vez de
atravessá-lo por não haver clínica a conferir. Requisição sem usuário segue como antes.

Autenticação diz **quem é**; o team diz **em qual clínica**; a permissão e a Policy dizem **o que pode**;
o tenant scope garante **sobre quais dados**.
