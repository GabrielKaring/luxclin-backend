# Observabilidade: APM, log estruturado e o que fica para o painel

A pergunta que este documento responde é "quando a API falhar em produção, como alguém descobre?".
A resposta está partida em dois, porque metade dela não cabe no repositório: **o que instrumenta**
vive aqui e foi entregue pela LUX-100; **o que avisa** vive no painel do Sentry e depende de URL
pública e de tráfego real, então saiu para a [LUX-242](https://gabhenkar.atlassian.net/browse/LUX-242),
na mesma sprint do deploy (LUX-99). A LUX-242 o configurou em 20/10/2026 e pôs o monitor de cron na
rotina que elimina os dados do teste gratuito vencido.

Este documento trata só da API. O Sentry do frontend, projeto próprio, está no
`docs/arquitetura/11-observabilidade.md` do repositório `luxclin-frontend`.

## Onde vive

| Arquivo | Papel |
|---|---|
| `config/sentry.php` | Opções do SDK: amostragem, PII desligada e os quatro hooks de filtro |
| `config/logging.php` | Canais `json` e `stderr`, ambos com o filtro de PII, mais o `sentry_logs` |
| `app/Services/Observability/PiiScrubber.php` | A regra de o que é dado pessoal |
| `app/Services/Observability/IpRedactor.php` | Reconhece e redige endereço IP no texto |
| `app/Services/Observability/SentryScrubber.php` | Aplica a regra em cada lugar onde o SDK guarda dado |
| `app/Services/Observability/ScrubPiiFromLogRecord.php` | Aplica a regra na linha de log |
| `app/Services/Observability/AttachPiiScrubToHandlers.php` | Põe o filtro no handler, o último ponto antes da escrita |
| `app/Services/Observability/PiiScrubbingFailedJobProvider.php` | Decora o `queue.failer`: filtra a exceção do job falho antes de gravá-la no `failed_jobs` |
| `app/Services/Observability/FailedJobPiiScrubService.php` | Aplica o mesmo filtro às linhas já gravadas no `failed_jobs`, pelo comando `failed-jobs:scrub-pii` |
| `app/Services/Observability/RateLimitReporter.php` | Sinal de teto de requisição estourado, no canal `throttle` |
| `app/Services/Observability/OperatorAlerter.php` | Alerta ao operador de situação que exige ação manual: `error` no log e e-mail |
| `app/Enums/OperatorAlertType.php` | Os tipos de alerta, com título e janela anti-repetição |
| `app/Http/Controllers/Api/V1/HealthController.php` | O que o monitor de uptime bate |
| `routes/console.php` | As oito rotinas agendadas; só a `clinic:process-trials` tem `sentryMonitor('clinic-process-trials')`, o check-in do monitor de cron |
| `bootstrap/app.php` | `Integration::handles($exceptions)` — o que o Laravel considera reportável sobe ao Sentry |

## A ferramenta: Sentry

Escolhido porque cobre num só serviço o que de outro modo exigiria dois ou três: exceção,
performance (p95 de tempo de resposta), log estruturado com retenção, alerta e monitor de uptime.
O SDK Laravel é de primeira linha (`sentry/sentry-laravel: ^4.27`) e o plano gratuito atende o
projeto inteiro.

**A alternativa avaliada foi Grafana Cloud.** É melhor em log centralizado — consulta mais forte,
retenção mais generosa — mas o setup é bem maior: coletor, datasource e dashboard montados à mão,
mais um segundo serviço para o alerta. Para uma API única com um operador, o custo de montagem não
se paga. Se a escolha for revista, a troca precisa ser justificada aqui.

Nenhuma outra ferramenta concorre com ele aqui: não há New Relic, Datadog, Zabbix, Prometheus ou
OpenTelemetry no projeto. O Sentry é o único APM.

### Por que o `laravel/pulse` saiu

O Pulse estava no `require` do `composer.json` e o `config/pulse.php` havia sido publicado, mas não
existia **uma única referência** a `Pulse` em `app/` ou `bootstrap/`: não estava registrado, não
tinha gate de autorização e o dashboard não era utilizável. Ele também nunca respondeu ao requisito
da linha de projeto, que pede uma ferramenta de monitoramento de mercado. Saiu inteiro: pacote,
config e tabelas.

As tabelas exigiram **migration de drop** (`database/migrations/2026_09_10_000001_drop_pulse_tables.php`),
não bastava apagar a migration de criação: ela já havia rodado e está refletida no dump
`database/schema/pgsql-schema.sql`. Consequência que fica visível até o dump ser regerado: o dump
ainda cria `pulse_aggregates`, `pulse_entries` e `pulse_values` e marca `create_pulse_tables` como
executada, e é a migration de drop que as remove depois da carga. Um `migrate:fresh` termina sem
tabela de Pulse; o dump apenas carrega DDL morta no caminho.

## Log estruturado e a retenção de 30 dias

Em dev o log fica em arquivo (`LOG_STACK=single`) e nada disso está ligado. No ambiente publicado o
stack é `json,sentry_logs`, e cada metade faz uma coisa:

- **`json`** escreve uma linha JSON por evento em `php://stderr`, que é o que o contêiner coleta.
  Na VPS o Docker guarda essa saída com o driver `json-file`, em 3 arquivos de 10 MB por serviço, e
  ela é lida com `docker compose -f docker-compose.prod.yml logs` ([`deploy.md`](../deploy.md), seção 14.7);
- **`sentry_logs`** manda ao Sentry o recorte a partir de `warning`, e o Sentry é **o destino com
  retenção declarada**: 5 GB
  de logs com lookback de 30 dias no plano gratuito (confirmado em 10/09/2026). É assim que a
  retenção de 30 dias é atendida sem gastar disco da hospedagem e sem um segundo serviço.

O canal `stderr` do framework foi redeclarado em `config/logging.php` só para ganhar o filtro: o
`LoadConfiguration` mescla os canais do Laravel com os daqui por chave, então apagá-lo não o remove,
devolve a versão sem filtro — e ela escreve exatamente onde o contêiner coleta.

| Variável | Papel |
|---|---|
| `LOG_STACK` | `single` em dev; `json,sentry_logs` no ambiente publicado |
| `LOG_THROTTLE_STACK` | Canal do sinal de teto estourado; precisa acompanhar o `LOG_STACK` |
| `SENTRY_LARAVEL_DSN` | Sem DSN o SDK fica inerte, que é o estado esperado em dev e em teste |
| `SENTRY_TRACES_SAMPLE_RATE` | `0.2` — amostragem de performance |
| `SENTRY_ENABLE_LOGS` | Liga o despacho do log ao Sentry; anda junto com o canal no stack |
| `SENTRY_LOG_LEVEL` | Piso do que sobe pelo canal, `warning` |

Duas armadilhas de configuração que custam log silenciosamente perdido:

- canal `sentry_logs` no stack **com** `SENTRY_ENABLE_LOGS=false`: o SDK acumula as linhas e nunca
  as despacha. O log some sem erro nenhum;
- `LOG_THROTTLE_STACK` em `daily` no ambiente publicado: o sinal de teto estourado fica em arquivo
  dentro do contêiner, sem coleta nem retenção, e o teto da LUX-129 nunca é recalibrado com dado
  real.

O piso do `sentry_logs` vem da env **neste ponto** porque declarar o canal em `config/logging.php`
pula o caminho em que o pacote o registra sozinho, e aquele é o único lugar onde ele lê o
`logs_channel_level` da config dele. É por isso que o default `warning` está escrito aqui: é ele que
vale quando a env não vem. No caminho do pacote o default encadeia até o `LOG_LEVEL` — `debug` em
dev —, e aí a cota de logs não duraria o mês.

## RN 01: nada de PII, e por que o filtro é próprio

O SDK tem `send_default_pii => false`, o que o impede de coletar dado pessoal por conta própria.
Isso não cobre o que a **própria aplicação** põe no corpo da requisição, no contexto de um log ou
numa mensagem de erro — e é ali que mora o risco real, porque este sistema guarda prontuário. Daí um
filtro próprio, e não o padrão do SDK.

A regra vive sozinha no `PiiScrubber` justamente para valer em todos os destinos: o que deixa de ir ao
APM não pode continuar indo ao log nem ao `failed_jobs`. Ela tem duas barreiras:

1. **por chave** — o conjunto do `PiiScrubber::SENSITIVE_KEYS`, comparado por prefixo contra a chave
   inteira e contra cada token dela, o que alcança `dadosCliente.email`, `X-Auth-Token` e o plural
   das variações. É a barreira primária: um nome próprio não casa com padrão nenhum, só com a chave;
2. **por texto** — a rede para mensagem livre, onde não existe chave para inspecionar ("O e-mail X
   já está em uso"): e-mail, CPF, CNPJ e telefone pontuados, endereço IP, os bindings interpolados
   pela `QueryException` e o bloco `DETAIL`/`CONTEXT`/`HINT` do Postgres, que entrega o valor
   conflitante de um índice único ou a linha recusada. O bloco é redigido da primeira linha que
   começa com um desses rótulos até o fim do texto, e não só nessa linha: o Postgres imprime o valor
   com as quebras de linha cruas (uma observação de três linhas sai em três linhas), e o que vem
   depois do rótulo na mensagem dele é sempre detalhe. O preço é que, num texto em que a mensagem do
   banco vem no meio, o que vem depois dela também sai redigido.

O reconhecimento de endereço IP tem um recorte deliberado, e ele existe porque `Classe::método` do
PHP é indistinguível de IPv6 comprimido: `db::` e `e::add` validam como endereço, então uma regra
ingênua apaga `DB::table`, `Cache::add` e todo `Enum::CASE` — e com eles o stack trace inteiro, que
é o diagnóstico que o log existe para dar. O critério adotado é o dígito: a forma com `:` só é
endereço se tiver algum dígito ou mais de dois `:`, e identificador PHP tem exatamente dois e nada
obriga a ter dígito. O critério tem dois recortes conhecidos, e os dois são aceitos:

- a forma comprimida sem nenhum dígito e com um único `::` (`abcd::beef`) **não** é redigida pelo
  passe de texto. Na prática não aparece como endereço de cliente e, onde existe chave (`ip`,
  `addr`), é coberta pela barreira primária;
- na direção oposta, o identificador cujo token antes do `::` **termina em dígito hexadecimal**
  perde o `::` e um ou dois caracteres — `Base64::decode()` sai `Bas[filtrado]ode()`. A varredura
  do classmap encontra 169 classes nessa forma, todas de vendor e nenhuma em `App\`, e o frame
  continua identificável.

A varredura de endereço tem orçamento (`IpRedactor::SCAN_BUDGET`, 2 KB), porque reconhecer IP custa até 45
chamadas de `filter_var` por byte, e a corrida é montável pelo corpo da requisição — que o SDK
anexa mesmo com `send_default_pii` desligado, e que passa pelo filtro também no
`before_send_transaction`, ou seja nas requisições bem-sucedidas. Sem teto, 200 KB de `abcd:ef01:`
custam 4 s **síncronos** dentro do `before_send`.

O orçamento é **por string filtrada**, e não por corrida, senão a forma fragmentada — muitas
corridas curtas em vez de uma longa — escaparia dele. Vale por chamada de `PiiScrubber::text()`,
então um registro de log com muitos nós de contexto tem teto real de
`2 × MAX_NODES × SCAN_BUDGET`, e não 2 KB — o dobro porque a chave também passa pelo `text()`,
além do valor. O que fecha essa conta é o SDK: o único vetor que o atacante controla (`request.data`)
chega cortado em 10 KB pelo `max_request_body_size => 'medium'`.

O débito só acontece para a corrida que **entra** na varredura, isto é, a que tem `:` ou quadra
pontilhada: a que sai no guard custa O(1) e não pode consumir o teto que o endereço precisa, senão
uma string de id hexadecimal sem um único `:` sairia com a cauda redigida. Esgotado o orçamento, a
corrida seguinte é redigida inteira — fecha para o lado seguro.

O preço disso é conhecido: string legítima com mais de 2 KB **em corridas que têm `:`** perde a
cauda. O que decide é o formato do timestamp, porque é ele que forma corrida com `:`. Medido com
`2026-09-11T10:00:00.123456Z`, cuja corrida tem 15 bytes: 60 ocorrências saem intactas, 150 perdem
14 trechos. Nos formatos mais comuns o teto nem é alcançado — ATOM com offset e `...T10:00:00Z`
saem intactos em 150, e `2026-09-11 10:00:00` só começa a perder por volta de 256. É justamente a
forma que custa a varredura, então o teto está no lugar certo, mas vale saber ao ler um log
truncado.

Objeto é reduzido a array ou texto **antes** do filtro, senão atravessaria inteiro: a chave que o
guarda costuma ser inocente (`cliente`) e a barreira de texto ainda não o alcança. A travessia tem
teto de profundidade, orçamento de nós e corte de ciclo, porque ela roda justamente quando algo já
está dando errado — e estouro de pilha não é `Throwable`, derrubaria o processo sem deixar linha.

Onde a regra é aplicada:

| Destino | Ponto de aplicação |
|---|---|
| APM: evento, transação, breadcrumb e log | `before_send`, `before_send_transaction`, `before_breadcrumb` e `before_send_log`, todos no `SentryScrubber` |
| Linha de log | `ScrubPiiFromLogRecord` como processor do canal **e** no handler, via o tap `AttachPiiScrubToHandlers` |
| Coluna `exception` do `failed_jobs` | `PiiScrubbingFailedJobProvider`, registrado com `extend('queue.failer')` no `AppServiceProvider`; as linhas anteriores a ele, pelo `failed-jobs:scrub-pii` |

**Os frames do stack trace no Sentry.** O `before_send` esvazia os `vars` de cada frame, tanto do
stack trace de cada exceção quanto do stack trace do próprio evento: são os argumentos da chamada, e
nenhum valor deles sai, nem filtrado. Filtrar não bastaria, porque um `runQueryCallback` leva os
bindings numa lista posicional e um nome ou uma observação não casam com padrão nenhum. Ficam a
função, o arquivo e a linha de cada frame. Em produção os `vars` já chegam vazios, porque a imagem
usa o `php.ini-production`, com `zend.exception_ignore_args = On`; o `SentryScrubber` dá o mesmo
resultado com qualquer `php.ini`.

**A exceção no `failed_jobs`.** O provider do Laravel grava `(string) $exception`, que traz o SQL
interpolado, o bloco `DETAIL` com o valor e, com `zend.exception_ignore_args` desligado, os
argumentos de cada frame. O decorador monta no lugar o mesmo formato a partir da própria exceção,
pelo `PiiScrubber::throwableReport()`: percorre a cadeia (`getPrevious()`, impressa como
`Next ...`) e, em cada exceção, passa a classe e a mensagem pelo `text()`, recoloca depois o
` in arquivo:linha` dela e reduz cada linha do stack trace à chamada sem argumentos
(`Classe->metodo()`, nunca `Classe->metodo('Mariana Teix...', Array)`). O nome da chamada vai até o
primeiro `(` fora de chaves, o que cobre método, função com namespace, `{closure:...}` e
`class@anonymous`. A redução falha fechada: linha de trace que não tem o formato de frame do PHP
sai inteira como `[filtrado]`, e frame cujo nome não se reconhece mantém o arquivo e a linha, com a
chamada como `[filtrado]`. Montar exceção por exceção é o que mantém o trace e a origem: o `text()`
corta tudo o que vem depois de `, SQL: ` e redige o bloco `DETAIL` até o fim, e aplicado ao texto
inteiro levaria junto a origem, o trace e as exceções seguintes da cadeia. Ficam a classe, o
SQLSTATE, o nome da constraint ou da coluna, a origem, os frames e, nas colunas que o decorador não
toca, `uuid`, `connection`, `queue` e `payload`. O que a barreira de texto não reconhece numa
mensagem continua nela: uma exceção cuja mensagem cita um nome próprio (`Unknown or bad timezone
(Mariana Teixeira)`) sai com ele, porque não há chave nem padrão que o identifique.

O mesmo trace sem argumentos vai ao log: a chave `trace` da exceção descrita pelo
`ScrubPiiFromLogRecord` passa pela mesma redução antes do `text()`.

O `failed-jobs:scrub-pii`, chamado a cada publicação pelo `deploy.sh` ([deploy](../deploy.md), seção
14.4), aplica às linhas antigas o `PiiScrubber::exceptionReport()`, que faz o mesmo sobre o texto já
gravado: separa a cadeia e o trace, tira o ` in arquivo:linha` do fim do cabeçalho antes do `text()`
e o recoloca depois, e usa as mesmas funções de cabeçalho e de linha de trace. Por isso o que o
decorador grava é ponto fixo do comando (rodá-lo sobre uma linha nova não muda nada), e a linha
antiga filtrada fica igual à que o decorador teria gravado. O comando atualiza só a coluna
`exception` e só da linha cujo texto muda, não apaga nada e tem `--dry-run`, que só conta. Sobre
texto ele não tem a exceção, e por isso tem um limite conhecido: separa a cadeia em `\n\nNext ` e a
mensagem do trace em `\nStack trace:\n`, e um valor gravado que contenha um desses marcadores
desloca a separação. O trecho seguinte passa pelo `text()` como cabeçalho ou pela redução como linha
de trace, que falha fechada, mas sem o corte do SQL que estava antes do marcador.

O payload das linhas antigas fica como foi gravado; o dos jobs com dado pessoal passou a ser cifrado
([documento 7](07-lgpd-privacidade.md), "Jobs que falham").

**O filtro entra duas vezes na linha de log de propósito.** Como processor ele vem antes do
`PsrLogMessageProcessor`, para o `{placeholder}` interpolado já sair filtrado — depois da
interpolação o valor perde a chave, e um nome próprio interpolado na mensagem não casa com padrão
nenhum. No handler ele é o último ponto antes da escrita, e num stack isso é o que fecha a porta: o
`createStackDriver` achata os processors de todos os canais num logger só, e o `ContextLogProcessor`
que o Laravel empilha por canal remescla `Context::all()` cru depois do filtro do canal vizinho.

Complementos que reduzem o que chega ao painel antes de qualquer filtro: `sql_bindings => false` nos
breadcrumbs e no tracing, `max_request_body_size => 'medium'` e `ignore_transactions` para
`/api/health` e `/up`, que são ruído de infraestrutura.

## O alerta ao operador

Algumas situações não são erro de código e não se resolvem sozinhas: alguém precisa agir à mão. Para
elas existe o `OperatorAlerter`, que faz duas coisas:

1. `Log::error` com a descrição e o contexto (o tipo do alerta em `alert`), que sobe ao Sentry como
   qualquer `error`;
2. e-mail (`OperatorAlertNotification`) para `billing.operator_alert_email`, a variável
   `OPERATOR_ALERT_EMAIL`. Vazia, só o log. O e-mail passa pela guarda de entregabilidade, e a falha
   ao enfileirá-lo vira outro `error` no log, sem derrubar quem alertou.

O mesmo tipo de alerta sobre o mesmo alvo (uma clínica, um checkout, uma assinatura) sai uma vez por
janela, controlada por `Cache::add` com o prazo do `OperatorAlertType::throttleMinutes()`. Cache fora do
ar não cala o alerta: na dúvida, ele sai. O contexto não leva dado pessoal: ids, valores e datas.

| Tipo | Quando | Janela |
|---|---|---|
| `trial_clinic_retained` | Clínica com teste vencido sem owner nem admin ativo que receba o aviso de eliminação | 20 h |
| `payment_webhook_not_configured` | Webhook do gateway recusado com 503 por falta do segredo ou da chave pública | 1 h |
| `payment_webhook_refused` | Cinco ou mais recusas do webhook por segredo ou assinatura inválidos em 15 minutos | 1 h |
| `payment_rejected` | Pagamento ou renovação que o gateway não confirma como esperado (cliente, valor ou produto) | 24 h |
| `unexpected_subscription` | Assinatura que não devia existir (segunda do mesmo checkout, checkout descartado pago, duplicada): cancelada, conferir reembolso | 24 h |
| `unmatched_payment` | Pagamento sem checkout nem clínica correspondente, inclusive de clínica eliminada, ou troca de plano registrada no gateway numa assinatura que nenhuma clínica tem | 24 h |
| `unexpected_renewal` | Renovação cobrada de assinatura cancelada ou substituída | 24 h |
| `payment_reversed` | Reembolso ou contestação recebidos do gateway, ou estorno registrado que só marcou o pagamento | 24 h |
| `subscription_diverged` | Assinatura no gateway diverge da local (cliente, valor, cancelamento, renovação que não se identifica), inclusive a falha de cobrança que o gateway não confirma | 24 h |
| `upgrade_charge_unapplied` | Cobrança avulsa de upgrade paga e não aplicada: conferir reembolso | 24 h |
| `gateway_plan_change_failed` | Troca de plano não registrada no gateway a tempo da renovação | 24 h |
| `gateway_plan_change_diverged` | Troca de plano registrada no gateway que não confere com a pedida pela clínica (feita fora da API, pedido desconhecido ou produto de outro plano ou ciclo) | 24 h |
| `replaced_subscription_not_canceled` | Assinatura substituída (regularização ou troca para o anual) não cancelada no gateway depois das tentativas | 24 h |
| `clinic_notice_undelivered` | Aviso por e-mail à clínica sem destinatário | 24 h |
| `clinic_notice_abandoned` | Aviso por e-mail à clínica abandonado depois das novas tentativas | 24 h |

O que cada alerta pede ao operador está no runbook do [`deploy.md`](../deploy.md) e no
[documento 19](19-assinatura-e-cobranca.md). Sem `OPERATOR_ALERT_EMAIL`, o alerta fica só no log e no
Sentry como `error`: a regra de alerta do painel ("O que está ligado no painel") olha taxa de erro e
tempo de resposta da API, não cada `error`, então não substitui este e-mail.

## O health, que é o que o monitor bate

`GET /api/health` (`routes/api.php:27`) — **sem** `/v1`, registrado de propósito fora do grupo
versionado pelo mesmo raciocínio do webhook do Resend: health é infraestrutura, não contrato
versionado da API. O endpoint sonda banco, Redis e storage, que vêm em `services`: banco ou Redis fora
responde `503` com `status: "unavailable"`, e storage fora responde `200` com `status: "degraded"`
(`HealthCheckService`). O heartbeat do worker (`queue`) e o sinal de faxina do OAuth (`oauth_cleanup`)
vêm no corpo só como informação e não mudam o código de resposta. O contrato completo está no
[`deploy.md`](../deploy.md), seção 12, e o endpoint está coberto por `tests/Feature/HealthTest.php`.

## O que está ligado no painel

Configurado pela LUX-242 em 20/10/2026, no projeto `luxclin-backend` da organização `luxclin`. O
painel é a fonte: se um valor for mudado lá, esta tabela muda junto.

| Monitor | O que olha | Link |
|---|---|---|
| API health (produção) | Uptime: `GET https://api.luxclin.app.br/api/health` a cada 5 minutos, timeout de 10 s, queda depois de 2 falhas seguidas, ambiente `production` | [10700696](https://luxclin.sentry.io/monitors/10700696/) |
| API p95 acima de 2s (produção) | `p95(span.duration) > 2000` | [10700698](https://luxclin.sentry.io/monitors/10700698/) |
| API taxa de erro acima de 5% (produção) | `failure_rate() > 0.05` | [10700699](https://luxclin.sentry.io/monitors/10700699/) |

Os dois monitores de métrica olham uma janela de 15 minutos, só o ambiente `production` e só os spans
`http.server` de transação do projeto `luxclin-backend`. As transações vêm do
`SENTRY_TRACES_SAMPLE_RATE=0.2`, que é o valor final: o p95 e a taxa de erro são calculados sobre a
amostra de 20%.

**O alerta.** "Produção: queda, erro e lentidão da API (e-mail)"
([6199227](https://luxclin.sentry.io/monitors/alerts/6199227/)) cobre os três monitores acima e manda
e-mail aos membros da organização, no máximo 1 a cada 30 minutos e sem dado pessoal. E-mail, e não
Slack, porque a integração com Slack não entra no plano gratuito. O disparo foi provado em 20/10/2026
pelo "Send Test Notification" da regra, com o e-mail recebido.

**O monitor de cron.** Só o `clinic:process-trials` manda check-in ao Sentry, pela macro
`sentryMonitor('clinic-process-trials')` do `sentry-laravel`: um no início (`in_progress`) e um no fim
(`ok` ou `error`). O check-in de início leva a configuração do monitor, com a expressão cron e o fuso
tirados do próprio agendamento, e o Sentry cria o monitor no primeiro check-in que recebe. Um cron do
host parado aparece como check-in perdido, que é o sinal que faltava: sem ele, a eliminação do teste
gratuito deixaria de acontecer sem erro nenhum. O slug é fixo, o nome do comando com `:` trocado por
`-`, para o monitor não depender do slug que o SDK derivaria. A margem do check-in e a duração máxima
não são passadas à macro, então ficam no padrão do Sentry. O `sentryMonitor` vem depois do `onFailure`
da rotina, para o `Log::error` dela rodar antes do check-in de erro.

**Por que só essa rotina.** O plano gratuito do Sentry tem 1 monitor de cron (cada extra
custa US$ 0,78). Decisão de 20/10/2026: o monitor fica na `clinic:process-trials`, a única rotina que
elimina a clínica inteira, prontuário incluso
([18-teste-gratuito-ciclo-de-vida.md](18-teste-gratuito-ciclo-de-vida.md)). As outras sete
(`ml:build-features`, `billing:reconcile`, `billing:process`, `clinic:discard-expired-registrations`,
`portal:discard-expired-registrations`, `appointments:send-reminders` e `clients:expire-exports`)
não têm monitor: a falha delas sai no `Log::error` do `onFailure`, que chega ao Sentry pelo
`sentry_logs`. Um cron do host parado aparece para elas só pelo monitor da `clinic:process-trials`,
que roda no mesmo cron. Antes da decisão de 20/10, as cinco primeiras dessa lista também mandavam
check-in; se um deploy daquela época tiver criado os monitores delas no painel, eles são apagados à mão
em Crons.

Sem DSN (dev, CI e teste) a integração fica inativa e o agendamento roda igual, sem check-in. O
monitor só aparece em Crons, no painel, depois da primeira execução publicada.

Limites do plano gratuito (Developer), conferidos em https://sentry.io/pricing/ em 20/10/2026:

| Item | Cota |
|---|---|
| Erros | 5 mil por mês |
| Logs | 5 GB, com lookback de 30 dias |
| Spans | 5 milhões |
| Monitor de uptime | 1 |
| Monitor de cron | 1 (extra a US$ 0,78) |
| Monitores de métrica | 20 |
| Usuários na organização | 1 |
| Histórico | 30 dias |
| Alerta | só por e-mail, sem integrações (Slack fora) |

A conta está no teste de 14 dias do plano Business até ~29/10/2026; depois dele cai no gratuito, e
o que está ligado no painel e no código já cabe nessas cotas. O `SENTRY_TRACES_SAMPLE_RATE=0.2`
recorta o volume de **transação de performance**, que tem cota própria. Ele não protege o teto de
5 mil erros: erro sobe independentemente dessa taxa, porque quem amostraria erro é o `sample_rate`,
que este projeto não configura e cujo default é `1.0`.

### A ressalva do 503 de manutenção

Em modo de manutenção o `/api/health` responde o 503 de manutenção **sem nem chegar ao controller**:
o `PreventRequestsDuringMaintenance` é middleware global no Laravel 12 e o `bootstrap/app.php` não
exclui o health dele ([09-fila-e-worker.md](09-fila-e-worker.md)). Um monitor de uptime lendo isso
acusa queda.

**Decisão: aceito como ruído conhecido, e na prática ele não deve aparecer.** A ordem de publicação
registrada no doc 09 (`pull`, `migrate --force`, `up -d`) não usa `artisan down`, então a janela de
deploy não põe a aplicação em manutenção. O 503 só aparece se alguém rodar `down` à mão — e aí a
queda é real, o monitor está certo em acusar. Se a publicação passar a usar `down`, esta decisão
muda: o deploy precisará silenciar o monitor na janela, e esta seção precisa ser reescrita.

## O que não está aqui

- **Dashboard com dado de produção** para o Demo Day: depende de tráfego real no ambiente publicado.
