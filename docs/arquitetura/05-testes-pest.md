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

O `RolesAndPermissionsSeeder` roda no `setUp` base (`tests/TestCase.php`), então as roles existem
em todos os testes. Mas atribuir uma role a um usuário de teste exige definir o team antes
(documento 4):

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
composer test                              # suíte completa
sail test tests/Feature/User/UserTest.php  # arquivo específico
sail test --filter "nome do teste"         # teste isolado
```

Tudo roda dentro do Sail (`sail up -d` antes). A cobertura é medida com
`php artisan test --coverage` — meta geral ≥ 75%, com ≥ 90% nos módulos de agendamento e
financeiro (LUX-87/LUX-108/LUX-110).
