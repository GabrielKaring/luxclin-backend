# 22. Importação de pacientes por CSV

A gestora baixa o modelo, adapta a planilha dela e sobe o arquivo. A prévia é montada em segundo
plano, com o progresso na tela. Ela confere linha a linha o que tem problema, troca a associação de
colunas se precisar e confirma. A importação grava em lotes pela fila, e no fim ela baixa as linhas
recusadas com o motivo. Nenhum passo pesado roda na requisição HTTP.

Este documento cobre o pedido e os estados, a análise e a importação em lotes, a idempotência, o
prazo de 24 horas, o expurgo e o contrato resumido. A tela, em Configurações, é do frontend.

## As rotas

Todas ficam em `routes/api/clients.php`, antes de `/clients/{client}`, e exigem as **duas**
permissões, em middlewares separados: `settings.manage-clinic` e `patients.create`. A recepção
padrão tem `patients.create` e não tem `settings.manage-clinic`, então não importa.

| Rota | Faz | Portão de acesso da clínica |
|---|---|---|
| `GET /api/v1/clients/import/template` | Baixa o modelo | `clinic.readable` |
| `POST /api/v1/clients/imports` | Sobe o arquivo e agenda a análise (202) | `clinic.writable` + `throttle:clients-import` |
| `GET /api/v1/clients/imports/latest` | O último pedido não vencido de quem chama, ou `null` | `clinic.readable` |
| `GET /api/v1/clients/imports/{id}` | Estado, progresso, contagens e link do relatório | `clinic.readable` |
| `GET /api/v1/clients/imports/{id}/rows` | Prévia paginada, filtrável por `status` | `clinic.readable` |
| `POST /api/v1/clients/imports/{id}/preview` | Refaz a análise com outra associação, sem novo upload (202) | `clinic.writable` + `throttle:clients-import` |
| `POST /api/v1/clients/imports/{id}/confirm` | Agenda a importação, sem corpo (202) | `clinic.writable` + `throttle:clients-import` |

O `clients-import` é por usuário, com teto em `auth.route_throttle.import_per_minute`
(`AUTH_ROUTE_THROTTLE_IMPORT_PER_MINUTE`, padrão 10 por minuto).

Só quem pediu vê o pedido, como na exportação da lista de pacientes: toda leitura passa por
`ClientImportRepository::findRequestedBy`. Pedido de outra pessoa da mesma clínica, ou de outra
clínica, responde 404.

O relatório das recusadas sai por URL assinada de 15 minutos (`SignedCsvUrl`): no R2 é a
`temporaryUrl` do S3; fora dele, a rota assinada `clinical.imports.report`
(`ClientImportReportFileController`). O arquivo chega como `pacientes-recusados-AAAA-MM-DD.csv`, com a
data do pedido no fuso da clínica.

## O pedido e os estados

O pedido é a tabela `client_imports` (model `ClientImport`, com `HasTenantScope` e uuid). Ela guarda
quem pediu, o status, o disco, o cabeçalho, a associação de colunas (`mapping`), o gênero padrão, o
total de linhas, o progresso, as contagens da prévia (`totals`) e da importação (`result`), as
gerações da análise e da importação e o `expires_at`, 24 horas depois da criação.

| `status` | Quando |
|---|---|
| `analyzing` | A análise está em andamento |
| `analyzed` | A prévia está pronta |
| `analysis_failed` | A análise esgotou as tentativas do worker |
| `importing` | A importação está em andamento |
| `completed` | A importação terminou |
| `import_failed` | A importação esgotou as tentativas do worker |
| `expired` | O pedido venceu, ou parou sem progresso (ver "Expiração") |

As regras derivadas moram no enum `ClientImportStatus`: `isActive()` (`analyzing` ou `importing`),
`canReanalyze()` (`analyzed` ou `analysis_failed`) e `canImport()` (`analyzed` ou `import_failed`, que
é a retomada). O `preview` e o `confirm` fora desses estados respondem 409.

**O prazo vale na consulta e no worker.** O critério é um só, `ClientImport::isExpiredAt`: o pedido
vence no instante do `expires_at`, sem esperar a rotina. O `ClientImportService::statusOf` devolve
`expired` a partir daí. Pedido vencido não devolve dado de paciente: o `rows`, o `preview` e o
`confirm` respondem 409 `RESOURCE_CONFLICT` ("Esta importação venceu. Envie o arquivo de novo para
importar."), mesmo antes de a rotina apagar as linhas. O `GET /{id}` responde 200 com
`status: expired`, e o `/latest` não devolve o vencido. Os lotes da análise e da importação conferem o
mesmo prazo sob a trava e param, sem gravar e sem desfecho: o pedido fica gravado em `analyzing` ou
`importing` até a rotina expirá-lo (ver "Expiração"). Assim, nenhuma paciente entra depois de a API
mostrar o pedido vencido, e o pedido não chega a `completed` depois do prazo.

### Um pedido ativo por clínica

Um índice único parcial do Postgres, `client_imports_one_active_per_clinic`, em
`client_imports (clinic_id) WHERE status IN ('analyzing', 'importing')`, garante isso mesmo com dois
envios simultâneos. A violação vira 409 com "Já existe uma importação de pacientes em andamento nesta
clínica. Aguarde terminar.". O service confere antes, para responder sem gravar o arquivo, mas quem
decide a corrida é o índice.

**O 409 depois do prazo.** O pedido que vence com a análise ou a importação em andamento fica gravado
em `analyzing` ou `importing` até a rotina `clients:expire-imports`, que roda aos 40 minutos de cada
hora: são até cerca de 1 hora. Nesse intervalo, a API já mostra `status: expired` e o `/latest`
devolve `null`, mas o envio novo, e o `preview` ou o `confirm` de outro pedido da clínica, recebem
esse 409, porque a conferência e o índice leem o status gravado. É comportamento conhecido: o front
deve tratar o 409 como "tente de novo mais tarde", sem supor que exista outro pedido visível.

## O arquivo

O arquivo vai para o disco `clinical` (R2 privado em produção), em
`clinics/{clinic}/imports/clients/{id}/source.csv`. O relatório das recusadas vai para
`.../report.csv`. Os dois caminhos são derivados por `ClientImportPath`, nunca gravados no pedido: a
expiração e o expurgo chegam a eles só com o id.

A requisição é síncrona, barata e limitada a 2 MB. Ela lê o upload temporário **em streaming**
(`CsvReader`) para achar o cabeçalho e o separador (`;` ou `,`), contar as linhas não vazias, no
máximo 2.000, e montar a associação automática. Só então grava o arquivo, cria o pedido `analyzing`
e despacha o primeiro lote com `afterCommit`. Se a transação falha, o arquivo já gravado é apagado com
`rescue`.

O leitor converte de Windows-1252 para UTF-8 **por registro**, quando o registro não é UTF-8 válido,
tira o BOM, o apóstrofo que neutraliza fórmula (simétrico ao `CsvDocument`) e pula linha totalmente
vazia, que não entra no total nem no relatório. O número da linha é a linha física do arquivo; a linha
1 é o cabeçalho.

### A associação de colunas

A associação automática compara o cabeçalho sem acento, caixa, pontuação ou espaço extra, contra os
sinônimos do `ClientImportField` ("Paciente" e "Cliente" viram Nome completo, "Celular" e "WhatsApp"
viram Telefone, e assim por diante). A primeira coluna que casa fica com o campo.

Se a associação automática não cobre um obrigatório (Nome completo, CPF, Data de nascimento ou
Telefone), o pedido é **aceito** do mesmo jeito, e cada linha sai recusada com
"<Campo>: sem coluna associada". A gestora corrige pelo `preview`. Já o `mapping` **enviado** é
validado por inteiro (`ValidClientImportMapping`): obrigatório sem coluna, índice fora do arquivo ou
a mesma coluna em dois campos respondem 422 em `details.mapping`.

## A análise em lotes

O job `AnalyzeClientImportChunk(clinicId, importId, generation, fromLine)` abre o `source.csv` como
stream, relê o cabeçalho, pula até `fromLine` e processa **500 registros**
(`ClientImportService::ANALYSIS_CHUNK`):

1. cada linha é normalizada e validada com as regras do cadastro manual (`ClientImportRowParser`,
   `ClientFieldRules`, `GuardianRequirement` para o menor sem responsável);
2. uma consulta em lote busca os CPFs que já existem na clínica, contando os excluídos, e outra os
   e-mails em uso no sistema;
3. outra consulta busca, em `client_import_rows`, os CPFs e os e-mails já vistos em linhas anteriores
   **deste pedido**, o que faz a regra de repetido valer entre lotes;
4. as linhas são gravadas com upsert, o progresso é atualizado e o lote seguinte é despachado. No
   último, as contagens fecham e o pedido vai para `analyzed`.

Cada linha fica em `client_import_rows` com as células cruas (`values`), o CPF normalizado, o
`payload` já normalizado, o status (`valid`, `duplicated`, `rejected` ou `imported`), os erros e os
avisos.

| Situação da linha | Resultado |
|---|---|
| Campo inválido ou ausente | `rejected`, com "<Campo>: <motivo>" na célula |
| CPF de exemplo do modelo | `rejected`, com "Linha de exemplo do modelo: apague antes de importar" |
| CPF repetido no arquivo | A primeira fica; as seguintes, `duplicated` com "CPF repetido na linha N" |
| CPF já cadastrado na clínica | `duplicated`, "Já cadastrado" |
| E-mail em uso no sistema | `valid`, com aviso; a paciente entra sem e-mail |
| E-mail repetido no arquivo | A primeira fica; as seguintes continuam `valid`, com o aviso "E-mail: repetido na linha N; a paciente será cadastrada sem e-mail", e o e-mail sai do `payload` |

O e-mail repetido é avisado **já na prévia**, para a prévia mostrar exatamente o que a importação
grava. Linha `duplicated` ou `rejected` não reserva o e-mail.

### Nova análise e gerações

O `POST /{id}/preview` troca o `mapping` e o `default_gender`, apaga as linhas da análise anterior e
despacha a análise de novo sobre o mesmo `source.csv`. O pedido ganha uma `analysis_generation` nova,
e todo lote confere a geração sob `lockForUpdate` antes de gravar: o lote da análise antiga que ainda
estiver na fila termina sem efeito. A importação usa o mesmo desenho, com a `import_generation`.

## A importação em lotes

O `POST /{id}/confirm` passa o pedido para `importing` e despacha o `ImportClientsChunk`. Cada
execução (`ClientImportRunner`):

1. pega as próximas **100** linhas `valid` do pedido, pela ordem da linha
   (`ClientImportRunner::IMPORT_CHUNK`);
2. revalida em lote "já cadastrado" e "e-mail em uso", porque alguém pode ter cadastrado entre a
   prévia e a confirmação;
3. abre **uma transação para o lote** e cria cada paciente num savepoint, reaproveitando o
   `ClientRepository::create` e o `ClientAttributes` do cadastro manual. A violação de
   `unique(clinic_id, cpf)` deixa a linha `duplicated` "Já cadastrado"; a do e-mail grava a paciente
   sem e-mail e acrescenta o aviso. No mesmo commit a linha vira `imported`, com o `client_id`;
4. despacha a si mesma enquanto houver linha `valid`.

No fim, o runner monta o relatório com o `CsvDocument` (cabeçalho original + "Motivo", só as
`rejected`), grava-o no disco, passa o pedido para `completed` sob trava, registra a auditoria e o
aviso e **apaga o `source.csv`**. Nenhum e-mail ou notificação sai para as pacientes.

### Idempotência

- **Análise.** O upsert é por `unique(client_import_id, line)`: o lote que roda de novo deixa o mesmo
  resultado.
- **Importação.** O lote que caiu não commitou nada, e o que commitou já não tem linha `valid`.
  Reprocessar não duplica paciente.
- **Falha.** O `failed()` de cada job, depois das 3 tentativas do worker, leva o pedido a
  `analysis_failed` ou `import_failed` pelo ponto único de desfecho (`ClientImportProgress::finish`).
  O que foi gravado continua gravado. A importação que falhou é **retomada** com um novo `confirm`,
  que só pega as linhas ainda `valid`.

### Os limites medidos

Medido com 2.000 linhas pela fila redis, com o worker de produção
(`queue:work --timeout=60 --memory=128 --tries=3`):

| | Jobs | Tempo por job | Memória |
|---|---|---|---|
| Análise | 4 lotes de 500 | até 875 ms | pico de 85 MB no processo, o mesmo da importação |
| Importação | 21 (20 lotes de 100 + o desfecho) | até 982 ms, 18,2 s no total | pico de 85 MB no processo, estável do primeiro ao último job |

Os jobs usam a fila `default`. Como o lote seguinte vai para o fim da fila, uma importação grande se
intercala com os e-mails e as exportações, sem segurar a fila. O tamanho de cada lote é constante de
classe, um ponto só, se precisar cair.

## Tempo real

O evento `clients.import.updated` (`ClientImportUpdated`, `ShouldBroadcastNow`) vai no canal privado
`users.{id}` de quem pediu, com `{id, status, processed, total}`, a cada lote e em cada mudança de
status, inclusive na expiração. Ele sai depois do commit e dentro de `rescue`: com o Reverb fora, o
pedido anda do mesmo jeito. A fonte da verdade é o `GET /{id}`. O canal está no
[documento 20](20-tempo-real-websocket.md).

## O modelo

O `GET /clients/import/template` devolve `modelo-importacao-pacientes.csv`, gerado pelo `CsvDocument`
(BOM UTF-8, `;`, CRLF) a partir do `ClientImportTemplate`. As colunas são as que a importação associa
sozinha, nos nomes e na ordem da exportação da lista de pacientes, mais Observações:

```text
Nome completo;CPF;Data de nascimento;Telefone;E-mail;Gênero;Responsável;CPF do responsável;Observações
```

Três linhas de exemplo, com CPF e telefone mascarados: um adulto completo, um menor com responsável
e CPF do responsável (nascido em 2023, para continuar menor por anos) e um paciente sem e-mail. Os
CPFs dos exemplos são fictícios, com dígito verificador válido, e ficam numa lista fixa
(`ClientImportTemplate::EXAMPLE_CPFS`) que a análise reconhece: o modelo reenviado sem apagar chega à
prévia com todas as colunas associadas e as três linhas recusadas como exemplo.

O CSV da exportação da lista de pacientes também reimporta, porque usa os mesmos nomes de coluna; as
colunas que a importação não conhece (VIP, Situação, datas de atendimento) ficam sem associação. A
ressalva: só reimporta o arquivo exportado por quem tem `patients.view-identity`. Sem essa permissão,
a exportação sai com o CPF parcial e a data de nascimento vazia (`ClientExportService::row`), e essas
linhas são recusadas na prévia por CPF inválido e nascimento ausente.

## Expiração

O `clients:expire-imports` (`ExpireClientImportsCommand`, que só chama o
`ClientImportExpiration::expireDue`) roda de hora em hora, aos 40 minutos, com `withoutOverlapping()`
e `onOneServer()`. Ele expira dois tipos de pedido:

- **o vencido**: `expires_at` passado, em qualquer status que não seja `expired`;
- **o parado**: `analyzing` ou `importing` sem progresso (`updated_at`) há mais de 30 minutos
  (`ClientImportExpiration::STALLED_AFTER_MINUTES`). É o pedido cujo despacho para a fila falhou
  depois do commit, ou cujo job se perdeu, e que sem isso ocuparia o lugar de pedido ativo da clínica
  por 24 horas.

**Por que 30 minutos.** Todo lote atualiza o `updated_at`, e um lote mede cerca de 1 s. O pior caso de
um job vivo sem progresso é ele falhar nas três tentativas do worker: cada tentativa vai até o
`--timeout` de 60 s, ou até o `retry_after` de 90 s se o worker cair com o job reservado, com os
`--backoff` de 30 s e 120 s entre elas, o que dá 90 + 30 + 90 + 120 + 90 = 420 s, 7 minutos. Esgotadas
as tentativas, o `failed()` já leva o pedido a um status que não é ativo. Os 30 minutos cobrem esse
pior caso com folga para a fila cheia de outros jobs. Como a rotina roda de hora em hora, o pedido
parado expira entre 30 e 90 minutos depois do último progresso.

**O custo aceito.** O prazo não distingue o job perdido do worker parado. Se o worker ficar fora por
mais de 30 minutos (deploy demorado, Redis fora), a rotina expira uma importação que voltaria a andar:
o lote que chega depois encontra o pedido `expired` e termina sem efeito. O efeito é benigno. O que já
foi gravado continua gravado, e, ao reenviar o arquivo, as pacientes que já entraram aparecem como
"Já cadastrado". O relatório das recusadas desse pedido não é gerado. As contagens parciais não se
perdem: o pedido que expira em `importing` ou `import_failed` grava `client_import.expired` (ver
"Privacidade e auditoria").

Para cada candidato, numa transação, o pedido é relido sob `lockForUpdate` e a condição é conferida
de novo, porque um job vivo pode ter andado entre a consulta e a trava. Se ainda vale:

1. se o pedido está em `importing` ou `import_failed`, as contagens parciais vão para a trilha
   (`client_import.expired`);
2. as `client_import_rows` do pedido são apagadas;
3. o pedido vira `expired`, e o evento sai para quem pediu;
4. o `source.csv` e o `report.csv` entram na lista de arquivos pendentes (`PendingFileDeletionService`).

Depois do commit, os dois arquivos são apagados. O arquivo ausente conta como apagado. O que o disco
recusar fica em `pending_file_deletions` e é tentado de novo pela `clinic:process-trials`; nesse caso
o comando sai com código diferente de 0, e o `onFailure` grava o `Log::error`.

Os jobs conferem o status e o prazo sob a mesma trava antes de gravar, então o lote que chega depois
do `expires_at`, com ou sem a rotina ter rodado, termina sem efeito. O que venceu pelo prazo com a
importação em andamento continua `importing` até a rotina, que grava `client_import.expired` com as
parciais.

O último lote grava o `report.csv` antes de pegar a trava para concluir. Se o pedido deixou de ser
dele nesse meio-tempo, o desfecho depende de quem o expirou:

- **a rotina**: o pedido já está `expired`, e o runner apaga o `report.csv` que acabou de gravar, em
  vez de deixá-lo no disco sem dono;
- **o prazo** (`isExpiredAt` sob a trava): o pedido continua `importing`, o `report.csv` fica no
  disco até a rotina, que o apaga junto com o `source.csv`, e o `report_url` não sai, porque só vem em
  `completed`.

## Expurgo da clínica

A eliminação da clínica do teste gratuito ([documento 18](18-teste-gratuito-ciclo-de-vida.md)) coleta,
em `ClinicPurgeRepository::storedFiles`, o `source.csv` e o `report.csv` de todo pedido de
importação da clínica, pelo caminho derivado e no disco gravado no pedido. Os pedidos e as linhas
saem por cascata: `client_imports` tem chave estrangeira em cascata para `clinics` e para o usuário
que pediu, e `client_import_rows` para o pedido e para a clínica.

## Privacidade e auditoria

**`client_import_rows` guarda dado de paciente por até 24 horas.** As células cruas e o `payload` têm
nome, CPF, nascimento, telefone, e-mail e responsável. É o preço da prévia paginada e do relatório. A
tabela é apagada pela expiração (ou antes, pelo pedido parado) e pelo expurgo da clínica, e o pedido
vencido deixa de servi-la na hora. O `source.csv` sai do disco no `completed`; o `report.csv`, só com
as recusadas, fica até a expiração. Os dois estão também no
[documento 7](07-lgpd-privacidade.md), "Importação de pacientes: dado temporário".

**A auditoria da importação vai sem dado pessoal.** A trilha `log_name = client-imports` registra
`client_import.requested` com `{import_id, rows}` e `client_import.completed` com
`{import_id, rows, imported, duplicated, rejected}`, com a clínica como subject e quem pediu como
causer. O pedido que expira com importação parcial (`ClientImportStatus::isPartialImport`: `importing`,
vencido ou parado, e `import_failed` vencido) grava `client_import.expired` com as mesmas propriedades, contadas das linhas antes de elas serem apagadas, na mesma transação que o
expira: `imported`, `duplicated` e `rejected` são as parciais, e as linhas ainda `valid` ficam de
fora. O `import_failed` precisa disso porque o `failed()` do job não grava auditoria: o desfecho
`import_failed` só muda o status. O pedido que expira na análise, ou depois dela sem importar, não
grava nada novo, porque nenhum paciente entrou; o `completed` já tem o `client_import.completed`.

**A trilha de cada paciente criada fica, com quem pediu como autor.** O `User` registra no histórico
os campos de cada criação, como no cadastro manual, e o expurgo da LGPD cobre esses registros. O
`ClientImportBatchImporter` põe quem pediu como causer (`CauserResolver`) durante o lote, já que o job
roda sem usuário autenticado, e o devolve a `null` no fim, mesmo quando o lote lança.

## Decisões

Do Gabriel, em 03/11/2026:

- **Fila e lotes.** Prévia e importação são pedidos na fila, com estado e progresso. O arquivo fica
  temporário no R2, é lido em lotes pelo worker e apagado ao terminar ou na expiração. Cada lote grava
  na sua transação, e reprocessar não duplica.
- **O modelo.** Três linhas de exemplo, com CPF e telefone mascarados, nas colunas da exportação mais
  Observações; o exemplo reenviado sai recusado.
- **Excel.** CPF com 9 ou 10 dígitos recebe zeros à esquerda só se o dígito verificador conferir.
  Telefone em notação científica sai como "Telefone: inválido". Linha totalmente em branco é ignorada.
- **Associação automática incompleta (decisão B).** O pedido sem `mapping` é aceito e as linhas saem
  recusadas com "sem coluna associada"; o 422 do `mapping` vale só quando ele é enviado.
- **E-mail repetido no arquivo** é avisado na prévia, e a paciente entra sem e-mail.

De desenho:

- **O `confirm` não leva corpo.** A troca de associação passa pelo `preview`, que refaz a análise.
  Assim, o que entra é exatamente o que a prévia mostrou, e a revalidação de "já cadastrado" e "e-mail
  em uso" continua em cada lote.
- **O pedido vencido responde 409 no `rows`**, e não uma página vazia: vazio seria indistinguível de
  um filtro sem resultado.

## O contrato resumido

**`ClientImport`:**

```json
{"id": "uuid", "status": "analyzing|analyzed|analysis_failed|importing|completed|import_failed|expired",
 "progress": {"processed": 500, "total": 2000},
 "columns": [{"index": 0, "header": "Paciente", "field": "full_name"}, {"index": 9, "header": "Situação", "field": null}],
 "mapping": {"full_name": 0, "cpf": 1}, "default_gender": "female|null",
 "totals": {"rows": 2000, "valid": 1990, "duplicated": 6, "rejected": 4},
 "result": {"imported": 1990, "duplicated": 6, "rejected": 4},
 "report_url": "https://... | null",
 "created_at": "ISO 8601 UTC", "expires_at": "ISO 8601 UTC"}
```

- `progress.processed` depende da fase. Na análise, conta as linhas já analisadas. Na importação, conta
  as linhas que já não estão `valid`: as importadas mais as duplicadas e recusadas, inclusive as que a
  análise já tinha classificado. Por isso começa, no primeiro `confirm`, em duplicadas + recusadas, e
  chega a `total` no fim. Na retomada a partir de `import_failed`, começa também com as linhas já
  importadas. A barra da importação não parte do zero.
- `totals` é `null` até a primeira análise terminar, e volta a `null` durante uma nova análise.
- `result` é `null` antes da importação; durante ela e depois de uma falha, mostra as parciais.
- `report_url` só vem em `completed` com `rejected > 0`.

**`ImportRow`:** `{line, status, values, errors: [Problema], warnings: [Problema]}`.
**`Problema`:** `{column, header, field, value, message}`; o problema da linha inteira vem com
`column`, `header` e `field` nulos.

**Erros:**

| HTTP | Quando |
|---|---|
| 422 `details.file` | Arquivo ausente, fora de `.csv`, acima de 2 MB, sem cabeçalho, sem linhas, ou acima de 2.000 linhas ("Divida em arquivos de até 2.000 linhas.") |
| 422 `details.mapping` | `mapping` enviado sem um obrigatório, com índice fora do arquivo ou com coluna repetida |
| 422 `details.default_gender` | Gênero padrão inválido |
| 409 `RESOURCE_CONFLICT` | Outro pedido ativo na clínica; `preview` ou `confirm` fora do estado permitido; `rows`, `preview` ou `confirm` de pedido vencido |
| 404 `NOT_FOUND` | Pedido que não existe, de outra pessoa ou de outra clínica |
| 403 | Sem uma das duas permissões (`FORBIDDEN`), ou o portão de acesso da clínica: sem escrita nas rotas POST, sem leitura nas GET (`TRIAL_EXPIRED`, `SUBSCRIPTION_INACTIVE`, `CLINIC_ACCESS_BLOCKED`) |
| 429 `TOO_MANY_REQUESTS` | Teto do `clients-import` |

### O que mudou em relação ao plano

- No `preview`, o `mapping` inválido responde 422 antes do 409 de estado, e o `default_gender`
  inválido volta antes do `mapping`, em duas rodadas.
- `totals` volta a `null` durante a nova análise.
- O `preview` sem `mapping` ou sem `default_gender` volta à associação automática e sem gênero
  padrão: o front manda sempre os dois.
- O POST multipart leva o `mapping` como `mapping[campo]=índice`.
- Decisão B: sem `mapping`, a associação automática incompleta é aceita (202), e não 422.
- E-mail repetido no arquivo aparece como aviso na prévia.
- O `confirm` não leva corpo.
- `rows`, `preview` e `confirm` de pedido vencido respondem 409 com "Esta importação venceu. Envie o
  arquivo de novo para importar.".
- O pedido parado expira antes das 24 horas, e o evento `clients.import.updated` sai também com
  `status: expired`.
- Na importação, `progress.processed` conta as linhas que já não estão `valid`, e não só as
  importadas nesta fase: começa em duplicadas + recusadas no primeiro `confirm`, e soma as já
  importadas na retomada.
- Entre o prazo e a rotina de expiração (até cerca de 1 hora), o pedido aparece `expired`, mas o
  envio novo recebe 409 "Já existe uma importação de pacientes em andamento nesta clínica. Aguarde
  terminar." (ver "Um pedido ativo por clínica"). Comportamento conhecido para o front.

## O que fica de fora

- `.xlsx`, atualizar paciente já cadastrado e outros tipos de dado.
- E-mail ou notificação à paciente importada.
- A tela, em Configurações, que é do frontend.
