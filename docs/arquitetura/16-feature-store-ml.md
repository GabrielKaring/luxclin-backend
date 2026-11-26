# Feature store de ML: materialização, rotas internas e dicionário

O serviço de ML (`luxclin-ml-service`) **não acessa o banco transacional** — é decisão registrada na
ADR 0001 daquele repositório. Quem calcula feature, portanto, é a API: um job diário materializa o
vetor de cada cliente numa tabela própria, junto com as sequências de procedimento de cada clínica
numa segunda tabela, e rotas internas servem esse vetor, os agregados derivados dele e as sequências
por HTTP.

A separação existe para que o modelo nunca leia a base de produção durante a inferência, e para que
a definição de cada feature viva num lugar só — aqui. O serviço de ML consome números já prontos e
não sabe como eles foram calculados.

O caminho de volta — a API pedindo a recomendação ao serviço de ML para mostrar à clínica — está em
[O sentido inverso](#o-sentido-inverso-a-api-consulta-o-serviço-de-ml), no fim deste documento.

```
ml:build-features (03:10)                              serviço de ML
        │                                                    │
        ▼                                                    ▼
FeatureSourceRepository ──► FeatureMaterializationService
        │                        │   (mesma transação)
   (banco transacional)          ├──► ml_feature_snapshots ────┐
                                 └──► ml_procedure_sequences ──┴──► GET /api/internal/feature-store/...
```

## A tabela

`ml_feature_snapshots` guarda um vetor por `(clinic_id, client_id, feature_date)` — chave única, que
é também o que permite o reprocesso sobrescrever em vez de duplicar.

| Coluna | Significado |
|---|---|
| `clinic_id` | Tenant dono do vetor. Aplicado **explicitamente** na leitura (ver [Isolamento](#isolamento-de-tenant)) |
| `client_id` | Cliente descrito pelo vetor |
| `feature_date` | Data de corte: tudo que o vetor enxerga aconteceu até o fim deste dia |
| `feature_version` | Versão da *definição* das features (`config('ml.feature_version')`) |
| `history_days` | Dias de histórico do cliente até a data de corte |
| `feature_values` | O vetor. Chama-se assim porque `values` é palavra reservada no Postgres |

### Faixas etárias

As faixas são as da US-ML-006 (LUX-127) — `18-24`, `25-34`, `35-44`, `45-54`, `55-64`, `65+` —,
definidas em `App\Enums\AgeBand`. O que vai no vetor é o **limite inferior** da faixa, e não um
rótulo: o consumidor tipa o mapa como `dict[str, float | None]`, então `"35-44"` faria ele descartar
a resposta inteira. O rótulo se reconstrói do lado de quem exibe.

Menor de idade tem faixa própria (`0`), e não nulo, porque são dois casos que a US-ML-006 vai
precisar separar: faixa `0` é idade **conhecida**, e a RN 03 de lá pedirá tratamento conservador;
`null` é idade **desconhecida**, que a RN 01 de lá mandará cair no baseline sem componente etário. Hoje o
serviço de ML ainda não olha para essa chave — ele propaga o vetor sem interpretá-lo —, mas colapsar
os dois em `null` agora tiraria a informação de quem for implementar aquelas regras.

Quem consumir precisa **ramificar** sobre o valor, não alimentá-lo cru num modelo contínuo: `0` fica
a 18 unidades da faixa seguinte, enquanto as faixas adultas distam 7 a 10 entre si, e a distorção
seria maior que a diferença real de idade.

As faixas vivem no código, não em configuração por clínica. Faixa por clínica quebraria a
comparabilidade entre vetores de clínicas diferentes — dois `age_band_years` iguais deixariam de
significar a mesma coisa — e é exatamente o que o `feature_version` existe para impedir.

`App\Enums\AgeBand` é a **origem canônica** das faixas, e o `ML_AGE_BANDS` do serviço de ML precisa
ser um subconjunto desses rótulos: hoje ele lista de `18-24` a `65+`, sem `0-17`, porque quem
recomenda barra menor de idade por pessoa e nunca pede essa coorte. O enum carrega as duas
representações: o valor int-backed, que é o limite inferior e vai no vetor, e o rótulo textual
(`AgeBand::label()`, com o caminho de volta em `AgeBand::fromLabel()`), que é o que trafega no campo
`age_band` do agregado de propensão. Menor de idade tem rótulo como qualquer outra faixa, `0-17`:
proteger menor de idade é decisão sobre **pessoa**, tomada por quem recomenda, e não sobre coorte.

A divergência entre os dois lados não erra em silêncio. Rótulo que o backend não conhece responde
`422` no agregado, o consumidor traduz isso em indisponibilidade, e a configuração errada aparece no
primeiro pedido — em vez de virar recomendação sobre uma coorte que ninguém calculou.

### `feature_version`

Muda sempre que o **significado** de uma chave muda — janela de agregação, fórmula ou unidade —,
ainda que o nome continue igual. É o único sinal que o serviço de ML tem para saber que dois vetores
com as mesmas chaves não são comparáveis.

Não é configurável por ambiente, e é o mesmo motivo pelo qual a janela vive no enum: a definição está
no código, então o rótulo sobe junto com o deploy. Por env, um ambiente poderia rotular como `v9` o
snapshot que o código gerou como `v2`, e o consumidor não teria como perceber.

### `history_days`

Distância em dias entre a data de corte e o **começo da relação** do cliente com a clínica, que é o
mais antigo entre `users.created_at` e o primeiro `appointments.starts_at` dele
(`FeatureMaterializationService::historyDays`).

Olhar só o cadastro erraria para cliente migrado de outro sistema, cujo `created_at` é a data da
importação e não a do primeiro atendimento. O campo existe porque vetor cheio de nulo tem duas causas
opostas — cliente que acabou de chegar e job quebrado — e `history_days` é o que separa as duas: é
com ele que o serviço de ML decide `insufficient_data` e que a medida de completude decide de quem
cobrar (`config('ml.min_history_days')`, alinhado ao `ML_FEATURE_MIN_HISTORY_DAYS` de lá).

## Dicionário de features

Todas as chaves de nome fixo estão em `App\Enums\FeatureName`. Todo valor é numérico ou `null` — o
consumidor tipa o mapa como `dict[str, float | None]`, e qualquer outra coisa faz ele descartar a
resposta inteira.

"Corte" abaixo é `<data>T23:59:59` quando o assunto é *o que entra* na agregação.

A unidade do que se mede em dias **não é uniforme**, e vale saber qual é qual antes de interpretar o
número. As features `days_since_last_appointment` e `procedure_*_days_since_last` — mais o
`history_days`, que é coluna do snapshot e não chave do vetor — passam por `daysUntil` e medem de
meia-noite a meia-noite, então são inteiros e não dependem da hora do atendimento. Já `avg_days_between_appointments_365d` é calculada sobre os timestamps crus
(`avgDaysBetween`) e devolve **dias fracionários**, arredondados em duas casas — dois atendimentos no
mesmo dia, de manhã e à noite, dão fração de dia, não zero.

| Chave | Janela | Origem | Semântica | Nulo quando |
|---|---|---|---|---|
| `age_band_years` | — | `users.birth_date` | **Limite inferior** da faixa etária na data de corte: `18`, `25`, `35`, `45`, `55` ou `65`, e `0` para menor de idade (32 anos → `25`) | Idade **desconhecida**: sem data de nascimento, ou nascimento posterior ao corte |
| `appointments_count_lifetime` | toda | `appointments` | Agendamentos até o corte, **em qualquer status** | nunca (`0` quando não há) |
| `appointments_count_365d` | 365d | `appointments` | O mesmo, nos 365 dias que terminam no corte | nunca (`0` quando não há) |
| `completed_appointments_count_lifetime` | toda | `appointments` | Agendamentos com status `completed` | nunca (`0` quando não há) |
| `days_since_last_appointment` | toda | `appointments` | Dias entre o último agendamento e o corte | Cliente sem nenhum agendamento |
| `avg_days_between_appointments_365d` | 365d | `appointments` | Intervalo médio entre agendamentos na janela: `(último − primeiro) / (n − 1)`, em dias **fracionários** | Menos de 2 agendamentos na janela |
| `avg_ticket_365d` | 365d | `appointments.price` | Receita concluída ÷ agendamentos concluídos, na janela | Nenhum agendamento concluído na janela |
| `revenue_365d` | 365d | `appointments.price` | Soma do preço dos agendamentos **concluídos** na janela | nunca (`0` quando não há) |
| `distinct_procedures_lifetime` | toda | `appointments.procedure_id` | Procedimentos distintos já concluídos | nunca (`0` quando não há) |

Repare na assimetria deliberada: **contagem** de agendamento não filtra status, enquanto **dinheiro e
repertório** só contam o que foi concluído. Contar receita de agendamento que não aconteceu
inventaria faturamento; já a contagem bruta é justamente o sinal de quem marca muito — inclusive de
quem marca e não vai.

### Repertório de procedimentos (chaves esparsas)

Além das de nome fixo, o vetor traz duas chaves **por procedimento que a cliente realizou**
(`App\Support\ProcedureFeatureKey`):

| Chave | Semântica |
|---|---|
| `procedure_<uuid>_count_lifetime` | Quantas vezes concluiu aquele procedimento até o corte |
| `procedure_<uuid>_days_since_last` | Dias entre a última vez que o concluiu e o corte |

A query não junta `procedures`, então procedimento removido do catálogo **continua** gerando chave
enquanto houver atendimento concluído com ele — o histórico da cliente não encolhe porque a clínica
parou de oferecer o serviço.

O conjunto é **aberto e esparso**: não existe uma chave por item do catálogo da clínica. Quem
recomenda parte do catálogo para saber o que falta; carregar o catálogo inteiro encheria o vetor de
nulo e, pior, destruiria a medida de completude — ela passaria a medir o tamanho do catálogo em vez
da saúde do job.

## Sequências de procedimento

O snapshot guarda, por procedimento, só a contagem e os dias desde a **última** vez. Com isso não se
reconstrói a ordem nem o intervalo entre dois procedimentos, que é a pergunta "quem fez X fez o quê
no atendimento seguinte, em quantos dias". Essa resposta tem materialização própria, `ml_procedure_sequences`, montada
pelo `ProcedureSequenceMaterializationService` dentro do mesmo `ml:build-features` e gravada na
**mesma transação** do snapshot: uma clínica que falhe no meio não fica com um sem o outro.

A tabela tem uma linha por `(clinic_id, feature_date, age_band, procedure_id)`. `age_band` nula é o
**geral** da clínica, e não "faixa desconhecida" — por isso a chave única usa `nullsNotDistinct`, para
que o geral também não se duplique.

| Coluna | Significado |
|---|---|
| `age_band` | Limite inferior da faixa (o mesmo valor do `age_band_years` do vetor), ou nulo para o geral |
| `procedure_id` | O procedimento X, ponto de partida da sequência |
| `feature_version` | A mesma do snapshot do dia (`config('ml.feature_version')`) |
| `horizon_days` | O teto, em dias, do intervalo entre um dia de atendimento e o seguinte para contar como transição; hoje sempre `180` |
| `cohort_size` | Pacientes distintos da faixa com pelo menos uma transição que tem X no primeiro dia |
| `band_size` | Pacientes distintos da faixa com pelo menos uma transição, de qualquer procedimento: a base do lift |
| `next_procedures` | Lista jsonb das transições X→Y, uma por Y, descrita abaixo |

Cada item de `next_procedures`:

| Campo | Significado |
|---|---|
| `procedure_id` | O procedimento Y |
| `patients_count` | Pacientes distintos da coorte de X com pelo menos uma transição que tem X no primeiro dia e Y no seguinte |
| `band_count` | Pacientes distintos da base (`band_size`) com pelo menos uma transição que tem Y no dia seguinte, qualquer que seja o procedimento do primeiro |
| `days_p25`, `days_median`, `days_p75` | Percentis do intervalo, em dias, entre os dois dias da transição X→Y, com um valor por paciente: o da transição X→Y mais recente dela |

A lista sai ordenada por `patients_count` decrescente, com empate na ordem do `procedure_id`.

### Regras de contagem

As regras estão fixadas no produtor, e mudar qualquer uma delas muda o significado das colunas —
portanto exige subir a `feature_version`.

A semântica é a do item 2 do ADR 0024 do serviço de ML, que é quem lê as contagens; a `v3` é a
primeira `feature_version` com ela.

- **Só atendimento concluído**, e nada depois do fim do dia da `feature_date`
  (`FeatureSourceRepository::procedureTransitions`, pelo mesmo `cut` do snapshot).
- **Dia de atendimento** é uma data (`starts_at::date`, em UTC) em que a paciente tem pelo menos um
  atendimento concluído até o corte. Os dias dela, em ordem, formam a sequência dela.
- **Transição** é um par de dias de atendimento consecutivos da paciente, d e o seguinte d′, os dois
  até o corte. Todo procedimento concluído em d é um X da transição, e todo procedimento concluído em
  d′ é um Y dela. Procedimento extra no **mesmo** dia de X não é Y: ele é outro X de d.
- **Âncora em toda ocorrência de X.** A paciente que fez X três vezes e voltou depois de cada uma entra
  uma vez na coorte, e cada Y que ela fez num desses retornos entra uma vez no par. As contagens são
  sempre de **pacientes distintas**, nunca de transições: o piso de privacidade do ML conta pessoas,
  e `patients_count ≤ cohort_size` continua valendo.
- **X→X conta.** Voltar ao mesmo procedimento é o reagendamento mais comum numa clínica estética.
- **O horizonte é o teto do intervalo.** A transição só existe com `d′ − d` de até 180 dias de
  calendário — o dia 180 entra, o 181 não, seja qual for a hora. Quem volta mais tarde não tem
  transição a partir de d, e aquele d não entra em contagem nenhuma. É a mesma convenção de
  meia-noite a meia-noite do `daysUntil`. O teto é a constante
  `ProcedureSequenceMaterializationService::HORIZON_DAYS`, não variável de ambiente, pelo mesmo motivo
  da janela das features: ele é parte da definição.
- **Os dias são um por paciente.** Para cada (X, Y), o intervalo da paciente é o da transição X→Y
  **mais recente** dela até o corte. O percentil é sobre pessoas, e não sobre quantas vezes uma delas
  voltou.
- **Censura perto do corte.** Não há filtro de observabilidade: a transição só existe quando d′ já
  aconteceu, então ela é observada inteira ou não é contada. O preço é que o X feito pouco antes da
  `feature_date` só entra na coorte se a paciente já voltou, e quem voltaria mais tarde ainda não
  aparece. Nas datas recentes, os dias pendem para intervalos curtos. Fica registrado, e não é
  corrigido (ADR 0024, Consequências).
- **A coorte é de quem voltou.** `cohort_size` não conta quem fez X e não voltou em até 180 dias.
- **Faixa etária na `feature_date`**, pela mesma `AgeBand::onDate` do `age_band_years` do vetor.
  Paciente sem data de nascimento entra só no geral. Linha de faixa só existe para faixa com alguém
  elegível.
- **Mesma elegibilidade do snapshot**: só as clientes que `eligibleClients` devolve — cliente da
  clínica (papel `client`), cadastrada até a data de corte, sem anonimização e sem pedido de exclusão.
  Quem ficou de fora não conta em coluna nenhuma.

A **base do lift** (`band_size` e `band_count`) usa a mesma ligação de um dia ao seguinte, a partir
de qualquer dia de atendimento (`FeatureSourceRepository::nextDayProcedures`): `band_count ÷
band_size` é a chance de uma paciente da faixa, depois de um dia de atendimento qualquer, ter Y no
dia seguinte. É a pergunta da `confidence` sem a condição de ter feito X, com a mesma janela, o mesmo
teto e o mesmo corte. Por construção, `band_size ≥ cohort_size` (toda paciente da coorte de X tem
uma transição) e `band_count ≥ patients_count` (toda paciente com X→Y tem uma transição com Y no dia
seguinte).

Os percentis são por interpolação linear entre os vizinhos, a mesma do `percentile_cont` do
Postgres, arredondados em uma casa. **Mínimo e máximo nunca saem**: apontariam o intervalo de uma
paciente específica mesmo numa coorte grande.

Nas sequências, o produtor **não suprime nada**: coorte de uma paciente sai com a contagem bruta, e os
três percentis iguais ao intervalo dela. Quem decide o piso de divulgação e de robustez é o serviço de
ML (ADR 0015 daquele repositório), que é quem sabe o que vai exibir. A exceção é a rota de
[unidades de avaliação](#as-unidades-de-avaliação), que devolve vetor por paciente e por isso aplica
um piso próprio no produtor. Nenhum identificador de paciente é gravado na
tabela nem sai no log; o `client_id` só existe em memória durante a montagem de cada bloco de
clientes, e o que passa de um bloco para o outro são só contagens (ver [Volume e memória](#volume-e-memória)).

### Reprocesso e limpeza

Materializar de novo uma `(clínica, data)` **substitui** as sequências daquele dia
(`ProcedureSequenceRepository::replaceForDate`, que apaga e insere), em vez de mesclar: procedimento
que perdeu a coorte desde a última rodada some. Clínica que ficou sem nenhuma cliente elegível também
tem as sequências da data apagadas — elas foram contadas com quem deixou de ser elegível. O snapshot,
nesse mesmo caso, não é limpo: é gravado por upsert, e a limpeza dele é o
`purgeForClient` descrito em [Aproximações temporais](#aproximações-temporais).

Duas materializações da mesma `(clínica, data)` ao mesmo tempo — o job das 03:10, que tem
`withoutOverlapping`, e o `--stale-only` do deploy, que não passa por essa trava — não se misturam. O
`upsertForDate` da primeira trava as linhas do snapshot da data, e a segunda espera nesse ponto até a
primeira terminar a transação. Daí em diante cada comando da segunda já enxerga o que a primeira
gravou: o upsert sobrescreve o snapshot e o `replaceForDate` apaga as sequências da primeira antes de
inserir as suas. O resultado é o de uma execução só. Foi conferido no banco de desenvolvimento segurando o commit da primeira por
alguns segundos, numa clínica com clientes elegíveis: a segunda ficou em espera no `insert` do
snapshot e terminou depois, sem erro e sem linha duplicada. Clínica sem nenhuma cliente elegível não
grava snapshot, então nada serializa as duas; que elas se resolvam sem erro, apagando e inserindo a
mesma lista vazia, é leitura do `replaceForDate` e não foi sondado.

As sequências de datas **passadas** não são reprocessadas quando uma paciente é anonimizada: elas não
carregam identificador, só contagens, mas a contagem daquela data continua incluindo-a até alguém
rematerializar a data. Valem para elas as mesmas aproximações temporais do snapshot.

## Completude: o que ela mede de verdade

`config('ml.min_completeness')` (padrão `0.8`) é a fração mínima de features preenchidas que o job
aceita antes de considerar a materialização quebrada. Ela cobra **apenas** o subconjunto
`FeatureName::alwaysFilled()` — as cinco features que são incondicionalmente numéricas.

Daí decorre algo que precisa estar escrito: como essas cinco nunca são nulas por dado, a fração só
assume `1.0` ou `null` (ninguém medido) pelo caminho de dados reais. **`ML_MIN_COMPLETENESS` é, na
prática, um canário de regressão da materialização — não uma medida da qualidade da base.** Se ele
disparar, o defeito está no job, não nos dados. Quem quiser responder "os dados desta clínica estão
bons" precisa de outra métrica e de outra task.

Uma clínica abaixo do piso **não interrompe** a varredura das demais: o job registra a falha e segue.

## O job

```bash
sail artisan ml:build-features                 # materializa o DIA ANTERIOR
sail artisan ml:build-features --date=2026-09-10
sail artisan ml:build-features --clinic=<uuid>
sail artisan ml:build-features --stale-only    # só a clínica com a data vigente noutra feature_version
```

Sem `--date`, o alvo é o **dia anterior**: o job roda de madrugada e o próprio dia sairia pela
metade. O agendamento está em `routes/console.php`:

```php
Schedule::command('ml:build-features')
    ->dailyAt('03:10')
    ->withoutOverlapping()
    ->onOneServer()
    ->onFailure(fn () => Log::error('A materialização da feature store falhou.'));
```

Com `--stale-only`, o comando materializa a data alvo (a mesma de sem a opção, e aceita `--date` e
`--clinic`) só nas clínicas cuja data vigente até ela (`FeatureSnapshotRepository::vigentDate`) foi
gravada numa `feature_version` diferente da atual (`versionOn`). As outras saem na lista como
`pulada`: a que já está na versão atual e a que nunca foi materializada, que o job das 03:10 cobre.
Rodar duas vezes seguidas não materializa nada na segunda. É a etapa que o `deploy/deploy.sh backend`
roda depois de publicar ([deploy.md](../deploy.md), seção 14.4), para que a virada de
`feature_version` não deixe a data vigente na versão anterior até a madrugada. Limitação: clínica que
tem snapshot antigo e nenhuma cliente elegível na data alvo continua na versão anterior, porque a
materialização dela não grava snapshot, e é rematerializada em todo deploy, sem efeito.

`--clinic` aceita clínica **inativa** de propósito, porque reprocesso manual é o caso de uso, e valida
o formato de UUID antes de consultar — sem isso o Postgres estoura com stack trace em vez de
"clínica não encontrada".

### Volume e memória

A materialização percorre os clientes elegíveis da clínica **em blocos de 1000**, para que a memória
acompanhe o tamanho do bloco e não o da clínica:

- `FeatureSourceRepository::eligibleClients` devolve uma `LazyCollection` paginada por `users.id`
  (`lazyById`). As leituras por cliente (agregados, histórico de procedimentos e transições) recebem
  a lista de ids do bloco, então nenhuma consulta traz a clínica inteira.
- Por bloco, `FeatureMaterializationService::materializeForClinic` monta e grava o snapshot
  (`upsertForDate`), mede a completude do bloco e a soma na `FeatureCompletenessData` da clínica.
- No mesmo bloco, `ProcedureSequenceMaterializationService::accumulate` soma as sequências num
  `ProcedureSequenceTally`. Como os blocos são disjuntos, somar as contagens distintas de cada um dá
  a contagem distinta da clínica. Os dias até o próximo procedimento ficam num histograma
  (dia → pacientes), e os percentis saem dele pela mesma interpolação da lista ordenada. Ao fim,
  `rowsFrom` monta as linhas e `replaceForDate` grava.
- Snapshot e sequências saem da **mesma leitura** de elegíveis, dentro de **uma transação por
  clínica**: clínica que falhe no meio não fica com snapshot nem sequência pela metade para a data.

O que sobra crescendo é o histograma das sequências, cujo teto é dado por escopos (faixas mais o
geral) × procedimentos² × 181 dias, e não pelo número de clientes.

**Limite de referência**, medido com a contagem `v2` das sequências (âncora na primeira X), antes
da `v3`; a consulta das transições mudou e a medição não foi refeita: 20 mil clientes por clínica,
com cerca de 12 atendimentos por cliente em três anos. Medição feita em clínicas sintéticas com 30 procedimentos, `APP_DEBUG=false`:

| Clientes | Atendimentos | Pico do processo antes | Pico do processo depois | Tempo |
|---|---|---|---|---|
| 1 mil | 12 mil | 70 MB | 64 MB | 1 s |
| 5 mil | 60 mil | 214 MB | 76 MB | 5 s |
| 20 mil | 240 mil | 752 MB | 90 MB | 26 s |

O resultado (snapshots, sequências e completude) foi comparado byte a byte entre as duas versões nas
clínicas de 1 mil e 5 mil clientes, e é idêntico.

Duas ressalvas para quem for medir de novo:

- **O `memory_limit` importa.** O Sail roda com `-1` (sem limite), o que esconde o problema; a imagem
  `php:8.4-cli` sem `php.ini` fica no padrão de **128M**. Antes dos blocos, o job estourava esse
  limite a partir de cerca de 2,5 mil clientes numa clínica.
- **Meça com `APP_DEBUG=false`.** Com o debug ligado, a página de erro do Laravel guarda as primeiras
  101 queries com os bindings, e cada `whereIn` do bloco leva 1000 UUIDs. Isso infla a medição local
  e não acontece em produção.

### Armadilha do Spatie, e por que o cliente é buscado por join

`FeatureSourceRepository::clientsOf` monta o join no pivô do Spatie **à mão** em vez de usar
`whereHas('roles', ...)`. Não é preferência de estilo: o `whereHas` filtra o pivô pelo *team ativo*,
que só existe dentro de uma requisição HTTP. Em comando artisan ele devolve **zero em silêncio** — a
materialização inteira viraria no-op sem erro nenhum.

Foi bug real, encontrado no CP3 e confirmado no banco de desenvolvimento: sem team id, `owner` e
`admin` retornam 1 pelo join direto e 0 pelo `whereHas`. O teste correspondente roda **sem**
`setPermissionsTeamId` de propósito, para que a regressão volte a aparecer.

## Aproximações temporais

O snapshot de uma data não é uma reconstrução fiel daquele dia. Ele é o **estado de hoje do banco,
filtrado por uma data de corte** — e a diferença entre as duas coisas importa quando alguém
reprocessa uma data passada.

Dois campos filtram linha por data no SQL: `appointments.starts_at` — quando o atendimento aconteceu
— e `users.created_at`, que mantém fora do snapshot o cliente cadastrado depois da data. Ambos por
`<= <data>T23:59:59` (`FeatureSourceRepository::cut`). Esse é o teto; as features de 365 dias têm
também um piso, `subDays(364)->startOfDay()`, para que a janela feche exatamente 365 dias contando o
próprio dia do corte. Fora do SQL, `birth_date` também é comparado contra a data de corte, no cálculo
da faixa etária. Todo o resto é lido no valor que tem **agora**:

- **`status`** — os agregados de conclusão contam `status = completed` pelo valor atual. Um
  atendimento de janeiro marcado como concluído só em março aparece como concluído em qualquer
  snapshot de janeiro materializado a partir de março, e não aparecia num materializado em fevereiro.
- **`price`** — a receita usa o valor atual da linha. `appointments.price` já é um retrato do preço
  no momento do agendamento, então mexer no catálogo não move nada. Hoje **nenhum endpoint edita esse
  campo**, e por isso a deriva é teórica: viria de escrita direta no banco ou de uma feature futura de
  correção de valor, que mudaria retroativamente o `revenue_365d` e o `avg_ticket_365d` de todo
  snapshot reprocessado.
- **`procedure_id`** — o repertório e a contagem de procedimentos distintos seguem o procedimento
  atualmente vinculado, não o que estava vinculado na época.
- **exclusão** — `Appointment` usa `SoftDeletes`, então o escopo global tira os excluídos. Um
  agendamento apagado hoje **desaparece** do snapshot de ontem quando ele for remontado.
- **`birth_date`** — a faixa etária é calculada com a data de nascimento cadastrada hoje, contra a
  data de corte. Correção de cadastro reescreve a faixa de todos os snapshots reprocessados.
- **quem é cliente** — a elegibilidade sai de `users.clinic_id` e do pivô de papéis do Spatie
  (`roles.name = 'client'`, `roles.guard_name = 'api'`, o `model_type` do morph e o *team key* do
  pivô apontando para a mesma clínica), tudo no estado de hoje
  (`FeatureSourceRepository::clientsOf`). Quem perdeu
  o papel `client` ou mudou de clínica **some** do snapshot de uma data passada ao ser remontado — o
  mesmo efeito do soft delete acima, e o de maior alcance, porque leva o vetor inteiro junto.

Como o `upsertForDate` grava por `(clinic_id, client_id, feature_date)`, rodar
`ml:build-features --date=<passado>` **sobrescreve** o snapshot daquela data com a leitura de hoje.
Snapshot já gravado não muda sozinho; quem muda é o reprocesso.

Os filtros de LGPD são lidos no estado atual pelo mesmo mecanismo, mas ali a consequência é a que se
quer: pela decisão de base legal adotada nesta task — uso coberto pelo atendimento, sem campo de
consentimento —, o recorte é `users.anonymized_at` e as solicitações do tipo `deletion` em qualquer
status. Esse filtro, porém, só impede **gerar** vetor novo. O que já está gravado é apagado por outro
caminho: executar a solicitação de exclusão purga a feature store do titular dentro da mesma
transação da anonimização (`DataSubjectRequestService::executeAnonymization` →
`FeatureSnapshotRepository::purgeForClient`), em hard delete, porque snapshot é dado derivado e não
tem retenção legal própria como o prontuário.

Os dois caminhos são necessários. Sem a purga, o último snapshot anterior à exclusão seguiria sendo
servido pela rota interna por tempo indeterminado — nada reprocessa data passada automaticamente, já
que o agendamento só materializa o dia anterior e `--date` é manual.

Essa decisão de base legal é **desta task** e está registrada aqui, não no
[Privacidade e LGPD](07-lgpd-privacidade.md) — aquele documento trata da retenção do prontuário e da
anonimização do titular, e é o lugar certo para entender o que `anonymized_at` significa, não para
procurar o fundamento do uso analítico.

### Por que não reconstruímos o estado histórico

Reconstruir `status`, `price` e `procedure_id` na data pelo `activity_log` foi avaliado e descartado.
O log usa `logOnlyDirty` — só registra o campo que mudou, então a série é esparsa e recuperar um
valor exige varrer de trás para frente até a última alteração daquele campo — e tem retenção própria,
ou seja, para trás de certo ponto simplesmente não existe. Um backfill longo produziria features
*piores* que a aproximação: erradas em parte do período e certas em outra, sem sinal de qual é qual.
A aproximação é uniforme e documentada; a reconstrução seria silenciosamente heterogênea.

**Consequência prática para quem treina modelo:** só compare snapshots materializados na mesma
rodada. Misturar uma janela materializada em março com outra materializada em setembro mistura dois
estados do banco, e o modelo lê essa diferença como se fosse sinal.

## As rotas internas

### O vetor por cliente

```
GET /api/internal/feature-store/clients/{client}?feature_date=YYYY-MM-DD
Authorization: Bearer <ML_FEATURE_STORE_TOKEN>
X-Tenant-Id: <clinic_id>
```

Resposta `200`, **sem o envelope `data`** do resto da API:

```json
{
  "tenant_id": "01a0...",
  "client_id": "01a0...",
  "feature_date": "2026-09-15",
  "feature_version": "v3",
  "history_days": 612,
  "values": {"appointments_count_lifetime": 12, "age_band_years": 25}
}
```

A exceção ao envelope é do consumidor, não capricho: ele valida o corpo no topo contra um modelo
Pydantic, e um nível a mais faria toda resposta virar "fora do contrato". Pelo mesmo motivo `values` é
serializado como **objeto** — um mapa vazio em PHP sairia como `[]`, e o consumidor espera `dict`.

Sem `feature_date`, a resposta é o snapshot **vigente**: o mais recente já materializado. Com data, é
o vigente *naquela* data — o mais recente com `feature_date <= corte`, e não apenas a data exata. É o
que mantém a leitura funcionando quando o job de madrugada atrasa ou pula um dia: o consumidor recebe
features defasadas, com a `feature_date` real no corpo para decidir o que fazer, em vez de um `404`
que o faria tratar cliente conhecido como cliente novo.

A consulta é por **data**, não por versão: numa virada de `feature_version`, cliente que ainda não foi
rematerializado continua devolvendo o vetor antigo como vigente, e o consumidor só percebe olhando o
campo no corpo. Quem virar a versão precisa rematerializar o histórico que ainda será servido, ou
aceitar conscientemente uma rodada de scoring com vetores de versões misturadas.

| Situação | Status | Como o serviço de ML lê |
|---|---|---|
| Snapshot encontrado | `200` | Vetor |
| Cliente sem snapshot nesta clínica | `404` | `ClientNotFoundError` — cliente desconhecido |
| `client_id` fora do formato UUID | `404` | idem (não casa a rota) |
| Sem bearer, bearer errado, ou token não configurado | `401` | Indisponibilidade |
| `X-Tenant-Id` ausente ou malformado | `422` | Indisponibilidade |
| `feature_date` futura ou fora de `YYYY-MM-DD` | `422` | Indisponibilidade |
| Teto de requisições estourado | `429` | Indisponibilidade |

**`404` é o único status que o consumidor traduz como "sem dados".** Todo o resto ele trata como
feature store indisponível — o que é a leitura certa, mas significa que transformar um `404` em `422`
muda o comportamento do modelo, não só a mensagem.

### O agregado de propensão por faixa etária

```
GET /api/internal/feature-store/procedure-propensity?age_band=35-44&feature_date=YYYY-MM-DD
Authorization: Bearer <ML_FEATURE_STORE_TOKEN>
X-Tenant-Id: <clinic_id>
```

Resposta `200`, também **sem o envelope `data`**:

```json
{
  "tenant_id": "01a0...",
  "age_band": "35-44",
  "feature_date": "2026-09-19",
  "feature_version": "v3",
  "sample_size": 128,
  "procedures": [
    {
      "procedure_id": "01a0...",
      "procedure_name": "Limpeza de Pele",
      "share": 0.62,
      "min_age": 18,
      "max_age": null
    }
  ]
}
```

Os dois parâmetros são opcionais. **Sem `age_band`**, o agregado é da clínica inteira e o campo volta
literalmente `null` — é a base para quando a faixa não alcança amostra suficiente do lado de quem
recomenda. O agregado geral inclui cliente sem idade conhecida, que por definição fica fora de toda
faixa.

O `share` é a fração de clientes da coorte que **já realizaram** aquele procedimento, com denominador
igual ao `sample_size` devolvido, arredondado em quatro casas para o corpo ser idêntico entre chamadas
iguais. Procedimento que ninguém da coorte realizou não entra na lista: o repertório do vetor é
esparso, e a lista descreve o que aconteceu, não o catálogo. A ordem é por `share` decrescente, com
empate caindo na ordem alfabética.

O agregado **não é calculado a partir de `appointments`**: ele é derivado dos snapshots já
materializados. A vigência aqui é **da clínica**, e não do cliente: resolve-se a data mais recente
com `feature_date <= corte` entre todos os snapshots da clínica, e a coorte é o conjunto materializado
exatamente nessa data. É diferente da rota por cliente, que pega o snapshot mais recente **daquele**
cliente — e a diferença aparece justamente no caso da limitação registrada abaixo: cliente cujo último
snapshot é anterior à data vigente da clínica continua sendo servido individualmente, mas fica fora
da coorte.

Derivar dos snapshots garante duas coisas: reprodutibilidade (mesma data pedida, mesmo corpo) e
ausência de vazamento temporal, já que o corte está embutido no vetor. A `feature_version` devolvida é
a da linha escrita mais recentemente do conjunto, não uma verificação de que o conjunto é homogêneo,
e muito menos uma promessa de casar com a versão do snapshot de um cliente específico. Conferir se as
duas versões batem é papel do consumidor, e é o que ele faz antes de usar o agregado.

`min_age` e `max_age` são a restrição clínica declarada no catálogo, e viajam em cada item para quem
recomenda não precisar de uma segunda consulta. Os três estados são: os dois nulos, restrição **não
declarada**; `min_age` preenchido com `max_age` nulo, mínima **sem teto**; os dois preenchidos, faixa
fechada. Procedimento inativo aparece com o mesmo `share`, porque inatividade é decisão comercial do
presente e o agregado descreve o passado; excluído (soft delete) não aparece.

| Situação | Status | Como o serviço de ML lê |
|---|---|---|
| Agregado encontrado | `200` | Propensão da coorte |
| Faixa sem nenhum cliente na data | `404` | Sem base |
| Clínica sem nenhum snapshot na data | `404` | Sem base |
| `age_band` fora do enum | `422` | Indisponibilidade (divergência de configuração) |
| Sem bearer, bearer errado, ou token não configurado | `401` | Indisponibilidade |
| `X-Tenant-Id` ausente ou malformado | `422` | Indisponibilidade |
| `feature_date` futura ou fora de `YYYY-MM-DD` | `422` | Indisponibilidade |
| Teto de requisições estourado | `429` | Indisponibilidade |

O teto do `429` é **compartilhado** pelas rotas internas: o limitador é por tenant e por IP, não
por rota. Como o consumidor chama o agregado junto do snapshot a cada recomendação, o número efetivo
de pacientes por minuto é, no melhor caso, metade do valor configurado em
`ml.internal_rate_limit_per_minute` — e um terço quando a faixa não alcança a amostra mínima e ele
ainda busca o agregado geral.

**Armadilha de encoding:** a faixa `65+` precisa ir percent-encoded (`age_band=65%2B`). Sem isso o `+`
chega como espaço, o rótulo não casa o enum e a resposta é `422`. É a única faixa com esse caractere.

**O eco do `tenant_id` aqui é do header recebido, byte a byte**, sem canonizar caixa nem aparar
espaço. Isso diverge da rota por cliente, que ecoa a coluna `clinic_id`, ou seja, o valor já
normalizado pelo Postgres, que devolve UUID em caixa baixa. Ecoar o recebido é o que permite ao
consumidor conferir identidade por igualdade estrita sem depender da representação do banco.

O consumidor confere a identidade nas **duas** rotas por igualdade estrita: o agregado passa por
`_require_matching_aggregate`, que compara `tenant_id` e `age_band` pedidos contra os recebidos, e o
snapshot por cliente, por `require_matching_identity`. Divergência vira `502` dos dois lados. O que
mantém o agregado sempre íntegro é justamente devolver o valor recebido; a rota por cliente, que
devolve a coluna normalizada, é a que pode recusar a própria resposta diante de um UUID em caixa
alta, e é ela que precisa ser corrigida para o comportamento desta, não o contrário.

**Limitação conhecida.** O consumidor recusa com `502` quando a `feature_date` do agregado é posterior
à do snapshot do cliente. Isso acontece de forma legítima com cliente que deixou de ser materializado
(anonimizado ou com pedido de exclusão): o snapshot dele congela numa data antiga enquanto o agregado
da clínica avança. Não há tratamento hoje, e vale registrar antes de concluir que a fonte está
quebrada.

### As sequências de procedimento

```
GET /api/internal/feature-store/procedure-sequences?procedure_id=<uuid>&age_band=35-44&feature_date=YYYY-MM-DD
Authorization: Bearer <ML_FEATURE_STORE_TOKEN>
X-Tenant-Id: <clinic_id>
```

Resposta `200`, **sem o envelope `data`**:

```json
{
  "tenant_id": "01a0...",
  "age_band": "35-44",
  "procedure_id": "01a0...",
  "procedure_name": "Limpeza de Pele",
  "feature_date": "2026-09-22",
  "feature_version": "v3",
  "horizon_days": 180,
  "cohort_size": 42,
  "band_size": 310,
  "next_procedures": [
    {
      "procedure_id": "01a0...",
      "procedure_name": "Peeling",
      "patients_count": 17,
      "band_count": 58,
      "days_p25": 21.0,
      "days_median": 30.5,
      "days_p75": 44.0,
      "min_age": 18,
      "max_age": null
    }
  ]
}
```

`procedure_id` é obrigatório; `age_band` e `feature_date` são opcionais e se comportam como no
agregado de propensão: sem faixa, a linha é a do geral e o campo volta `null`; a faixa é o rótulo de
`AgeBand`, com a mesma armadilha do `65+`. O `tenant_id` é o eco do header, como no agregado.

**A data vigente é a do snapshot**, não a última em que o procedimento teve sequência: resolve-se a
data mais recente com `feature_date <= corte` entre os snapshots da clínica
(`FeatureSnapshotRepository::vigentDate`, a mesma resolução do agregado) e busca-se a linha naquela
data exata. Se o procedimento não tem linha nela, a resposta é `404`, mesmo que exista linha numa data
anterior. Snapshot e sequências são gravados na mesma transação, então cair para uma data anterior
serviria uma coorte que a materialização mais recente já descartou.

Consequência operacional: datas materializadas **antes** de as sequências existirem têm snapshot e
não têm sequência, e respondem `404` até serem rematerializadas. A primeira execução do job resolve a
data vigente, que é a do dia anterior; histórico só com `ml:build-features --date=<passado>`.

O mesmo vale para a virada de `feature_version`: a data materializada na versão anterior continua
nela até ser refeita, e o ML na `age-band-sequence-0.3.0` recusa com `502` toda sequência que não é
`v3`. Como a chave única não tem a `feature_version`, refazer a data troca a linha antiga pela nova, e
a mesma data não guarda as duas. O deploy do backend refaz a data vigente sozinho
(`ml:build-features --stale-only`, em [O job](#o-job)); datas anteriores só com `--date`.

Nome, `min_age` e `max_age` vêm do catálogo **na hora da consulta**, com a mesma semântica do agregado
de propensão. X fora do catálogo da clínica (inexistente, de outra clínica ou excluído) responde
`404`; Y fora do catálogo sai da lista, e o resto dela fica na ordem em que foi gravada.

A `feature_version` devolvida é a gravada na linha, que é a do snapshot do mesmo dia. Conferir que ela
bate com a do snapshot do cliente é papel do consumidor, como no agregado.

| Situação | Status | Como o serviço de ML lê |
|---|---|---|
| Sequência encontrada | `200` | Coorte e transições |
| `procedure_id` fora do catálogo da clínica | `404` | Sem base |
| Clínica sem nenhum snapshot na data | `404` | Sem base |
| Sem linha para (procedimento, faixa) na data vigente | `404` | Sem base |
| `procedure_id` ausente ou fora do formato UUID | `422` | Indisponibilidade |
| `age_band` fora do enum | `422` | Indisponibilidade (divergência de configuração) |
| Sem bearer, bearer errado, ou token não configurado | `401` | Indisponibilidade |
| `X-Tenant-Id` ausente ou malformado | `422` | Indisponibilidade |
| `feature_date` futura ou fora de `YYYY-MM-DD` | `422` | Indisponibilidade |
| Teto de requisições estourado | `429` | Indisponibilidade |

### As unidades de avaliação

```
GET /api/internal/feature-store/evaluation-units?feature_date=YYYY-MM-DD
Authorization: Bearer <ML_FEATURE_STORE_TOKEN>
X-Tenant-Id: <clinic_id>
```

Consumida pelo script offline do serviço de ML que mede o hit@3 do próximo procedimento, nunca pelo
caminho de recomendação. Resposta `200`, **sem o envelope `data`**:

```json
{
  "tenant_id": "01a0...",
  "feature_date": "2026-04-01",
  "feature_version": "v3",
  "horizon_days": 180,
  "suppressed": false,
  "units": [
    {
      "unit_id": "9c1ad6cc-da60-474f-a4e1-0fd7629e29ed",
      "history_days": 412,
      "values": {"age_band_years": 35.0, "procedure_<uuid>_days_since_last": 20.0, "procedure_<uuid>_count_lifetime": 3.0},
      "outcome_procedure_ids": ["01a0...", "01a0..."]
    }
  ]
}
```

`feature_date` é **obrigatório**, e a data é a de corte T. Diferente das rotas irmãs, não há
vigência: a rota lê os snapshots da clínica com `feature_date` **exatamente** igual a T
(`FeatureSnapshotRepository::onDate`), para que os `values` batam com as sequências e a propensão que
o consumidor pede com o mesmo `feature_date`. A materialização em T vem de
`ml:build-features --date=T`. Sem nenhum snapshot da clínica em T, a resposta é `404`, mesmo que haja
snapshot numa data anterior.

**Quem é unidade:** a paciente com snapshot em T, com ao menos um atendimento concluído até o corte
(`starts_at <= T 23:59:59`, o mesmo de `FeatureSourceRepository::completedUpTo`) e com ao menos um
atendimento concluído depois do corte e dentro do horizonte: data do atendimento até
T + `horizon_days`, inclusive, consultada como `starts_at < (T + horizon_days + 1) 00:00` para usar o
índice `(clinic_id, status, starts_at)`.
Atendimento não concluído (pendente, cancelado, falta) não conta de lado nenhum. O horizonte é o
`ProcedureSequenceMaterializationService::HORIZON_DAYS`, o mesmo das sequências.

- **`values`, `history_days` e `feature_version`** são **lidos** do snapshot persistido, nunca
  recalculados: saem idênticos ao vetor da rota por cliente naquela data. A `feature_version` do topo
  é a da linha escrita por último entre os snapshots da clínica em T, como no agregado de propensão.
- **`outcome_procedure_ids`** são os `procedure_id` distintos concluídos no **primeiro dia** (data
  UTC) em que a paciente voltou depois de T, em ordem crescente de `procedure_id`. O desfecho sai de
  uma consulta só por bloco de até 1000 pacientes (`FeatureSourceRepository::firstReturnProcedures`),
  que não depende das estatísticas do planner (ver abaixo), e os snapshots são lidos por página.
- **Pseudonimização:** `unit_id` é um UUID v4 aleatório gerado a cada resposta, sem relação com o
  `client_id`, nem hash dele. As unidades saem embaralhadas (`Arr::shuffle`, com o `Randomizer` do
  PHP), para que nem o id nem a posição liguem respostas de cortes diferentes. Não sai nome, CPF,
  nascimento, data absoluta nem `client_id`.
- **Piso de privacidade:** com menos unidades que `ml.evaluation_min_units`
  (`ML_EVALUATION_MIN_UNITS`, padrão 10, o mesmo valor do `ML_PROPENSITY_MIN_DISCLOSURE_SAMPLE` do
  serviço de ML), a resposta é `200` com `units: []` e `suppressed: true`, sem a contagem. O campo diz
  só que houve entre uma unidade e o piso, o que é agregado, não pessoa. Clínica materializada em T
  sem nenhuma unidade responde `units: []` com `suppressed: false`: fora do piso, `suppressed` é
  sempre `false`, e é isso que deixa o relatório separar "sem unidade" de "suprimida".
- **A janela precisa ter fechado:** T + `horizon_days` depois de hoje é `422`. Antes disso, quem
  ainda vai voltar dentro do horizonte apareceria como quem não voltou. A regra é a `Rule`
  `OutcomeWindowClosed`, com "hoje" no fuso da aplicação (ver [Fuso horário](#fuso-horário)).
- O `tenant_id` é o eco do header, byte a byte, como no agregado.

| Situação | Status | Como o serviço de ML lê |
|---|---|---|
| Clínica materializada em T | `200` | Unidades, vazias ou suprimidas conforme `suppressed` |
| Clínica sem snapshot com `feature_date == T` | `404` | Aborta a avaliação daquele corte |
| `X-Tenant-Id` de outra clínica, sem snapshot em T | `404` | idem |
| `feature_date` ausente, fora de `YYYY-MM-DD`, ou com T + `horizon_days` depois de hoje | `422` | Indisponibilidade |
| `X-Tenant-Id` ausente ou malformado | `422` | Indisponibilidade |
| Sem bearer, bearer errado, ou token não configurado | `401` | Indisponibilidade |
| Teto de requisições estourado | `429` | Indisponibilidade (balde compartilhado) |

**Limitação: viés de seleção.** O status do atendimento e a exclusão ou anonimização da titular são
lidos no estado de **hoje**, não no de T. Um atendimento concluído e depois cancelado sai do desfecho,
e a titular excluída depois de T some da avaliação junto com o snapshot dela. Isso não vaza dado
futuro para as features, que são as gravadas em T, mas enviesa a amostra avaliada. Como a rota de
propensão, ela não confere módulo nem acesso da clínica na leitura: a garantia é a materialização só
existir para clínica servida.

#### Por que o desfecho não depende das estatísticas do planner

O desfecho é **uma varredura** dos atendimentos concluídos das pacientes do bloco, da clínica, com
`starts_at` antes de (T + `horizon_days` + 1) 00:00, sem limite inferior. Sobre ela, duas janelas
por paciente (`partition by client_id`) respondem às duas perguntas de uma vez:

- `bool_or(starts_at <= T 23:59:59)`: ela tem histórico concluído até o corte?
- `min(starts_at::date) filter (where starts_at > T 23:59:59)`: qual é o primeiro dia de retorno?

A consulta de fora fica com as linhas depois do corte, de paciente com histórico, cujo dia é o
primeiro dia de retorno, e devolve os pares `(client_id, procedure_id)` distintos e ordenados. O
`clinic_id` está no único predicado de clínica da consulta: histórico em outra clínica não entra na
varredura, então não faz unidade.

Não há junção nem semi-junção, e é isso que tira a dependência das estatísticas: o planner não tem
ordem de junção nem estratégia de laço para errar. O plano é sempre uma leitura por índice, uma
ordenação por paciente e a agregação de janela. Com estatísticas, o planner troca a leitura por índice
por um bitmap sobre `(clinic_id)`, com o mesmo formato e o mesmo tempo.

**Custo por bloco.** O índice `(clinic_id, status, starts_at)` só filtra a clínica, o status e o fim
do horizonte; o `client_id = ANY(...)` do bloco fica no `Filter`. Cada bloco relê, portanto, **todo**
o histórico concluído da clínica até T + `horizon_days`, e o custo da rota é da ordem de
blocos × atendimentos concluídos da clínica nesse intervalo, não do tamanho do bloco. A leitura da
clínica inteira por bloco não é nova: a semi-junção com o histórico até T da consulta anterior
(`completedUpTo`) já fazia o mesmo.

O que foi medido e o que não foi: as três clínicas sintéticas cabem num bloco só (a maior, Alfa, tem
601 pacientes com snapshot em T), então a medição abaixo cobre um bloco por clínica. Nenhuma clínica
com mais de 1000 pacientes elegíveis, e por isso com mais de um bloco, foi medida.

A consulta que estava no código antes desta forma dependia das estatísticas, e uma alternativa
experimentada durante a implementação também:

- **Dois agregados juntados**, a consulta anterior (o `min` do dia de retorno por paciente e a lista dos retornos, cada
  um com o `IN` do bloco e uma semi-junção com o histórico até T, juntados por
  `(client_id, return_day)`). Sem estatísticas, o planner estimava uma linha em cada lado e escolhia
  laço aninhado entre os agregados: cerca de 100 s para as três clínicas sintéticas, contra 0,08 s
  depois de um `ANALYZE`.
- **Uma varredura com `EXISTS` correlacionado** para o histórico até T, alternativa descartada na
  implementação, que nunca chegou ao código. Sem estatísticas, o
  `EXISTS` vira um *nested loop semi join* que relê pelo índice `(clinic_id, status, starts_at)`
  todo o histórico concluído da clínica para cada retorno e descarta pelo `client_id`. Na Alfa:
  861 retornos × 1062 atendimentos de histórico, 913.737 linhas descartadas, 863.972 buffers e
  176 ms. O tempo cresce com o quadrado do tamanho da clínica.

**Medição sem estatísticas** (banco local, Postgres 17; `migrate:fresh --seed`, autovacuum
desligado nas tabelas lidas, `MlEvaluationHistorySeeder`, `ml:build-features --date=T`, `pg_stats`
vazio e `reltuples = -1` em `appointments`, `users`, `procedures` e `model_has_roles` antes da
chamada), rota inteira chamada por `curl` dentro do contêiner:

| Clínica sintética | Unidades | Tempo da rota |
|---|---|---|
| Alfa | 376 | 0,076 s |
| Beta | 269 | 0,079 s |
| Gama | 18 | 0,058 s |

O `EXPLAIN (ANALYZE, BUFFERS)` da consulta do desfecho na Alfa (bloco de 601 pacientes), sem
estatísticas. A lista do `IN` e o `clinic_id` foram abreviados, e as linhas de buffer intermediárias
e de memória da ordenação final, omitidas:

```text
Unique  (cost=9.87..9.93 rows=1 width=32) (actual time=3.668..5.897 rows=416 loops=1)
  Buffers: shared hit=3918
  ->  Incremental Sort  (cost=9.87..9.92 rows=2 width=32) (actual time=3.668..5.841 rows=416 loops=1)
        Sort Key: outcome.client_id, outcome.procedure_id
        Presorted Key: outcome.client_id
        ->  Subquery Scan on outcome  (cost=9.81..9.86 rows=1 width=32) (actual time=3.436..5.743 rows=416 loops=1)
              Filter: (outcome.has_history AND (outcome.starts_at > '2026-04-19 23:59:59'::timestamp without time zone) AND (outcome.return_day = outcome.first_day))
              Rows Removed by Filter: 3674
              ->  WindowAgg  (cost=9.81..9.85 rows=1 width=49) (actual time=3.432..5.466 rows=4090 loops=1)
                    ->  Sort  (cost=9.81..9.82 rows=1 width=40) (actual time=3.421..3.639 rows=4090 loops=1)
                          Sort Key: appointments.client_id
                          Sort Method: quicksort  Memory: 320kB
                          ->  Index Scan using appointments_clinic_status_starts_at_index on appointments  (cost=1.78..9.80 rows=1 width=40) (actual time=0.060..2.231 rows=4090 loops=1)
                                Index Cond: ((clinic_id = '…'::uuid) AND ((status)::text = 'completed'::text) AND (starts_at < '2026-10-17 00:00:00'::timestamp without time zone))
                                Filter: ((deleted_at IS NULL) AND (client_id = ANY ('{…}'::uuid[])))
                                Rows Removed by Filter: 50
Planning Time: 0.369 ms
Execution Time: 5.940 ms
```

Mesmo com a estimativa de uma linha onde há 4090, o formato do plano não muda. Não há índice novo:
o `(clinic_id, status, starts_at)` já serve à varredura, e a parte que ele não filtra (o `IN` do
bloco) é descartada na mesma leitura. O `EvaluationUnitsWithoutPlannerStatisticsTest` apaga as
estatísticas dentro da transação do teste e chama a rota para as três clínicas com
`statement_timeout` de 2 s, que limita cada consulta da rota, não a rota inteira: o tempo da rota
inteira é o da tabela acima.

O teste exige **superusuário do Postgres**, porque apaga linhas de `pg_statistic` e altera
`pg_class`. O Sail cria o usuário do banco (`DB_USERNAME`, padrão `sail`) como `POSTGRES_USER` da
imagem, que é superusuário, e o CI faz o mesmo (`POSTGRES_USER=sail` no `docker run` do
`.github/workflows/ci.yml`). Rodado com um usuário sem esse privilégio, o teste falha por permissão
negada, não por desempenho.

#### Medição local com histórico sintético

O banco de desenvolvimento não tem histórico para uma T com a janela de 180 dias fechada, e a
produção também não terá antes de abril de 2027. Para o serviço de ML medir o hit@3 contra o
baseline, o `MlEvaluationHistorySeeder` gera um histórico **sintético**. Ele **não representa
clínica real**: nomes, e-mails (`*.ml-sintetico.test`), CNPJs e atendimentos são inventados, e as
clínicas levam "Seed sintético ML — … (não representa clínica real)" no nome.

```bash
sail artisan db:seed --class=MlEvaluationHistorySeeder   # imprime a T e o tenant_id de cada clínica
sail artisan ml:build-features --date=<T>                 # ou --clinic=<tenant_id>, uma por vez
# no serviço de ML, apontando para este backend:
ML_FEATURE_STORE_URL=… ML_FEATURE_STORE_TOKEN=… poetry run python -m app.evaluation \
  --feature-date <T> --tenant-id <alfa> --tenant-id <beta> --tenant-id <gama>
```

O comando do ML é o previsto no plano do serviço de ML (ADR 0021) e ainda não existe lá: confira o
README do ML antes de rodar.

O que o seeder entrega:

- **T = hoje − 200 dias**, com o histórico começando cerca de 540 dias antes de T e retornos até
  T + 195. Assim, a regra `OutcomeWindowClosed` aceita a T, e as sequências têm transições de
  sobra antes dela.
- **Três clínicas** com o plano Premium, que inclui a `predictive_analytics`, por assinatura manual
  e com acesso ativo, para que o `ml:build-features` as materialize:
  - **Alfa e Beta** têm centenas de unidades cada. Nas faixas 25-34 e 35-44, a coorte da maioria
    dos procedimentos X tem 20 pacientes ou mais;
  - **Gama** tem 18 unidades, entre o piso da rota (10) e o mínimo que o ML avalia (30), para
    exercitar o "sem avaliação".
- **Sem comissão.** As três clínicas nascem com `uses_commission=false`, porque o seeder grava os
  atendimentos em lote, sem passar pelo `CommissionService`, e não há comissão a mostrar. O
  faturamento dos relatórios financeiros continua vindo dos atendimentos concluídos, e o lucro
  líquido fica igual ao bruto.
- **Sinal e ruído.** Cada procedimento tem um sucessor preferido, que muda conforme a faixa etária
  (abaixo ou a partir dos 35 anos). A paciente segue esse sucessor em 60% das visitas; nas outras,
  o procedimento é sorteado pela popularidade da clínica. Cerca de 10% das pacientes não têm data
  de nascimento, o que exercita o `missing_age` e o recuo ao geral. As faixas 18-24 e 55-64 ficam
  pequenas de propósito, para cair no recuo. Também há:
  - cancelamentos e faltas;
  - cancelamentos dentro do horizonte e visitas logo depois dele, que não são retorno;
  - pacientes que só chegam depois de T e por isso não são unidade.
- **Determinismo.** Os sorteios e os UUIDs saem de geradores com semente fixa. Rodado sobre um
  banco recriado no mesmo dia, o seeder devolve os mesmos `tenant_id` e as mesmas contagens. As
  datas andam com o relógio, porque são relativas a hoje.

O `MlEvaluationHistorySeeder` fica **fora** do `DatabaseSeeder` e recusa, com erro e sem gravar
nada, rodar em produção ou rodar de novo quando as clínicas sintéticas já existem. Para gerar outra vez, recrie o banco com
`migrate:fresh`. Ele não roda `ANALYZE` no fim: a rota de unidades de avaliação chamada logo depois,
antes do autovacuum, responde no mesmo tempo que com as estatísticas (ver "Por que o desfecho não
depende das estatísticas do planner").

Não há paciente com atendimento concluído até T e sem procedimento no snapshot:
`appointments.procedure_id` é obrigatório, então todo atendimento concluído gera chave de
procedimento.

#### Histórico sintético de demonstração

A análise preditiva só responde com dado quando a clínica tem histórico: 90 dias de relação por
paciente, 30 pacientes na faixa e 20 ocorrências na sequência. Para demonstrá-la numa clínica
existente, o `demo:seed-ml-history <cnpj> [--force]` grava nela um histórico sintético pelo
`MlDemoHistorySeeder`. A geração (procedimentos, sucessores, faixas, agenda e sorteios) é a mesma
do seeder de avaliação, num gerador compartilhado (`database/seeders/Support/SyntheticMlHistory.php`).
O que muda:

- **Clínica existente.** O comando acha a clínica pelo CNPJ e recusa a que não tem a
  `predictive_analytics` no plano ou o acesso de leitura (a mesma regra do `ml:build-features`,
  `FeatureStoreBuildService::serves`). Não cria clínica, não mexe na assinatura nem no
  `uses_commission`, e não grava comissão.
- **Ancorado em hoje.** Cada paciente tem a primeira visita entre 120 e 540 dias atrás, e as
  seguintes a cada 25 a 100 dias, até dois dias atrás. Não há atendimento de hoje em diante nem
  `pending`, então nenhum lembrete sai para elas. A idade é calculada na data de hoje.
- **Volume.** 3 profissionais, 8 procedimentos e 600 pacientes, `Paciente sintética Demo NNNN`, com
  e-mail `paciente-NNNN@demo.ml-sintetico.test`.
- **Equipe sem login.** As profissionais (`Profissional Demo N (sintética)`,
  `profissional-N@demo.ml-sintetico.test`) têm perfil profissional e papel `professional`, mas
  `password` nulo: não autenticam.
- **Roda em produção.** Sem `--force`, pede uma confirmação, em qualquer ambiente. Os e-mails são
  fixos e únicos no banco, então o histórico cabe numa clínica só: com eles já gravados, o comando
  recusa sem gravar nada. Não há purge.
- **Semente própria**, diferente da do seeder de avaliação, para os ids não colidirem quando os dois
  rodam no mesmo banco.

Depois, o `ml:build-features --clinic=<clinic_id>` impresso pelo comando materializa a data de
ontem, sem esperar o job da madrugada. Roteiro na VPS: `docs/deploy.md`, seção 14.10.

### Onde o "não encontrado" é decidido

Os quatro serviços das rotas internas — `FeatureStoreQueryService`, `ProcedurePropensityService`,
`ProcedureSequenceQueryService` e `EvaluationUnitsService` — lançam `ModelNotFoundException` quando não
há o que devolver, como o resto da API. O Laravel a converte em `NotFoundHttpException`, que o handler de `bootstrap/app.php`
entrega como `404` com `code: NOT_FOUND`. Os
controllers (`FeatureSnapshotController`, `ProcedurePropensityController`,
`ProcedureSequenceController`, `EvaluationUnitsController`) só validam pelo FormRequest, delegam e devolvem o Resource.

### Autenticação e por que a rota sai do grupo `api`

Quem chama é um processo, não uma sessão: a credencial é um token de serviço
(`config('ml.internal_token')` ← `ML_FEATURE_STORE_TOKEN`, o mesmo valor dos dois lados), comparado
com `hash_equals` para que a resposta não vire oráculo do prefixo correto. Token não configurado
**recusa tudo** — falhar fechado é deliberado, já que um default vazio que casasse com header ausente
abriria o vetor de qualquer cliente a quem alcançasse a porta. Os três caminhos de recusa devolvem
resposta indistinguível.

A rota é registrada pelo `then:` do `withRouting` (`bootstrap/app.php`), num grupo `internal` que tem
só o `ForceJsonResponse` — e **não** pelo grupo `api`. O motivo é concreto: no grupo `api` o
`SetPermissionTeamId` resolve o guard Passport em toda requisição e o `TokenGuard`, ao não reconhecer
o bearer de serviço, **apaga o header `Authorization`** e reporta uma `OAuthServerException`. O token
chegaria vazio ao middleware que deveria conferi-lo, e cada leitura do serviço de ML viraria ruído no
Sentry.

O teto de requisições (`ML_INTERNAL_RATE_LIMIT_PER_MINUTE`, por tenant e por IP) vem **depois** da
conferência do token: o `401` não consome balde. Com o teto na frente, uma rajada de token inválido
com o `X-Tenant-Id` de uma clínica esgotava o balde dela e derrubava a leitura legítima do ML para
essa clínica. A tentativa de adivinhar o segredo fica sem teto nesta camada; o que a contém é o
alcance: a rota só é servida pelo listener 8080 do nginx, que não é publicado e que só se alcança de
dentro da pilha, pelas redes `internal` e `backend` ([`../deploy.md`](../deploy.md), seção 14.5).

### Isolamento de tenant

Sem usuário autenticado no guard `api`, a trait `HasTenantScope` é **no-op** — ela não filtra nada
nesta rota. O `clinic_id` vem do header `X-Tenant-Id` e é aplicado **explicitamente** na consulta,
repassado como argumento de `FeatureStoreQueryService` até
`FeatureSnapshotRepository::vigentForClient`. Ele **nunca** vem do payload.

É o ponto mais delicado do módulo: aqui não há rede de segurança automática, só teste. O da rota por
cliente está em `tests/Feature/FeatureStore/FeatureStoreShowTest.php` — snapshot da clínica A, token
válido, header da clínica B, esperando `404`; o do agregado, em
`tests/Feature/FeatureStore/ProcedurePropensityShowTest.php`, onde nem a coorte nem o catálogo da
outra clínica podem aparecer na resposta; e o das sequências, em
`tests/Feature/FeatureStore/ProcedureSequenceShowTest.php`, com o procedimento e a linha de outra
clínica respondendo `404`; e o das unidades de avaliação, em
`tests/Feature/FeatureStore/EvaluationUnitsShowTest.php`, com o header de outra clínica respondendo
`404` sem nenhuma unidade dela. `FeatureSnapshotRepositoryTest.php` e `ProcedurePropensityServiceTest.php`
cobrem a mesma regra um nível abaixo.
Ver [Multi-tenancy](02-multi-tenancy.md).

### Fuso horário

Tanto a materialização quanto a recusa de data futura resolvem "hoje" no fuso da aplicação
(`config('app.timezone')`, hoje `UTC`). O serviço de ML envia o `date.today()` do processo dele. As
duas pontas em UTC é **premissa, não coincidência**: um consumidor rodando em fuso adiantado pediria,
na virada do dia, uma data que aqui ainda é futuro, e levaria `422` — que o gateway traduz como
indisponibilidade, não como "sem dados". Mudar o fuso de qualquer um dos lados exige revisitar esta
regra.

### Fora da spec OpenAPI

As rotas internas são excluídas da documentação gerada (`config/scribe.php`,
`exclude: ['api/internal/*']`) porque são contrato serviço-a-serviço, e a spec versionada é o que o
frontend lê. Como consequência, o `OpenApiSpecTest` cobra o invariante de cobertura apenas para rota
**pública**: ele ignora `api/internal/*` e continua cobrando todo o resto de `api/*` — inclusive o
que está fora do prefixo versionado, como `/api/health`. A justificativa da exclusão está em
`config/scribe.php`. Este documento é o contrato das rotas internas. Ver
[Documentação da API](14-documentacao-da-api.md).

## O sentido inverso: a API consulta o serviço de ML

Tudo acima é o serviço de ML lendo a API. As rotas de analytics são o caminho oposto: a tela da
clínica pede a recomendação à API, e a API pergunta ao serviço de ML. O front nunca fala com o ML
direto — é o backend que conhece o endereço, guarda a credencial e decide o tenant.

```
front ──► GET /api/v1/analytics/...  ──► ProcedureRecommendationService ──► HttpPropensityClient
         (permission:analytics.view)     NextProcedureService                HttpNextProcedureClient
                                                 │                               │
                                       ClientService::find              GET /api/ml/procedure-propensity...
                                        (só na rota por paciente)       GET /api/ml/next-procedure...
                                                                        Bearer <ML_SERVICE_TOKEN>
                                                                        X-Tenant-Id: <clinic_id>
```

Os dois clients estendem o `MlServiceClient`, que concentra a chamada (credencial, tenant, tempo
limite, tradução de erro) e as partes do contrato de resposta comuns às duas famílias de rota.

### As rotas

Ficam em `routes/api/analytics.php`, dentro do grupo autenticado com onboarding concluído, e todas
exigem `permission:analytics.view`.

| Rota | O que devolve | Chama o ML? |
|---|---|---|
| `GET /api/v1/analytics/age-bands` | As faixas que recebem recomendação, de `AgeBand::recommendableLabels()` | Não |
| `GET /api/v1/analytics/procedure-propensity?age_band=25-34` | A propensão por faixa etária na clínica | Sim |
| `GET /api/v1/analytics/procedure-propensity/clients/{client}` | A propensão para uma paciente da clínica | Sim, depois de conferir a paciente |
| `GET /api/v1/analytics/next-procedure?procedure_id=<uuid>&age_band=25-34` | O que as pacientes da faixa costumam fazer depois do procedimento, com a janela típica em dias | Sim, depois de conferir o procedimento |
| `GET /api/v1/analytics/next-procedure/clients/{client}` | O que a coorte da paciente costuma fazer depois do último procedimento dela, com as datas esperadas | Sim, depois de conferir a paciente |

Todas estão na spec OpenAPI, ao contrário das rotas internas: é contrato do frontend.

### A credencial

`config('services.ml_service')` lê três variáveis: `ML_SERVICE_URL`, `ML_SERVICE_TOKEN` e
`ML_SERVICE_TIMEOUT`. O token vai como `Authorization: Bearer` e não se confunde com o
`ML_FEATURE_STORE_TOKEN` de `config/ml.php`, que é a credencial do sentido oposto. Ele existe só no
servidor: não vai para resposta, para log nem para a mensagem da exceção. URL ou token vazios não
disparam requisição nenhuma — a consulta falha fechada, com `503`.

O timeout, em segundos, vale para a conexão e para a consulta inteira, com padrão de 5 e piso de 1.
O piso existe porque no cliente HTTP `0` é esperar sem limite; por isso `0` ou valor vazio caem no
padrão, e negativo ou texto caem no piso. Não há nova tentativa: é consulta interativa, alguém está
olhando a tela, e o front já oferece "Tentar novamente". O cliente também não segue redirect: um `3xx`
quer dizer que o serviço não está onde a configuração aponta, e segui-lo esconderia isso. Aqui ele
vira indisponibilidade.

### O tenant

`X-Tenant-Id` sai sempre do `clinic_id` do usuário autenticado, passado pelo
`ProcedureRecommendationService` ao `HttpPropensityClient` e pelo `NextProcedureService` ao
`HttpNextProcedureClient`. Nada da requisição do front chega a esse header.

Na rota por paciente, a paciente passa por `ClientService::find` **antes** da chamada ao ML — a
mesma conferência das rotas de cliente. Paciente de outra clínica, ou usuário que não é paciente,
responde `404` sem que o ML seja consultado. Deixar a checagem para o ML dependeria de ele filtrar
pelo header corretamente, e um erro lá viraria vazamento aqui. Na rota por faixa, a faixa é
validada pelo `ShowAgeBandPropensityRequest`: fora da lista, `422` e nenhuma chamada.

Na rota de próximos procedimentos por coorte, o `ShowProcedureRulesRequest` confere a faixa da mesma
forma e o `procedure_id` pelo `BelongsToClinic`, que pergunta ao repositório de procedimentos se ele
existe na clínica do usuário. Procedimento inexistente e procedimento de outra clínica respondem o
mesmo `422`, com a mesma mensagem, sem consultar o ML: a resposta não diz se o id existe em outro
lugar. Procedimento desativado passa, porque o histórico de quem o fez continua valendo. O id segue
ao ML em minúsculas, a forma em que a feature store o grava; em outra caixa, o ML não acharia a
sequência como sendo a pedida.

### A lista branca da resposta

O corpo do ML não passa adiante. Os clients validam a forma, montam os DTOs de
`app/DTOs/Analytics/`, e a resposta sai pelos Resources (`AgeBandRecommendationResource`,
`ClientRecommendationResource` e `ProcedureRecommendationResource` na propensão;
`ProcedureRulesResource`, `NextProcedureRuleResource`, `PatientNextProcedureResource` e
`NextProcedureSuggestionResource` nos próximos procedimentos; `RecommendationEvidenceResource` nos
dois), que listam campo a campo o que o front recebe. Um campo que o ML passar a mandar amanhã fica
de fora até alguém o declarar aqui — a resposta da API não muda porque o outro serviço mudou.

### A tradução de erros

| O que o ML fez | O que a API responde |
|---|---|
| `200` com corpo na forma do contrato | `200` com `{"data": ...}` |
| `404` | `404` `NOT_FOUND` |
| Qualquer outro status, `3xx` e `2xx` diferente de `200` inclusive | `503` `SERVICE_UNAVAILABLE` |
| Não respondeu no tempo limite, ou recusou a conexão | `503` `SERVICE_UNAVAILABLE` |
| `200` com corpo fora de forma | `503` `SERVICE_UNAVAILABLE` |
| `200` com `client_id`, `procedure_id` ou `age_band` diferentes dos pedidos | `503` `SERVICE_UNAVAILABLE` |

O `404` é o único que vira "não encontrado": é o ML dizendo que não tem o agregado da faixa ou a
paciente naquela clínica. Todo o resto é a `MlServiceUnavailableException`, entregue pelo handler de
`bootstrap/app.php` com uma mensagem fixa. O corpo do ML nunca é repassado, nem no erro — mensagem de
outro serviço não é contrato deste, e poderia carregar o que o front não deve ver.

A conferência do `client_id` e do `age_band` devolvidos não é zelo: uma resposta de outra paciente
ou de outra faixa, se passasse, apareceria na tela como se fosse a pedida. Tratar isso como
indisponibilidade é a leitura segura.

### O que vai para o log

A exceção carrega só a rota como **template** — `/api/ml/procedure-propensity/{client_id}`, com o
placeholder e não o id — e o status recebido, quando houve um; `context()` expõe esses dois campos, e
é isso que o reporte de exceção grava. Nem a requisição, que leva o bearer, nem o id da paciente
entram na exceção.

### As faixas

A lista vem de `AgeBand::recommendableLabels()`: todas as faixas de `AgeBand` menos a `0-17`. É ela
que o `GET /age-bands` devolve, que o FormRequest aceita e que a validação da resposta por paciente
usa. O `ML_AGE_BANDS` do serviço de ML é configurável e **não** é sincronizado com o enum. Se os dois
divergirem, a divergência aparece, não passa em silêncio. Pelo contrato do serviço de ML, faixa fora
do `ML_AGE_BANDS` é recusada com `400` (`UnknownAgeBandError`), e a API traduz qualquer status que não
seja `200` nem `404` em `503`. Faixa que o ML devolve fora do enum é corpo fora de forma, também `503`.

Na resposta por paciente, `age_band` só pode ser um rótulo recomendável ou `null`. Um `0-17` vindo do
ML é tratado como corpo fora do contrato: a faixa de menor de idade não chega à tela. Quando o
`age_band` vem nulo, e o que acompanha o nulo, é decisão do serviço de ML
(`get_patient_propensity` e `_aggregate_for`, em `app/services/propensity_service.py` do
`luxclin-ml-service`). A API valida a forma e repassa. Pelo contrato de lá, o nulo tem três causas:

| Caso | `missing_age` | `below_minimum_age` | `low_confidence` | `recommendations` |
|---|---|---|---|---|
| Idade desconhecida | `true` | `false` | `true` | Do agregado geral da clínica |
| Abaixo da idade mínima | `false` | `true` | `false` | Sempre vazia |
| Idade conhecida, mas a faixa não tem a amostra mínima ou a idade não casa faixa do `ML_AGE_BANDS` | `false` | `false` | `true` | Do agregado geral da clínica |

`age_band: null` significa "nenhuma faixa foi servida", não "sem recomendação". Nos casos que recaem
no agregado geral, a lista vem preenchida. Com o filtro clínico desligado, que é o padrão
(`ML_PROPENSITY_CLINICAL_FILTER_ENABLED=false`), ela só fica vazia se a clínica não tiver agregado
geral ou se a amostra dele estiver abaixo do piso de divulgação. Com o filtro ligado, `is_allowed_for`
também pode esvaziá-la. Ele confere cada procedimento contra a faixa da paciente, e paciente sem idade
conhecida só recebe procedimento declarado livre para qualquer idade (`min_age` zero e `max_age`
nulo). É o `low_confidence` que separa as recaídas do caso barrado, e `missing_age` só separa as
duas recaídas entre si.

### Os próximos procedimentos

As duas rotas de `next-procedure` repassam o que o serviço de ML calcula (`get_procedure_rules` e
`get_patient_next_procedure`, em `app/services/next_procedure_service.py` do `luxclin-ml-service`),
sem recalcular nada. O que a API confere é a forma:

- Na rota por coorte, `age_band` volta igual à pedida ou nula. Nula quer dizer que a faixa não tinha
  sequência e a resposta veio do geral da clínica, e aí `low_confidence` vem verdadeiro.
  `cohort_size` vem nulo quando a coorte fica abaixo do piso de divulgação do ML, e `rules` vem
  vazia nesse caso. `lift` pode vir nulo pelo mesmo piso.
- Na rota por paciente, `last_procedure` é nulo quando a paciente não tem histórico, e o
  `procedure_name` dele é nulo quando o ML não tem agregado do procedimento. `window_status` é o enum
  `NextProcedureWindowStatus`: `upcoming` antes de `expected_from`, `open` dentro da janela,
  `overdue` depois de `expected_to`, sempre em relação à `feature_date`. Valor fora do enum é corpo
  fora do contrato, `503`.
- Ainda na rota por paciente, cada sugestão traz `age_band`: a faixa servida (o `age_band` de topo),
  quando a sugestão vem dela, ou nula quando vem do geral da clínica. Desde a `age-band-sequence-0.2.0`, o ML completa a lista
  da faixa com regras do geral, e `low_confidence` vem verdadeiro quando ao menos uma sugestão é do
  geral. A API só repassa e não decide coorte. O campo é aditivo: resposta da `0.1.0`, sem ele, sai
  com `age_band` nulo em cada sugestão, para o deploy não depender da ordem entre a API e o ML.
  Qualquer outra faixa, inclusive uma faixa válida diferente da de topo ou uma faixa com o topo nulo,
  é corpo fora do contrato, `503`.
- Ainda na rota por paciente, `model_version` vem `trained-next-procedure-0.4.0+<sha8>` quando o ML
  serve o modelo treinado da clínica: o sha8 identifica o artefato e muda a cada retreino, `lift` vem
  nulo e `confidence` é a probabilidade prevista. Sem modelo treinado, o ML recua para a
  `age-band-sequence-0.3.0`. A API só repassa e não valida o formato da versão, para o deploy não
  depender da versão do ML. A rota por coorte continua na `age-band-sequence-0.3.0`.
- A `evidence` das duas é a mesma da propensão (`share_percent`, `sample_size`, `summary`).

O `404` do ML nas duas quer dizer que a clínica não tem sequência para o procedimento, nem na faixa
nem no geral, ou que não tem a paciente. Os demais status que o ML declara (`400`, `401`, `502`,
`503`, `504`) seguem a tabela acima e viram `503`; `502` e `504` são a feature store falhando por
trás do ML.

O ML responde `400` em quatro casos: `X-Tenant-Id` ausente ou fora de forma, `procedure_id` ou
`client_id` fora de forma (fora de `[A-Za-z0-9._-]`, até 64 caracteres), faixa etária fora do
`ML_AGE_BANDS` dele, e `feature_date` posterior a hoje. Na prática a API evita três deles:
o `X-Tenant-Id` sai sempre do `clinic_id` do ator autenticado, que é UUID; o `procedure_id` passa pelo
`ShowProcedureRulesRequest` (`uuid` e procedimento da clínica) e o `client_id` é o id de uma paciente
já conferida pelo `ClientService::find`; e a API não manda `feature_date`. Sobra a faixa: válida para
a API, ela pode não estar no `ML_AGE_BANDS`, que é configurável e não sincronizado com o enum
`AgeBand`. Esse é o `400` que pode chegar, e ele sai como `503`, como na propensão.
