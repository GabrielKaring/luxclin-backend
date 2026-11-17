# CI do backend: lint, fatias de teste e pisos de cobertura

O `.github/workflows/ci.yml` roda quatro jobs: `Lint (Pint)`, a fatia de teste `Tests: shard 1/1`, o
agregador `Tests + Coverage` e, só em PR para a `main` que não venha da `develop`, o `SonarCloud Analysis`. Num
PR de hotfix para a `main` isso dá quatro checks, contra os doze do desenho anterior; no PR de release
(`develop` → `main`) e no PR para a `develop`, três.

**Uma fatia desde o `08e10a5` (out/2026).** O desenho nasceu com quatro fatias paralelas, e o mecanismo
(plano, `verify`, cobertura juntada) continua valendo para N. Para economizar a cota do Actions, o CI
passou a rodar uma fatia só, sem rodada no push da `develop` e sem CI no PR empilhado. As seções abaixo
descrevem o mecanismo para N fatias; o número em uso é 1.

O desenho anterior pagava trabalho repetido:

- os recortes de 90% rodavam de novo, com cobertura, testes que as fatias já tinham rodado;
- o `Affected tests` rodava outra vez um pedaço da suíte só para avisar mais cedo;
- o `Tests: plan` era um job inteiro para um cálculo determinístico;
- a spec da API tinha um job próprio, com o mesmo preparo de PHP do lint;
- o Pint rodava sem cache sobre a árvore inteira.

Hoje cada arquivo de teste roda uma vez por rodada, e os pisos de 80%, 90% no agendamento e 90% no
financeiro saem todos do mesmo clover juntado.

Este documento explica o grafo de jobs, o motivo de cada peça, como rodar os scripts localmente, os
números medidos e o que pesa em cada teste.

## Onde vive

| Arquivo | Papel |
|---|---|
| `.github/workflows/ci.yml` | Jobs `lint` (`Lint (Pint)`), `test-shard`, `test` (`Tests + Coverage`) e `sonarcloud` |
| `.github/actions/setup-backend/action.yml` | Preparo comum das fatias: PHP com pcov, dependências, `.env`, espera do Postgres que o job subiu, migrations e chaves do Passport |
| `scripts/ci/shard.php` | Plano de fatias, configuração de cada fatia, pesos tirados do log TeamCity, verificação de que cada arquivo rodou uma vez e o ranking dos arquivos mais lentos |
| `scripts/ci/coverage.php` | Piso de cobertura sobre o clover juntado, do projeto inteiro ou só dos arquivos do `<source>` de um phpunit xml |
| `scripts/ci/src/` | As classes dos dois scripts, no namespace `Ci\` (PSR-4 em `autoload-dev` do `composer.json`) |
| `phpunit.xml` | A suíte inteira |
| `phpunit.appointment.xml`, `phpunit.financial.xml` | O `<source>` de cada um define os arquivos medidos pelo piso de 90%. A `<testsuite>` deles serve para rodar o recorte localmente |
| `tests/Unit/Ci/` | Testes dos scripts |
| `tests/Unit/Config/CiWorkflowTest.php` | Trava a forma do workflow: `needs`, `if`, nomes e passos |

`phpunit.shard.xml`, `.pint.cache` e o diretório `coverage/` são gerados no CI e estão no `.gitignore`.

## O grafo de jobs

O diagrama está em [00-diagramas.md, seção 3.3](00-diagramas.md#33-ci--backend).

| Job | Nome no GitHub | Depende de | Por que existe |
|---|---|---|---|
| `lint` | `Lint (Pint)` | nada | Estilo pelo Pint e, no mesmo job, os dois gates da spec OpenAPI ([documento 14](14-documentacao-da-api.md)) |
| `test-shard` | `Tests: shard N/1` | nada | Monta o plano de fatias e roda a sua parte da suíte, com cobertura em formato PHP (`.cov`) e log TeamCity |
| `test` | `Tests + Coverage` | `test-shard` | Agregador: exige sucesso de todas as fatias, confere que cada arquivo rodou uma vez, junta a cobertura e aplica os três pisos |
| `sonarcloud` | `SonarCloud Analysis` | `test` | Só em PR para a `main` que não venha da `develop` (`github.base_ref == 'main' && github.head_ref != 'develop'`): roda no hotfix e pula no PR de release e no PR para a `develop`. Lê o `coverage.xml` juntado |

Todos os jobs ficam de fora em PR de rascunho (`github.event.pull_request.draft != true`); o
`ready_for_review` dispara a rodada que o rascunho pulou.

### O nome `Tests + Coverage` é check obrigatório

A proteção da `main` exige `Lint (Pint)`, `Tests + Coverage` e `SonarCloud Analysis` pelo nome; a da
`develop` exige só `Lint (Pint)` e `Tests + Coverage`, porque o Sonar não roda no PR para ela (mudança na
configuração do GitHub em 16/11/2026, junto com a condição do job). Um check obrigatório que o job não
reporta deixa o PR esperando para sempre; o job que reporta pulado conta como aprovado. É o caso do PR de
release (`develop` → `main`): desde 17/11/2026 o `SonarCloud Analysis` pula nele, pelo limite de 50 mil linhas da organização no plano gratuito do SonarCloud, e
a `main` continua exigindo o check, que o hotfix cumpre rodando a análise. Renomear um desses jobs travaria todo merge à espera de um check que ninguém mais
reporta. Por isso o nome `Tests + Coverage` ficou com o agregador, e a spec entrou no `Lint (Pint)`
sem renomeá-lo. As fatias **não** são obrigatórias: quem garante que elas passaram é o agregador.

### O agregador e o job pulado

O `test` declara `needs: [test-shard]` e `if: always() && github.event.pull_request.draft != true`. O
primeiro passo lê o `toJSON(needs)` e falha se algum resultado for diferente de `success`.

As duas metades são necessárias:

- **Sem o `always()`**, uma fatia vermelha faz o GitHub pular o `test`. Job pulado conta como aprovado
  na proteção de branch, e o merge ficaria liberado com teste quebrado.
- **Sem a checagem de `needs.*.result`**, o `always()` faria o agregador seguir com uma fatia em
  `failure` ou `cancelled`. A fatia que falha não sobe o artefato, e o `shard.php verify` adiante
  acabaria reprovando pela falta do log, mas por efeito colateral. A checagem reprova logo no primeiro
  passo e diz qual fatia não passou.

## O lint

O `Lint (Pint)` roda, em ordem:

1. `./vendor/bin/pint --test --parallel --cache-file=.pint.cache`;
2. `composer audit --no-dev --locked --ignore-severity=low --ignore-severity=medium`;
3. `.env`, `key:generate` e `scribe:generate` com sqlite em memória e `APP_LOCALE=pt_BR`;
4. o gate de deriva do `docs/api/openapi.yaml` e o `@redocly/cli@2.51.2 lint`;
5. o upload do artefato `api-docs`, com `if: always()`.

**Audit das dependências.** O passo 2 lê o `composer.lock` (`--locked`), não o `vendor/`, e olha só as
dependências de produção (`--no-dev`). Reprova o job em alerta high ou critical e, pelo padrão do
`composer audit`, também em alerta sem severidade declarada e em pacote abandonado; low e medium só
aparecem como ignorados na saída. Alerta sem versão corrigida, ou que só fecha com major novo, não é
silenciado no workflow: entra em `config.audit.ignore` do `composer.json`, com o motivo. É o RNF-32.

O audit e os passos da spec têm `if: ${{ !cancelled() && steps.install.outcome == 'success' }}` (e o gate e o
linter dependem do `scribe:generate`). Assim, um Pint vermelho não esconde a deriva da spec: o job
mostra os dois resultados na mesma rodada. O que a spec cobra e por que ela é gerada assim está no
[documento 14](14-documentacao-da-api.md).

**Cache do Pint.** O Pint guarda, por arquivo, o hash do conteúdo e a assinatura das regras. Com o
arquivo de cache restaurado, ele só reanalisa o que mudou. Sem `--cache-file`, o cache vai para o
diretório temporário, que no runner começa vazio a cada rodada. O `.pint.cache` é persistido pelo
`actions/cache`:

- a chave é `pint-<hash do composer.lock>-<sha>`;
- a restauração é por prefixo, `pint-<hash do composer.lock>-`;
- uma versão nova do Pint ou do PHP CS Fixer muda o `composer.lock` e começa um cache novo.

**`--parallel`.** É experimental no Pint v1.29. Ele entrou porque, na medição local, deu o mesmo código
de saída e o mesmo conjunto de arquivos reprovados que a rodada em série, com a árvore limpa e com
arquivos sujos, a frio e a quente (ver [Medições](#o-pint-medido-localmente)).

## As fatias

### Cada fatia monta o próprio plano

Cada fatia restaura `coverage/test-weights.json` do cache `test-weights-*` e roda
`shard.php plan --shards=1` seguido de `shard.php config --shard=N`. O plano é determinístico: os
mesmos pesos e os mesmos arquivos dão o mesmo plano em todas as fatias. Antes, um job `Tests: plan`
calculava o plano uma vez e o repassava por artefato, o que custava um job inteiro e atrasava as fatias
para um cálculo que leva menos de um segundo.

O risco de cada fatia calcular por conta própria é ler caches diferentes. Isso acontece se um push na
`develop` salvar pesos novos no meio da rodada: um arquivo pode deixar de rodar em todas as fatias, ou
rodar em duas. O agregador cobre isso com o `shard.php verify` (`Ci\Sharding\ShardRunCheck`), que lê os
logs TeamCity de todas as fatias e reprova se algum arquivo da suíte não aparece em nenhum ou aparece em mais de um.
Quando isso acontece, a rodada fica vermelha com a lista dos arquivos, e rodar de novo resolve.

### Repartição por peso (LPT)

`scripts/ci/shard.php plan` ordena os arquivos de teste do mais pesado para o mais leve e entrega cada
um à fatia mais leve até ali (`Ci\Sharding\ShardPlanner`). O empate é desfeito pelo caminho e pela fatia
de menor número, então os mesmos pesos sempre dão o mesmo plano.

Arquivo sem medição, como um teste novo, pesa a contagem estimada de testes vezes a média de segundos
por teste dos medidos (`Ci\Sharding\TestWeights::forFiles`). Sem arquivo de pesos, o peso é a própria
contagem, que o `Ci\Sharding\TestCountEstimator` tira das declarações `it(`, `test(` e `function test*(`,
sem expandir datasets.

O número de fatias aparece em três lugares que andam juntos: o `--shards=1` do passo `Configure shard`, a
matriz `shard: [1]` do `test-shard` e o nome `Tests: shard ${{ matrix.shard }}/1`. O `CiWorkflowTest`
trava a matriz e o `--shards`.

**Voltar a duas fatias é a próxima alavanca de tempo.** Cada fatia paga ~50 s de custo fixo (runner,
PHP, Composer, migrations) e é cobrada arredondada para o minuto de cima. Duas fatias tiram cerca de
metade da suíte da parede do PR e acrescentam ao menos ~50 s de máquina por rodada, mais o
arredondamento. O critério: subir para 2 quando a parede do PR pesar mais que a cota do Actions, com o
tempo do `Tests: shard 1/1` medido no runner depois da semente única, do lote de papéis e do Postgres
em tmpfs (out/2026). A mudança é a matriz `[1, 2]`, o `--shards=2`, o `/2` do nome do job e as
asserções do `CiWorkflowTest` sobre os dois, juntos.

### Pesos do log TeamCity, não do JUnit

Os pesos saem do `--log-teamcity` que cada fatia grava. O JUnit seria o caminho natural, mas com
`--parallel` o paratest junta os XML dos processos, e o nome de suíte que o Pest gera para dataset sai
cortado no meio de um caractere acentuado. O merge morre com `Input is not proper UTF-8`, e a fatia
falha.

O log TeamCity é texto por linha e não passa por esse merge. O paratest intercala os processos num log
só, e o `Ci\Sharding\TeamCityLog` atribui cada duração ao arquivo do último teste iniciado no mesmo
`flowId`. O mesmo log diz ao `verify` quais arquivos rodaram em cada fatia.

### Os arquivos mais lentos no resumo da rodada

Depois dos testes, cada fatia roda `shard.php slowest --top=30` sobre o próprio log TeamCity e grava no
`GITHUB_STEP_SUMMARY` uma tabela com os 30 arquivos que mais somaram segundos, com o número de testes de
cada um (`Ci\Sharding\SlowestFilesReport`). O passo roda também com teste vermelho, desde que o passo
de testes tenha rodado. A duração do TeamCity começa no `testPrepared`, depois do `setUp`: o ranking
ordena o corpo dos testes e não mostra o boot nem o `RefreshDatabase`.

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

## A cobertura juntada e os três pisos

O `Tests + Coverage` baixa o `.cov` e o log TeamCity de cada fatia e então:

1. roda `shard.php verify --configuration=phpunit.xml coverage/shard-*.teamcity`;
2. junta a cobertura com `phpcov merge --clover coverage.xml coverage` (`phpunit/phpcov` em
   `require-dev`);
3. aplica os três pisos sobre o mesmo `coverage.xml`.

Os três pisos rodam no mesmo passo, e o passo só reprova no fim, para mostrar os três resultados mesmo
que o primeiro já tenha falhado:

```bash
php scripts/ci/coverage.php check coverage.xml --min=80
php scripts/ci/coverage.php check coverage.xml --min=90 --source=phpunit.appointment.xml
php scripts/ci/coverage.php check coverage.xml --min=90 --source=phpunit.financial.xml
```

Sem `--source`, o `coverage.php` lê `statements` e `coveredstatements` das métricas de projeto do
clover, a mesma conta de linhas que o `--min` do Pest faz. Com `--source`, o
`Ci\Coverage\CoverageSource` lê o `<source><include>` do xml (`directory`, com o `suffix`, e `file`), e o
`Ci\Coverage\CloverLineCoverage::fromFileWithin` soma as métricas só dos arquivos do clover que casam
com ele. O clover traz o caminho absoluto do runner, que é casado relativo ao diretório do xml, a raiz
do repositório. Entrada do `<source>` sem nenhum arquivo no clover gera um `::warning::`, e clover sem
nenhum arquivo do recorte reprova.

O `coverage.xml` sobe como artefato `coverage-report`, que o Sonar baixa.

### O piso por módulo mede a suíte inteira

Até esta mudança, cada recorte rodava num job próprio só a `<testsuite>` do seu xml, com
`--coverage --min=90`. O piso media quanto **os testes do recorte** cobriam os arquivos do módulo.
Agora ele mede quanto **a suíte inteira** cobre esses mesmos arquivos (decisão de 08/10/2026). Os
motivos:

- os recortes rodavam de novo, com cobertura, testes que as fatias já tinham rodado, com cerca de
  3m30s por recorte na última rodada medida;
- o recorte reprovava PR que estava verde: na LUX-245, um teste fora da `<testsuite>` do recorte cobria
  o código do módulo, a suíte inteira passava e o PR caía no piso de 90%.

A consequência aceita é um piso mais fácil de passar, porque qualquer teste que exercite o código do
módulo conta. Na medição local, o agendamento foi de 96,49% (só o recorte) para 98,39% (suíte
inteira), e o financeiro ficou em 94,54% nos dois casos, com o mesmo total de linhas executáveis.

## Concorrência e Postgres

**`concurrency`.** O grupo é `${{ github.workflow }}-${{ github.event.pull_request.number || github.run_id }}`,
com `cancel-in-progress` só quando o evento é `pull_request`. Um push novo no mesmo PR cancela a rodada
anterior, que já não vale nada. No push da `develop` e da `main` o grupo é o `run_id`, único por
rodada, então nada é cancelado: é dali que saem os pesos.

**Postgres.** O `services:` do Actions não aceita argumentos de comando para o container e segura o
job em "Initialize containers" até o healthcheck passar, o que custava de 25 a 33 s por fatia. O
`test-shard` sobe o `postgres:17` no primeiro passo, por `docker run` em background, com os dados em
`--tmpfs` e o servidor iniciado com `fsync=off`, `synchronous_commit=off`, `full_page_writes=off` e
`max_locks_per_transaction=256`. O pull e a subida correm enquanto o `setup-backend` instala o PHP e o
Composer; antes das migrations, ele espera o `pg_isready` por TCP e imprime os quatro ajustes com
`SHOW`. Se o banco não ficar pronto em 90 s, o passo mostra o log do `docker run` e o do container e
falha. O banco é descartado no fim do job, então durabilidade em queda de energia não tem valor ali.

## O que a `develop` precisa ter rodado

Os pesos só nascem no **push na `develop`**: os passos `Build test weights` e `Save test weights` têm
`if: github.event_name == 'push' && github.ref == 'refs/heads/develop'`. Até o primeiro push assim, cada
fatia loga `Sem arquivo de pesos` e reparte pela contagem. Desde o `08e10a5` o push na `develop` não
dispara o CI, então nenhum peso novo é gravado; com uma fatia só, o plano não depende deles.

Os caches `test-weights-*` e `pint-*` são lidos por prefixo, então o PR pega a entrada mais recente que
o escopo de cache dele enxerga. Pela regra de escopo do `actions/cache`, o PR lê o cache da própria
branch, da branch base e da branch padrão do repositório, que é a `main`:

- PR contra a `develop` lê os pesos e o cache do Pint dela;
- PR contra a `main` não enxerga o cache da `develop`: reparte pela contagem e roda o Pint a frio na
  primeira rodada.

O cache do Pint também é salvo nas rodadas do próprio PR, então o segundo push do mesmo PR já parte do
cache do primeiro.

## Rodar localmente

Os scripts rodam no container do Sail. Os caminhos de saída são relativos à raiz do repositório.

```bash
# lint como o CI faz
sail bin pint --test --parallel --cache-file=.pint.cache

# pesos a partir de um log TeamCity (de uma rodada local ou de um artefato test-shard-N baixado do CI)
sail test --log-teamcity coverage/local.teamcity
sail php scripts/ci/shard.php weights --output=coverage/test-weights.json coverage/local.teamcity

# plano de 4 fatias, com e sem pesos, e a configuração da fatia 2
sail php scripts/ci/shard.php plan --shards=4 --weights=coverage/test-weights.json --output=coverage/shard-plan.json
sail php scripts/ci/shard.php plan --shards=4 --output=coverage/shard-plan.json
sail php scripts/ci/shard.php config --plan=coverage/shard-plan.json --shard=2 --output=phpunit.shard.xml
sail php vendor/bin/pest --configuration=phpunit.shard.xml

# cada arquivo da suíte rodou exatamente uma vez nos logs informados
sail php scripts/ci/shard.php verify coverage/local.teamcity

# os 30 arquivos mais lentos, em Markdown, como sai no resumo da rodada
sail php scripts/ci/shard.php slowest --top=30 coverage/local.teamcity

# os três pisos sobre um clover da suíte inteira
sail php vendor/bin/pest --parallel --coverage --coverage-clover=coverage.xml
sail php scripts/ci/coverage.php check coverage.xml --min=80
sail php scripts/ci/coverage.php check coverage.xml --min=90 --source=phpunit.appointment.xml
sail php scripts/ci/coverage.php check coverage.xml --min=90 --source=phpunit.financial.xml
```

Para rodar só um recorte, como antes, o xml continua valendo:
`sail php vendor/bin/pest --configuration=phpunit.appointment.xml --coverage`. O binário do Pest é
chamado direto porque o `artisan test` descarta o `--coverage` quando recebe uma configuração.

Para a cobertura local, o container tem o pcov carregado e habilitado. O
`sail php vendor/bin/pest --coverage` usa o pcov e roda o recorte de agendamento em 115 s, contra 197 s
com o Xdebug em modo de cobertura. O `artisan test --coverage` escolhe o Xdebug e precisa do
`XDEBUG_MODE=coverage` descrito no [documento 5](05-testes-pest.md).

## Medições

As três primeiras seções são histórico dos desenhos anteriores e citam jobs que já não existem.

### Histórico: um job só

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

### Histórico: fatias, recortes e testes afetados em paralelo

Duas rodadas de PR, ainda **sem pesos e sem mapa de afetados**: o plano repartiu pela contagem e o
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

O caminho crítico era plano → fatia mais lenta → agregador. Cada job com banco paga ~40 s de preparo
(23 a 33 s para subir o container do Postgres e 10 a 20 s do `setup-backend`), que no job único era pago
uma vez.

**Tempo de máquina.** Somados plano, fatias, recortes, `Affected tests` e agregador, os jobs de teste
deram 21m24s e 21m12s, contra os 22m10s do job único. O preparo repetido é compensado pelo
`--parallel --processes=2` dentro de cada fatia: o passo de teste das quatro fatias somou 658 s na primeira rodada,
contra os 963 s da suíte em série. Como o GitHub cobra cada job arredondado para o minuto de cima, os
minutos cobrados subiram um pouco: cerca de 25 contra 23.

**Desequilíbrio.** Nas duas rodadas a fatia 2 foi a mais lenta, com 204 s no passo de teste, contra
103 s a 176 s das outras. É o efeito de repartir pela contagem, que não sabe que o custo por teste
varia de arquivo para arquivo. Na época, a queda com os pesos da `develop` era uma estimativa sobre um
plano local, porque o cache de pesos ainda não existia (ver o perfil abaixo).

### Histórico: última rodada com doze checks

Run 37778091213, PR #81 (commit b5a2637), o último grafo antes desta mudança. Duração de cada job, do
início ao fim, tirada do `gh run view --json jobs`:

| Job | Duração |
|---|---|
| `Lint (Pint)` | 3m59s |
| `Documentação da API (deriva + lint)` | 26 s |
| `Tests: plan` | 18 s |
| `Tests: shard 1/4` | 4m17s |
| `Tests: shard 2/4` | 4m03s |
| `Tests: shard 3/4` | 3m10s |
| `Tests: shard 4/4` | 3m48s |
| `Coverage: Appointment ≥90%` | 3m22s |
| `Coverage: Financial ≥90%` | 3m31s |
| `Affected tests` | 44 s |
| `Tests + Coverage` (agregador) | 24 s |
| `SonarCloud Analysis` | 1m31s |
| **Do disparo ao `Tests + Coverage` verde** | **5m09s** |
| Do disparo ao Sonar | 6m43s |

Somados, os doze jobs deram 29m33s de máquina, ou 36 minutos com cada job arredondado para o minuto
de cima. O `Lint (Pint)` terminou 4m03s depois do disparo, perto do caminho crítico dos testes, e quase
todo esse tempo era o Pint sem cache: o job da spec, com o mesmo `composer install`, levou 26 s.

### O Pint medido localmente

No Sail (12 CPUs, PHP 8.4.21, Pint 1.29.0), sobre os 937 arquivos PHP versionados, três rodadas por
cenário:

| Cenário | Tempo de parede |
|---|---|
| Sem `--cache-file` e com o diretório temporário vazio, como o runner fazia | 52,3 s |
| `--cache-file` a frio, em série | 47,6 a 51,2 s |
| `--cache-file` a frio, `--parallel` | 16,6 a 19,5 s |
| `--cache-file` a quente, em série | 0,30 a 0,32 s |
| `--cache-file` a quente, `--parallel` | 0,83 a 0,91 s |

Com dois arquivos sujos, todos os cenários saíram com código 1 e reprovaram os mesmos dois arquivos. O
`--parallel` custa cerca de meio segundo a quente e economiza cerca de 30 s a frio. A frio é o caso do
primeiro PR depois de uma mudança no `composer.lock` e do PR contra a `main`.

### O grafo atual no runner

Os tempos do grafo atual no runner, do disparo ao `Tests + Coverage` verde, minutos de máquina e o
`Lint (Pint)` a frio e a quente, serão medidos no primeiro run do PR desta mudança e registrados aqui.
Até lá, não há número medido no runner para este desenho.

## Perfil do custo por teste

Medido no Sail (PHP 8.4, Postgres 17 com `fsync` ligado, 12 vCPU), suíte inteira em série e sem
cobertura, **antes da semente única** (ver [Semente única e cache de boot](#semente-única-e-cache-de-boot-out2026)):
**4151 testes em 455 s, 110 ms por teste**. 3245 testes declaram trait de banco e 906 não.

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
| `RolesAndPermissionsSeeder` no `setUp` (hoje roda uma vez por processo) | 35,9 ms por teste com banco, 65 queries | Teste vazio no `Tests\TestCase` (57,6 ms) menos o anterior | ~117 s (26%) |
| `Clinic::factory()->create()` (hoje os papéis vão pelo lote nos testes) | 21,4 ms por clínica, 22 queries, 17 delas no `provisionClinicRoles` | `beforeEach` com uma clínica (79,0 ms) menos o teste vazio com banco | ~94 s (21%) |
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

## Redução da suíte (out/2026)

A suíte passou de **4288 casos** (run 37788651299) para **2571**, com a regra de um caso por regra:

- fica cada regra de negócio observável (o que a API devolve ou grava, e o código de erro), o isolamento
  entre clínicas (um caso por rota que aceita id), um caso por fronteira de limite e o teste de regressão
  de bug registrado;
- sai o caso de dataset que passa pelo mesmo caminho com outro valor (fica 1, ou 2 quando o valor muda o
  ramo) e o teste que repete outro, do mesmo arquivo ou de outro, pela mesma regra;
- validação de campo obrigatório vira um caso só, com o payload vazio e todas as chaves de erro de uma vez;
- o 403 por papel ou rota fica com a `RoutePermissionMatrixTest`, e o envelope `FORBIDDEN` só no
  `ForbiddenEnvelopeTest`;
- testes de arquitetura e de config (`Unit/Architecture`, `Unit/Config`, `Unit/Ci`) não entram no corte;
- na dúvida, fica.

A trava de cada corte: nenhuma linha de `app/` coberta antes pode ficar descoberta depois (base de 8455
linhas, medidas com pcov na suíte inteira), e os pisos de 80% global e 90% em agendamento e financeiro
continuam passando.

| Área | Antes | Depois |
|---|---|---|
| `Feature/Analytics` | 65 | 33 |
| `Feature/Appointment` | 417 | 311 |
| `Feature/Auth` | 473 | 305 |
| `Feature/Authorization` | 29 | 24 |
| `Feature/Client` | 163 | 116 |
| `Feature/Clinic` | 228 | 123 |
| `Feature/Clinical` | 171 | 114 |
| `Feature/Dashboard` | 109 | 71 |
| `Feature/Documentation` | 10 | 5 |
| `Feature/ExampleTest.php` | 2 | 0 |
| `Feature/FeatureStore` | 124 | 106 |
| `Feature/Financial` | 432 | 199 |
| `Feature/HealthTest.php` | 5 | 4 |
| `Feature/Http` | 39 | 24 |
| `Feature/Mail` | 55 | 39 |
| `Feature/Observability` | 17 | 13 |
| `Feature/Onboarding` | 220 | 81 |
| `Feature/Portal` | 235 | 113 |
| `Feature/Privacy` | 105 | 69 |
| `Feature/Resource` | 209 | 139 |
| `Feature/Settings` | 25 | 20 |
| `Feature/User` | 189 | 108 |
| `Feature/Validation` | 19 | 17 |
| `Unit/Architecture` | 11 | 11 |
| `Unit/Ci` | 30 | 30 |
| `Unit/Config` | 136 | 136 |
| `Unit/Console` | 4 | 4 |
| `Unit/DTOs` | 2 | 2 |
| `Unit/Enums` | 203 | 34 |
| `Unit/ExampleTest.php` | 1 | 0 |
| `Unit/Http` | 67 | 25 |
| `Unit/Mail` | 14 | 12 |
| `Unit/Models` | 31 | 13 |
| `Unit/Notifications` | 14 | 9 |
| `Unit/Privacy` | 6 | 6 |
| `Unit/Providers` | 1 | 1 |
| `Unit/Rules` | 90 | 39 |
| `Unit/Services` | 205 | 143 |
| `Unit/Support` | 132 | 72 |
| **Total** | **4288** | **2571** |

## Semente única e cache de boot (out/2026)

Três mudanças na infraestrutura de teste, todas desligáveis por `TEST_SHORTCUTS_OFF` (documento 5):

- o `RolesAndPermissionsSeeder` roda uma vez por processo, no `migrate:fresh` (`$seeder` do `TestCase`),
  e o `setUp` só limpa o cache de permissões (chave `seed`);
- config e rotas ficam em cache entre testes, com `WithCachedConfig` e `WithCachedRoutes` (chave `boot`);
- os testes fora de transação usam o `TruncatesDatabase`, que trunca só as tabelas com linha, num
  comando só, e semeia de novo na entrada e na saída (chave `truncation`).

### Antes e depois

Sail local (12 vCPU), suíte inteira, sem cobertura. O "antes" é o `88554bb`. Para as duas pontas rodarem
em sequência, no mesmo container e sob a mesma carga, ele foi remedido a partir de uma cópia
(`git archive`) da árvore dele. A cópia não tem o `.github/`, então os 50 casos de `CiWorkflowTest` e
`DeployWorkflowTest` caem nela logo na leitura do workflow, o que não muda o tempo de forma perceptível.

| Rodada | Antes (`88554bb`) | Depois | Diferença |
|---|---|---|---|
| `--parallel`, 12 processos | 125,0 s (duas amostras) | 94,5 a 95,1 s (três amostras) | **−24%** |
| Em série | 493,9 e 516,6 s | 403,1 e 415,0 s | **−19%** (de ~145 para ~117 ms por teste) |

A primeira medição do "antes" deu 133,8 s em paralelo e 644,8 s em série, contra 102,6 s e 415,0 s do
"depois". Ela foi descartada como base, porque a remedição da mesma árvore deu 494 a 517 s em série:
a máquina estava mais carregada naquela rodada, e os −36% em série que ela sugeria não se repetem.

Com cada atalho desligado, em série e na árvore nova:

| `TEST_SHORTCUTS_OFF` | Em série |
|---|---|
| nenhum | 403,1 e 415,0 s |
| `seed` | 422,8 s |
| `boot` | 419,5 s |
| `all` | 467,0 s |

Desligar só a semente ou só o cache custa pouco (~10 s cada), e desligar os dois custa ~55 s: as duas
mudanças cortam, em boa parte, o mesmo custo. **Inferência, não medida:** o `$this->seed()` por teste
passa pelo `artisan db:seed`, e o custo de montar o comando e ler a configuração a cada chamada é o que
o cache de config também corta. A rodada com `all` ficou entre 27 e 50 s abaixo do "antes", com o mesmo
caminho por teste. Essa diferença não foi explicada; pode ser ruído da máquina, na mesma ordem da
variação entre as amostras do "antes".

Os tempos no runner do CI, depois da redução da suíte e destas mudanças, serão medidos no primeiro run
do PR e registrados aqui.

### Os −5% da tentativa anterior

Uma medição anterior registrada na tabela de melhorias deu −5% (341 → 325 s) para a semente única.
**A causa não pode ser apurada**: o código daquela tentativa não está no histórico (`git log -S` não
acha `$seed` nem `$seeder` no `TestCase`), e não se sabe se a rodada foi em série ou em paralelo, nem
com quais testes. O que a medição de agora mostra é compatível com aquele número: sem o cache de
config, a semente única sozinha deixa a rodada em série ~10% mais rápida (467,0 → 419,5 s), bem abaixo
dos ~26% que o perfil acima projetava a partir dos 35,9 ms do seeder. A projeção somava o custo do
seeder como se fosse independente do resto do `setUp`, e não é.

## Melhorias sugeridas

Nenhuma delas foi aplicada, exceto a semente única, registrada acima, e o lote de papéis, só nos testes
(documento 5). Os ganhos são estimativas a partir do perfil acima; nas aplicadas, vem junto o medido.

| Melhoria | Ganho estimado | Risco |
|---|---|---|
| **Aplicada (out/2026).** Semear o catálogo de permissões uma vez por processo, depois do `migrate:fresh`, em vez de a cada `setUp` | Estimado em até ~26% do tempo em série. Medido junto com o cache de config e rotas: −19% em série e −24% em paralelo. Sozinha, sem o cache: ~−10% em série. Ver [Semente única e cache de boot](#semente-única-e-cache-de-boot-out2026) | Tratado: o `TruncatesDatabase` semeia de novo na entrada e na saída, e o teste que altera permissão continua contando com o rollback. Nenhum teste usa `DatabaseMigrations` |
| **Aplicada só nos testes (out/2026).** Provisionar os papéis da clínica com menos queries: inserir `roles` e `role_has_permissions` em lote em vez de um `syncPermissions` por papel | Estimado em até ~21% se o provisionamento ficasse de graça. Medido: a clínica da factory cai de 14,7 ms e 22 queries para 7,3 ms e 9 queries (microbenchmark, 50 clínicas); na suíte inteira, o ganho fica dentro do ruído entre as amostras | Tratado: produção segue com o `RoleRepository` real, e o `ClinicProvisioningService` o recebe por binding contextual também nos testes. O lote limpa o cache do Spatie como o caminho real, o `BatchRoleProvisioningParityTest` compara os dois papel a papel, e a chave `roles` do `TEST_SHORTCUTS_OFF` desliga o atalho |
| Somar ao peso de cada arquivo um custo fixo por teste | A fatia mais lenta passa de cerca de 5% acima da média, que é o que os pesos de hoje dão, para perto de 0. Os pesos de hoje já tiram a fatia mais lenta de ~18% acima da média, que é o que a contagem dá | Baixo: muda só `Ci\Sharding\TestWeights`. A causa é que a duração do log TeamCity começa no `testPrepared`, depois do `setUp`, e o `setUp` é dois terços do custo |

## Limitações conhecidas

- **O piso por módulo é mais permissivo que o recorte.** Um teste de outro módulo que passe pelo código
  do agendamento conta para os 90%, mesmo sem afirmar nada sobre ele. É o preço aceito para não
  reprovar PR verde nem rodar a suíte duas vezes.
- **Pesos novos no meio da rodada reprovam o PR.** Se um push na `develop` salvar pesos entre o início
  de duas fatias, o `shard.php verify` acusa arquivo faltando ou repetido. A rodada precisa ser
  disparada de novo.
- **`--parallel` do Pint é experimental no v1.29.** Se uma versão nova do Pint passar a divergir da
  rodada em série, basta tirar a opção do passo `Run Pint (lint)`: o cache continua valendo sozinho.
