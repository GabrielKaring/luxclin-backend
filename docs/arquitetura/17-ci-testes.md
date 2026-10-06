# Estágio de testes do CI: fatias, recortes e testes afetados

O estágio de testes do `.github/workflows/ci.yml` era um job só, `Tests + Coverage`, que rodava a suíte
inteira com cobertura e depois os dois recortes de 90%, tudo em série. Num push na `develop` com esse
desenho, o job levou **22m10s**. Hoje a suíte roda em quatro fatias paralelas, os recortes rodam ao
lado delas e o `Tests + Coverage` virou um agregador: o mesmo trabalho termina em **cerca de 5m20s**,
com os mesmos pisos.

Este documento explica o grafo de jobs, o motivo de cada peça, como rodar os scripts localmente, os
números medidos e o que pesa em cada teste.

## Onde vive

| Arquivo | Papel |
|---|---|
| `.github/workflows/ci.yml` | Jobs `test-plan`, `test-shard`, `test` (`Tests + Coverage`), `coverage-appointment`, `coverage-financial`, `affected-tests` e `sonarcloud` |
| `.github/actions/setup-backend/action.yml` | Preparo comum dos jobs com banco: ajuste do Postgres, PHP com pcov, dependências, `.env`, migrations e chaves do Passport |
| `scripts/ci/shard.php` | Plano de fatias, configuração de cada fatia e pesos tirados do log TeamCity |
| `scripts/ci/coverage.php` | Piso de cobertura sobre o clover juntado |
| `scripts/ci/affected.php` | Mapa de testes afetados e seleção a partir dos arquivos alterados |
| `scripts/ci/src/` | As classes dos três scripts, no namespace `Ci\` (PSR-4 em `autoload-dev` do `composer.json`) |
| `phpunit.xml`, `phpunit.appointment.xml`, `phpunit.financial.xml` | Suíte inteira e os dois recortes |
| `tests/Unit/Ci/` | Testes dos scripts |
| `tests/Unit/Config/CiWorkflowTest.php` | Trava a forma do workflow: `needs`, `if`, nomes e passos |

`phpunit.shard.xml`, `phpunit.affected.xml` e o diretório `coverage/` são gerados no CI e estão no
`.gitignore`.

## O grafo de jobs

O diagrama está em [00-diagramas.md, seção 3.3](00-diagramas.md#33-ci--backend).

| Job | Nome no GitHub | Depende de | Por que existe |
|---|---|---|---|
| `test-plan` | `Tests: plan` | nada | Calcula a repartição uma vez, para as quatro fatias receberem o mesmo plano |
| `test-shard` | `Tests: shard N/4` | `test-plan` | Roda um quarto da suíte com cobertura em formato PHP (`.cov`) |
| `coverage-appointment` | `Coverage: Appointment ≥90%` | nada | Piso de 90% no agendamento, onde um bug vira overbooking |
| `coverage-financial` | `Coverage: Financial ≥90%` | nada | Piso de 90% no financeiro, onde um bug vira comissão errada |
| `test` | `Tests + Coverage` | fatias e recortes | Agregador: exige sucesso de todos, junta a cobertura e aplica o piso de 75% |
| `affected-tests` | `Affected tests` | nada | Só em PR. Roda só os testes ligados aos arquivos alterados, para acusar falha antes das fatias terminarem |
| `sonarcloud` | `SonarCloud Analysis` | `test` | Só em PR. Lê o `coverage.xml` juntado |

Os recortes seguem com `./vendor/bin/pest --configuration=phpunit.<modulo>.xml --coverage --min=90`. O
binário do Pest é chamado direto porque o `artisan test` descarta o `--coverage` quando recebe uma
configuração.

### O nome `Tests + Coverage` é check obrigatório

A proteção da `develop` e da `main` exige `Tests + Coverage` pelo nome. Renomear o job travaria todo
merge à espera de um check que ninguém mais reporta, então o nome ficou com o agregador. `Tests: plan`,
`Tests: shard N/4`, os dois `Coverage:` e o `Affected tests` **não** são obrigatórios: quem garante que
eles passaram é o agregador.

### O agregador e o job pulado

O `test` declara `needs: [test-shard, coverage-appointment, coverage-financial]` e
`if: always() && github.event.pull_request.draft != true`. O primeiro passo lê o `toJSON(needs)` e falha
se algum resultado for diferente de `success`.

As duas metades são necessárias:

- **Sem o `always()`**, uma fatia vermelha faz o GitHub pular o `test`. Job pulado conta como aprovado
  na proteção de branch, e o merge ficaria liberado com teste quebrado.
- **Sem a checagem de `needs.*.result`**, o `always()` faria o agregador rodar e passar mesmo com um
  recorte em `failure` ou `cancelled`. É essa checagem que mantém obrigatórios os pisos de 90%, que
  vivem em jobs que não são checks obrigatórios.

## As fatias

### Repartição por peso (LPT)

`scripts/ci/shard.php plan` ordena os arquivos de teste do mais pesado para o mais leve e entrega cada
um à fatia mais leve até ali (`Ci\Sharding\ShardPlanner`). O empate é desfeito pelo caminho e pela fatia
de menor número, então os mesmos pesos sempre dão o mesmo plano.

O peso vem de `coverage/test-weights.json`, restaurado do cache `test-weights-*`. Arquivo sem medição,
como um teste novo, pesa a contagem estimada de testes vezes a média de segundos por teste dos medidos
(`Ci\Sharding\TestWeights::forFiles`). Sem arquivo de pesos, o peso é a própria contagem, que o
`Ci\Sharding\TestCountEstimator` tira das declarações `it(`, `test(` e `function test*(`, sem expandir
datasets.

O número 4 aparece em dois lugares que andam juntos: o `--shards=4` do `Plan shards` e a matriz
`shard: [1, 2, 3, 4]` do `test-shard`.

### Pesos do log TeamCity, não do JUnit

Os pesos saem do `--log-teamcity` que cada fatia grava. O JUnit seria o caminho natural, mas com
`--parallel` o paratest junta os XML dos processos, e o nome de suíte que o Pest gera para dataset sai
cortado no meio de um caractere acentuado. O merge morre com `Input is not proper UTF-8`, e a fatia
falha.

O log TeamCity é texto por linha e não passa por esse merge. O paratest intercala os processos num log
só, e o `Ci\Sharding\TeamCityLog` atribui cada duração ao arquivo do último teste iniciado no mesmo
`flowId`.

### `phpunit.shard.xml`

O paratest aceita um caminho só na linha de comando, então não dá para passar a lista de arquivos da
fatia. `scripts/ci/shard.php config` grava uma cópia do `phpunit.xml` com uma `<testsuite>` que lista os
arquivos da fatia (`Ci\Sharding\ShardConfigWriter`). A cópia precisa ficar no mesmo diretório da
configuração base para os caminhos relativos continuarem valendo; o script recusa outro diretório.

A fatia roda:

```bash
./vendor/bin/pest --parallel --processes=2 --configuration=phpunit.shard.xml \
  --coverage-php=coverage/shard-N.cov --log-teamcity=coverage/shard-N.teamcity
```

## A cobertura juntada

O `Tests + Coverage` baixa os quatro `.cov` e roda
`phpcov merge --clover coverage.xml coverage` (`phpunit/phpcov` em `require-dev`). O piso de 75% é
aplicado por `scripts/ci/coverage.php check coverage.xml --min=75`, que lê `statements` e
`coveredstatements` das métricas de projeto do clover, a mesma conta de linhas que o `--min` do Pest
faz. Juntar as quatro fatias deu, localmente, a mesma porcentagem da rodada única com
`pest --parallel --coverage`.

O `coverage.xml` sobe como artefato `coverage-report`, que o Sonar baixa.

## Testes afetados

O `Affected tests` é retorno rápido, não substituto: a suíte em fatias continua rodando no mesmo PR, com
todos os pisos.

**O mapa.** No push da `develop`, o agregador roda
`scripts/ci/affected.php map --output=coverage/affected-map.json coverage/shard-*.cov`. Os `.cov` guardam,
por linha de `app/`, os testes que a executaram. O `Ci\Affected\TestMap` reduz isso a um JSON
`arquivo de app/ → arquivos de teste`, salvo no cache `affected-map-<sha>`.

**A seleção.** No PR, o job lista os alterados com `git diff --name-only --no-renames HEAD^1 HEAD`. O
`HEAD` do checkout de PR é o merge commit e o `HEAD^1` é a base com que ele foi montado, por isso o
checkout usa `fetch-depth: 0`. O `--no-renames` lista o caminho antigo do arquivo renomeado, que é o
que o mapa conhece. Entram os testes alterados e os testes mapeados para os arquivos de `app/`
alterados (`Ci\Affected\TestSelector`), e a lista vira o `phpunit.affected.xml`, rodado com
`--parallel` e sem cobertura.

**O fallback.** O job sai verde com um `::notice::` e não roda nada quando:

- não há mapa no cache;
- o PR toca um caminho que alcança a suíte inteira sem passar por linha coberta: `config/*`,
  `database/*`, `routes/*`, `bootstrap/*`, `lang/*`, `composer.*`, `.env.example`, `phpunit*.xml`,
  `tests/TestCase.php`, `tests/Pest.php` ou `tests/Support/*`;
- nenhum teste ficou ligado aos alterados, como num PR só de documentação.

Arquivo `.php` alterado que o mapa não conhece aparece num `::notice::Fora do mapa de testes`.

## Concorrência e Postgres

**`concurrency`.** O grupo é `${{ github.workflow }}-${{ github.event.pull_request.number || github.run_id }}`,
com `cancel-in-progress` só quando o evento é `pull_request`. Um push novo no mesmo PR cancela a rodada
anterior, que já não vale nada. No push da `develop` e da `main` o grupo é o `run_id`, único por
rodada, então nada é cancelado: é dali que saem os pesos e o mapa.

**Postgres.** O `services:` do Actions não aceita argumentos de comando para o container, então o
`setup-backend` ajusta o servidor depois de ele subir, com `ALTER SYSTEM SET` e `pg_reload_conf()`:
`fsync = off`, `synchronous_commit = off` e `full_page_writes = off`. O banco é descartado no fim do job,
então durabilidade em queda de energia não tem valor ali.

## O que a `develop` precisa ter rodado

Pesos e mapa só nascem no **push na `develop`** com este workflow: os passos `Build test weights`,
`Save test weights`, `Build affected test map` e `Save affected test map` têm
`if: github.event_name == 'push' && github.ref == 'refs/heads/develop'`. Até o primeiro push assim:

- o `Tests: plan` loga `Sem arquivo de pesos` e reparte pela contagem;
- o `Affected tests` cai no fallback `sem mapa de testes`.

Os dois caches são lidos por prefixo (`restore-keys: test-weights-` e `affected-map-`), então o PR pega
a entrada mais recente que o escopo de cache dele enxerga. Pela regra de escopo do `actions/cache`, o
PR lê o cache da própria branch, da branch base e da branch padrão do repositório, que é a `main`. PR
contra a `develop` lê os pesos e o mapa dela. PR contra a `main` não enxerga o cache da `develop` e roda
com contagem e fallback.

## Rodar localmente

Os scripts rodam no container do Sail. Os caminhos de saída são relativos à raiz do repositório.

```bash
# pesos a partir de um log TeamCity (de uma rodada local ou de um artefato test-shard-N baixado do CI)
sail test --log-teamcity coverage/local.teamcity
sail php scripts/ci/shard.php weights --output=coverage/test-weights.json coverage/local.teamcity

# plano de 4 fatias, com e sem pesos, e a configuração da fatia 2
sail php scripts/ci/shard.php plan --shards=4 --weights=coverage/test-weights.json --output=coverage/shard-plan.json
sail php scripts/ci/shard.php plan --shards=4 --output=coverage/shard-plan.json
sail php scripts/ci/shard.php config --plan=coverage/shard-plan.json --shard=2 --output=phpunit.shard.xml
sail php vendor/bin/pest --configuration=phpunit.shard.xml

# piso sobre um clover
sail php scripts/ci/coverage.php check coverage.xml --min=75

# mapa a partir dos .cov das fatias, e seleção para os arquivos alterados contra a develop
sail php -d memory_limit=-1 scripts/ci/affected.php map --output=coverage/affected-map.json coverage/shard-*.cov
git diff --name-only --no-renames develop... > coverage/changed-files.txt
sail php scripts/ci/affected.php select --map=coverage/affected-map.json --changed=coverage/changed-files.txt --output=phpunit.affected.xml
sail php vendor/bin/pest --parallel --configuration=phpunit.affected.xml
```

Para a cobertura local, o container tem o pcov carregado e habilitado. O
`sail php vendor/bin/pest --coverage` usa o pcov e roda o recorte de agendamento em 115 s, contra 197 s
com o Xdebug em modo de cobertura. O `artisan test --coverage` escolhe o Xdebug e precisa do
`XDEBUG_MODE=coverage` descrito no [documento 5](05-testes-pest.md).

## Medições

### Antes: um job só

Run 37470171310, push na `develop` (commit e513d06), CI antigo:

| Passo do `Tests + Coverage` | Tempo |
|---|---|
| Preparo (containers, PHP, composer, migrations, Passport) | ~47 s |
| Suíte inteira com pcov e `--min=75` | 16m03s |
| Recorte de agendamento | 2m21s |
| Recorte financeiro | 2m48s |
| **Job inteiro** | **22m10s** |

Uma rodada verde anterior, a run 37026839099, tinha dado 12m48s de suíte, 1m54s e 2m01s nos recortes e
~50 s de preparo, cerca de 17,5 min no total.

### Depois: fatias e recortes em paralelo

Duas rodadas de PR, ainda **sem pesos e sem mapa**: o plano repartiu pela contagem e o
`Affected tests` caiu no fallback.

| Job | Run 37483553747 (commit 984b5ca) | Run 37493564887 (commit 519361e) |
|---|---|---|
| `Tests: plan` | 27 s | 16 s |
| `Tests: shard 1/4` | 3m39s | 3m30s |
| `Tests: shard 2/4` | 4m23s | 4m15s |
| `Tests: shard 3/4` | 3m44s | 2m58s |
| `Tests: shard 4/4` | 2m32s | 3m40s |
| `Coverage: Appointment ≥90%` | 2m39s | 3m02s |
| `Coverage: Financial ≥90%` | 2m42s | 2m20s |
| `Affected tests` (fallback) | 47 s | 45 s |
| `Tests + Coverage` (agregador) | 31 s | 26 s |
| `SonarCloud Analysis` | 1m20s | 1m23s |
| **Do disparo ao `Tests + Coverage` verde** | **5m34s** | **5m13s** |
| Do disparo ao Sonar | 6m58s | 6m39s |

O caminho crítico é plano → fatia mais lenta → agregador. Cada job com banco paga ~40 s de preparo
(23 a 33 s para subir o container do Postgres e 10 a 20 s do `setup-backend`), que antes era pago
uma vez.

**Tempo de máquina.** Somados plano, fatias, recortes, `Affected tests` e agregador, os jobs de teste
deram 21m24s e 21m12s, contra os 22m10s do job único. O preparo repetido é compensado pelo
`--parallel --processes=2` dentro de cada fatia: o passo de teste das quatro fatias somou 658 s na primeira rodada,
contra os 963 s da suíte em série. Como o GitHub cobra cada job arredondado para o minuto de cima, os
minutos cobrados sobem um pouco: cerca de 25 contra 23.

**Desequilíbrio.** Nas duas rodadas a fatia 2 foi a mais lenta, com 204 s no passo de teste, contra
103 s a 176 s das outras. É o efeito de repartir pela contagem, que não sabe que o custo por teste
varia de arquivo para arquivo. Com os pesos da `develop` a diferença deve cair: é uma estimativa feita
sobre um plano local, porque o cache de pesos ainda não existe (ver o perfil abaixo).

## Perfil do custo por teste

Medido no Sail (PHP 8.4, Postgres 17 com `fsync` ligado, 12 vCPU), suíte inteira em série e sem
cobertura: **4151 testes em 455 s, 110 ms por teste**. 3245 testes declaram trait de banco e 906 não.

As fases foram cronometradas pelos eventos do PHPUnit (`PreparationStarted` → `Prepared` é o `setUp`,
incluindo o `beforeEach` do Pest; dali até o `Finished` é o corpo mais o `tearDown`), com um bootstrap
alternativo passado em `--bootstrap`, sem alterar arquivo do repositório.

| Grupo | `setUp` | Corpo + `tearDown` |
|---|---|---|
| Com banco (3245) | 93,5 ms | 41,4 ms |
| Sem banco (906) | 12,6 ms | 4,3 ms |

**Dois terços do tempo estão no `setUp`.** Arquivos de teste vazios, com 200 repetições cada, isolam o
custo base de cada etapa pela diferença entre eles:

| Etapa | Custo | Como foi medido | Peso na suíte |
|---|---|---|---|
| Boot da aplicação | 10,6 ms por teste | Teste vazio sem trait de banco | ~44 s (10%) |
| `RefreshDatabase` (transação por teste) | 11,1 ms por teste com banco | Teste vazio no `TestCase` da Laravel, que não semeia (21,7 ms), menos o boot | ~36 s (8%) |
| `migrate:fresh` | 0,3 a 0,5 s, uma vez por processo | Microbenchmark fora do PHPUnit | desprezível |
| `RolesAndPermissionsSeeder` no `setUp` | 35,9 ms por teste com banco, 65 queries | Teste vazio no `Tests\TestCase` (57,6 ms) menos o anterior | ~117 s (26%) |
| `Clinic::factory()->create()` | 21,4 ms por clínica, 22 queries, 17 delas no `provisionClinicRoles` | `beforeEach` com uma clínica (79,0 ms) menos o teste vazio com banco | ~94 s (21%) |
| Fixtures restantes e corpo dos testes | — | O que sobra dos 455 s | ~164 s (36%) |

Os custos em ms vêm das diferenças entre os testes vazios. As contagens de queries e o `migrate:fresh`
vêm de um microbenchmark fora do PHPUnit, que mede a clínica mais barata (14,1 ms) por rodar num
processo já aquecido. Os 11,1 ms do `RefreshDatabase` incluem o `migrate:fresh` diluído em 200 testes,
cerca de 2 ms que na suíte inteira somem.

A suíte cria 4408 clínicas, 1,36 por teste com banco, contadas pelo `n_tup_ins` do Postgres durante a
rodada. O seeder rodou 3245 vezes, uma por teste com banco.

**Cobertura.** O recorte de agendamento (489 testes) levou 83 s sem cobertura, 115 s com pcov (+38%) e
197 s com Xdebug (+137%). O CI usa o pcov (`coverage: pcov` no `setup-backend`).

**CI contra local.** A suíte em série com pcov levou 963 s no runner, 232 ms por teste. A estimativa local
equivalente, 455 s × 1,38, dá 628 s, 151 ms por teste: o runner é cerca de 1,5× mais lento por teste.

## Melhorias sugeridas

Nenhuma delas foi aplicada. Os ganhos são estimativas a partir do perfil acima.

| Melhoria | Ganho estimado | Risco |
|---|---|---|
| Semear o catálogo de permissões uma vez por processo, depois do `migrate:fresh`, em vez de a cada `setUp` | Até ~26% do tempo em série. Uma medição anterior, que semeou uma vez só, deu −5% (341 → 325 s), e a diferença não foi explicada: medir num branch antes de contar com o número | `DatabaseTruncation` e `DatabaseMigrations` apagam o catálogo a cada teste e precisariam continuar semeando. Teste que altera permissão conta com o rollback para não vazar para o seguinte |
| Provisionar os papéis da clínica com menos queries: inserir `role_has_permissions` em lote em vez de um `syncPermissions` por papel | Até ~21% se o provisionamento ficasse de graça; metade disso é uma expectativa razoável | `RoleRepository::provisionClinicRoles` é código de produção, usado no provisionamento real. Gravar direto na tabela pivô pula eventos e a limpeza de cache do Spatie |
| Somar ao peso de cada arquivo um custo fixo por teste | A fatia mais lenta passa de cerca de 5% acima da média, que é o que os pesos de hoje dão, para perto de 0. Os pesos de hoje já tiram a fatia mais lenta de ~18% acima da média, que é o que a contagem dá | Baixo: muda só `Ci\Sharding\TestWeights`. A causa é que a duração do log TeamCity começa no `testPrepared`, depois do `setUp`, e o `setUp` é dois terços do custo |

## Limitações conhecidas

- **`resources/views` fica fora do mapa.** O `phpunit.xml` só declara `app/` em `<source>`, então
  mudança em view de e-mail ou PDF não liga a teste nenhum e acaba em `Fora do mapa` ou na seleção vazia.
  A suíte em fatias cobre.
- **`fetch-depth: 0` no `Affected tests`.** O `git diff HEAD^1 HEAD` precisa do pai do merge commit, que
  o checkout raso não traz. Nas rodadas medidas o checkout com histórico inteiro levou 1 a 2 s.
- **O mapa é da última `develop`.** Teste novo ou que passou a cobrir um arquivo depois disso só é pego
  pela suíte em fatias, que continua obrigatória. A seleção é um atalho para falhar cedo, nunca a prova
  de que o PR está verde.
