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

### Autenticação com `Passport::actingAs`

```php
Passport::actingAs($user);
$this->getJson('/api/v1/rooms')->assertOk();
```

`actingAs` injeta o usuário direto no guard `api`, sem emitir token real — não há razão para
exercitar o fluxo OAuth inteiro em cada teste (ele tem seus próprios testes em
`tests/Feature/Auth/`). É esse usuário que o `HasTenantScope` e o `SetPermissionTeamId` enxergam.

### Roles exigem o contexto de team

O `RolesAndPermissionsSeeder` roda no `setUp` base (`tests/TestCase.php`) para os testes que
declaram trait de banco — `RefreshDatabase`, `DatabaseTruncation`, `DatabaseMigrations` ou
`DatabaseTransactions` —, que são os que recebem banco próprio por processo no `--parallel`. Ele
cria o catálogo de permissões e o papel global `client`. Os papéis de equipe (`owner`, `admin`,
`professional`, `receptionist`) são da clínica e nascem com ela: o `afterCreating` da
`ClinicFactory` chama `RoleRepository::provisionClinicRoles` (documento 4).

Teste sem trait nenhuma não é semeado. Se ele criar clínica pela factory, falha já no
`Clinic::factory()->create()`, com `PermissionDoesNotExist` ("There is no permission named
`appointments.view-all` for guard `api`"), porque o provisionamento não acha o catálogo — e, sem
transação, deixa a clínica gravada no banco de teste. Se precisar dos papéis, declare o trait.

A lista de traits em `TestCase::DATABASE_TRAITS` não é escolha nossa: ela espelha
`Illuminate\Testing\Concerns\TestDatabases`, a mesma definição que o `artisan test` usa para decidir
quem recebe `testing_test_{token}`. Num upgrade da Laravel que acrescente um trait de banco, a lista
precisa acompanhar — o sintoma de esquecer é o teste novo cair com o `PermissionDoesNotExist` acima.

Nos testes que têm banco, atribuir uma role ainda exige definir o team antes (documento 4):

```php
app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);
$user->assignRole('admin');
```

## O que um teste de feature do projeto cobre

Para cada endpoint relevante, os casos se dividem em três grupos:

- **Caminho feliz** — a operação funciona e a resposta segue o formato `{"data": ...}` com o
  status correto (`assertCreated`, `assertOk`...).
- **Falhas esperadas** — validação (`assertUnprocessable` + `VALIDATION_ERROR`), autorização
  (`assertForbidden` para papel sem permissão), autenticação (401 sem token), conflito
  (`RESOURCE_CONFLICT`, 409).
- **Invariantes do sistema** — em especial o **cross-tenant**: usuário da clínica A não vê nem
  acessa registros da clínica B (listagem vazia + 404 no acesso direto por id). Este caso é
  obrigatório em qualquer endpoint que toque dados de negócio.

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
sail exec -e XDEBUG_MODE=coverage laravel.test php artisan test --coverage
```

O número local sai pelo Xdebug, enquanto a CI mede pelo pcov (`.github/workflows/ci.yml`) e é ela
quem aplica o piso. Os dois drivers dão line coverage equivalente, então divergência de décimos
entre o local e a CI é esperada.

Meta geral ≥ 75%, com ≥ 90% nos módulos de agendamento e
financeiro (LUX-87/LUX-108/LUX-110).

Na CI, a suíte roda em quatro fatias paralelas cuja cobertura é juntada num clover só. Os três pisos
saem dele: 75% no projeto inteiro e 90% nos arquivos do `<source>` de `phpunit.appointment.xml` e de
`phpunit.financial.xml`, medidos com a suíte inteira. O desenho, os tempos medidos e o perfil do custo
por teste estão no [documento 17](17-ci-testes.md).
