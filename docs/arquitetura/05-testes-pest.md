# 5. Estratégia de testes (Pest)

## O papel dos testes na arquitetura

O projeto usa **Pest 3** com testes de Feature como mecanismo principal: eles exercitam a pilha
inteira (rota → middleware → FormRequest → Service → Repository → banco) através da camada HTTP,
que é o contrato real da API. Testes unitários (`tests/Unit/`) complementam onde há lógica pura
que vale isolar (cálculos, regras de Service com repositório mockado via interface — ver
documento 1).

Estrutura: `tests/Feature/` organizado por domínio (`Auth/`, `Financial/`, `Portal/`,
`Resource/`, `User/`), espelhando `app/Services/`.

## As decisões de infraestrutura de teste

### Banco real com `RefreshDatabase`

Testes de Feature usam `RefreshDatabase`: cada teste roda dentro de uma transação revertida ao
final — banco limpo e isolado sem custo de recriação. O banco é o PostgreSQL do Sail, não SQLite:
comportamentos como `FOR UPDATE` (documento 6) e tipos do Postgres não têm equivalente fiel no
SQLite, e testar contra um banco diferente do de produção valida o sistema errado.

O usuário do banco de teste é **superusuário** do Postgres: o Sail e o CI o criam como
`POSTGRES_USER` da imagem (`sail`). Há teste que depende disso. O
`EvaluationUnitsWithoutPlannerStatisticsTest` apaga as estatísticas do planner (`pg_statistic`,
`pg_class`) dentro da transação; com um usuário comum, ele falha por permissão negada, não por
desempenho (ver documento 16, "Por que o desfecho não depende das estatísticas do planner").

### Autenticação com `Passport::actingAs`

```php
Passport::actingAs($user);
$this->getJson('/api/v1/rooms')->assertOk();
```

`actingAs` injeta o usuário direto no guard `api`, sem emitir token real — não há razão para
exercitar o fluxo OAuth inteiro em cada teste (ele tem seus próprios testes em
`tests/Feature/Auth/`). É esse usuário que o `HasTenantScope` e o `SetPermissionTeamId` enxergam.

### Nenhuma chamada HTTP real

O `TestCase` liga o `Http::preventStrayRequests()` para a suíte inteira: requisição pelo cliente HTTP
da Laravel sem fake correspondente lança exceção em vez de sair para a rede. Teste que chama o cliente
HTTP da Laravel (serviço de ML, gateway de pagamento) precisa do `Http::fake()` da URL; o e-mail e a
resolução de MX têm dublê próprio.

### Roles exigem o contexto de team

O `RolesAndPermissionsSeeder` roda **uma vez por processo**, no `migrate:fresh` que o primeiro teste
com banco dispara: o `TestCase` declara `$seeder = RolesAndPermissionsSeeder::class`, e o
`RefreshDatabase` passa o seeder ao `migrate:fresh`. O catálogo fica gravado fora da transação de cada
teste, e o rollback do `RefreshDatabase` o devolve intacto ao teste seguinte. Ele cria o catálogo de
permissões e o papel global `client`. Os papéis de equipe (`owner`, `admin`, `professional`,
`receptionist`) são da clínica e nascem com ela: o `afterCreating` da `ClinicFactory` chama
`RoleRepository::provisionClinicRoles` (documento 4), que nos testes vai pelo lote descrito em
"Papéis da clínica em lote", abaixo.

Antes, quem limpava o cache de permissões a cada teste era o próprio seeder. Agora o `setUp` base
(`tests/TestCase.php`) chama `forgetCachedPermissions()` a cada teste que declara trait de banco
(`RefreshDatabase`, `DatabaseTruncation`, `DatabaseMigrations` ou `DatabaseTransactions`). Hoje isso não
muda nada: o store de cache dos testes é o `array`, que nasce vazio com cada aplicação. É proteção para o
caso de o store dos testes deixar de ser por aplicação. O team do Spatie é
do `PermissionRegistrar` de cada aplicação, que nasce de novo a cada teste: o `setPermissionsTeamId` de
um teste não chega ao seguinte.

Teste que altera o catálogo (apaga uma permissão, muda um papel) conta com o rollback. Se o teste roda
fora de transação, o rollback não existe e a limpeza é a do `TruncatesDatabase`, abaixo.

Teste sem trait nenhuma não é semeado nem ganha banco próprio no `--parallel`. Se ele criar clínica pela
factory, o resultado depende de qual teste rodou antes no mesmo processo: sem o catálogo, falha no
`Clinic::factory()->create()` com `PermissionDoesNotExist` ("There is no permission named
`appointments.view-all` for guard `api`"); com ele, cria a clínica. Nos dois casos, sem transação, deixa
dado gravado no banco de teste. Se precisar dos papéis, declare o trait.

A lista de traits em `TestCase::DATABASE_TRAITS` não é escolha nossa: ela espelha
`Illuminate\Testing\Concerns\TestDatabases`, a mesma definição que o `artisan test` usa para decidir
quem recebe `testing_test_{token}`. Num upgrade da Laravel que acrescente um trait de banco, a lista
precisa acompanhar.

Nos testes que têm banco, atribuir uma role ainda exige definir o team antes (documento 4):

```php
app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);
$user->assignRole('admin');
```

### Testes fora de transação: `TruncatesDatabase`

Teste de concorrência precisa de dado commitado e de uma segunda conexão real, então não pode usar o
`RefreshDatabase`. Ele declara `uses(TruncatesDatabase::class)` (`tests/Support/TruncatesDatabase.php`),
não o `DatabaseTruncation` puro. O trait usa o `DatabaseTruncation` e devolve o banco à semente **na
entrada e na saída** do teste:

1. desfaz a transação que o teste tenha deixado aberta (só na saída);
2. trunca, num `TRUNCATE ... RESTART IDENTITY CASCADE` só, as tabelas que têm alguma linha;
3. roda o seeder de novo e limpa o cache de permissões.

A saída é o que importa: o próximo teste do processo pode ser de `RefreshDatabase`, que não semeia e
conta com o catálogo intacto. O `DatabaseTruncation` puro trunca só na entrada e deixaria o dado do
teste, ou o banco sem catálogo, para o seguinte. Por isso o teste não precisa de `afterEach` que trunque.
O `tests/Feature/Harness/TruncationCleanupTest.php` prova a limpeza.

### Config e rotas em cache

O `TestCase` usa os traits `WithCachedConfig` e `WithCachedRoutes` da Laravel 12: o primeiro teste do
processo carrega a config e compila as rotas, e os seguintes reaproveitam o resultado em vez de ler
`config/` e `routes/` de novo.

- `config([...])` dentro do teste vale só para aquele teste, como antes: a mudança vai para o
  repositório da aplicação do teste, não para a cópia em cache.
- Teste que precisa ler um arquivo de config sob outra variável de ambiente faz o `require` do arquivo
  (os de `tests/Unit/Config/` já fazem assim). Mudar o env e esperar que a aplicação seguinte releia o
  `config/` não funciona com o cache.
- Rota registrada em tempo de execução (`Route::get(...)` no `beforeEach`, como no `TrustedProxyTest`)
  continua sendo encontrada: a coleção compilada recorre às rotas dinâmicas.

### Papéis da clínica em lote

O `TestCase` liga o `RoleRepositoryInterface` ao `Tests\Support\BatchRoleRepository`, que grava os quatro
papéis da clínica nova num insert só e as permissões deles em outro, no lugar do `firstOrCreate` e do
`syncPermissions` por papel. O resto do repositório é o de produção, herdado.

- Clínica que já tem papel, ou catálogo que não cobre os defaults, vai pelo caminho real, com o mesmo
  erro de produção (`PermissionDoesNotExist`).
- O cache de permissões é limpo na hora e de novo depois do commit, como no caminho real.
- O `ClinicProvisioningService` recebe sempre o `RoleRepository` real, por binding contextual: os testes
  do provisionamento (`ClinicProvisioningTest`, comando `clinic:provision`, cadastro público) exercitam o
  código de produção.
- Teste que verifica os papéis que a clínica da factory recebe chama `$this->useRealRoleProvisioning()`
  no `beforeEach`, como o `ClinicRolesTest` e o `PermissionDrivenDecisionsTest`.
- O `tests/Feature/Harness/BatchRoleProvisioningParityTest.php` compara, papel a papel, o lote com o
  caminho real, e cobre os dois desvios para o caminho real.

### Desligar os atalhos: `TEST_SHORTCUTS_OFF`

Os quatro atalhos podem ser desligados pela variável `TEST_SHORTCUTS_OFF`, uma lista separada por vírgula
(`tests/Support/TestShortcuts.php`):

| Valor | Volta a |
|---|---|
| `seed` | semear o catálogo no `setUp` de cada teste com banco |
| `boot` | carregar config e rotas a cada teste |
| `truncation` | truncar tabela por tabela, como o `DatabaseTruncation` puro |
| `roles` | provisionar os papéis da clínica da factory pelo caminho real |
| `all` | os quatro de uma vez |

Serve para separar um defeito do atalho de um defeito do código: se o teste passa com a chave e cai sem
ela, o problema está no atalho.

O `sail test` não repassa variável de ambiente ao container, e `TEST_SHORTCUTS_OFF=all sail test` roda
com os atalhos ligados. A variável vai pelo `-e` do `sail exec`, com `-u sail`:

```bash
sail exec -u sail -e TEST_SHORTCUTS_OFF=all laravel.test php artisan test --parallel
```

Sem o `-u sail`, o `sail exec` roda como root e deixa arquivos de root em
`storage/framework/testing/disks/` e em `/tmp/__laravel_test_cache_directory`, que quebram a rodada
seguinte feita como `sail`.

## O que um teste de feature do projeto cobre

Para cada endpoint relevante, os casos se dividem em três grupos:

- **Caminho feliz** — a operação funciona e a resposta segue o formato `{"data": ...}` com o
  status correto (`assertCreated`, `assertOk`...).
- **Falhas esperadas** — validação (`assertUnprocessable` + `VALIDATION_ERROR`), autorização
  (`assertForbidden` para papel sem permissão), conflito (`RESOURCE_CONFLICT`, 409).
- **Invariantes do sistema** — em especial o **cross-tenant**: usuário da clínica A não vê nem
  acessa registros da clínica B (listagem vazia + 404 no acesso direto por id). Este caso é
  obrigatório em qualquer endpoint que toque dados de negócio.

O 401 sem token não se repete endpoint a endpoint.
`tests/Feature/Authorization/UnauthenticatedRouteTableTest.php` percorre o router e chama sem token toda
rota com `auth:api` ou `throttle:authenticated`, exigindo 401 com o envelope `UNAUTHENTICATED` exato;
rota nova entra sozinha. Ficam fora da tabela, por não terem esses middlewares, a rota pública, o
webhook, a URL assinada e as rotas de `/api/internal`, que autenticam por token de serviço
(`feature-store.token`) e não por Passport. No arquivo do endpoint fica só o 401 que a tabela não cobre:
credencial inválida, conta travada, refresh token inválido, reusado ou revogado, token revogado
reapresentado (logout repetido, sessão derrubada por troca ou redefinição de senha e por troca de
e-mail), assinatura inválida de webhook e token de serviço ausente, errado ou sem segredo configurado nas
rotas internas, que é o único teste de autenticação do canal do ML. O 401 que o serviço de ML devolve ao
backend é resposta de `Http::fake`, não do endpoint, e não entra nessa conta.

Convenções de escrita: um comportamento por teste; assertions específicas (`assertForbidden()`
em vez de `assertStatus(403)`); factories com states para montar cenários; datasets do Pest para
regras de validação repetitivas.

## Testes sensíveis a tempo

Qualquer comportamento que dependa da data corrente usa relógio congelado
(`Carbon::setTestNow()`, `travelTo()`, `freezeTime()`). Sem isso o teste passa hoje e falha no
último dia do mês — aritmética como `addMonth()`/`endOfMonth()` é o caso clássico. Teste que
depende do relógio real é considerado defeito, não detalhe.

## Comandos

```bash
sail test                                  # suíte completa
sail test tests/Feature/User/UserTest.php  # arquivo específico
sail test --filter "nome do teste"         # teste isolado
```

Tudo roda dentro do Sail (`sail up -d` antes).

A cobertura exige o Xdebug em modo de cobertura, e a imagem sobe com ele desligado
(`docker-compose.yml` define `XDEBUG_MODE: '${SAIL_XDEBUG_MODE:-off}'`). Rodar `sail test --coverage`
direto não funciona: o Pest escolhe o Xdebug como driver, encontra ele desligado, avisa
`Unable to get coverage using Xdebug` e não imprime tabela nenhuma. O caminho que funciona liga o
modo só para aquela execução:

```bash
sail exec -u sail -e XDEBUG_MODE=coverage laravel.test php artisan test --coverage
```

O `-u sail` evita que a rodada saia como root (ver "Desligar os atalhos" acima).

O número local sai pelo Xdebug, enquanto a CI mede pelo pcov (`.github/workflows/ci.yml`) e é ela
quem aplica o piso. Os dois drivers dão line coverage equivalente, então divergência de décimos
entre o local e a CI é esperada.

Meta geral ≥ 80%, com ≥ 90% nos módulos de agendamento e
financeiro (LUX-87/LUX-108/LUX-110).

Na CI, a suíte roda numa fatia só (eram quatro até o `08e10a5`), e a cobertura sai num clover só. Os três pisos
saem dele: 80% no projeto inteiro e 90% nos arquivos do `<source>` de `phpunit.appointment.xml` e de
`phpunit.financial.xml`, medidos com a suíte inteira. O desenho, os tempos medidos e o perfil do custo
por teste estão no [documento 17](17-ci-testes.md).
