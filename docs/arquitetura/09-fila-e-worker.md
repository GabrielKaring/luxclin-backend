# 9. Fila e worker: execução e supervisão na VPS

Este documento é a decisão de referência sobre **como o consumidor da fila roda em
produção e quem garante que ele continua rodando**. Ele existe para que o provisionamento
(LUX-99) e a troca do driver para Redis (LUX-194) sejam executados sem reabrir escolhas.

**Como ficou na produção:** os blocos das decisões abaixo são o desenho de referência. O que roda
na VPS é o [`docker-compose.prod.yml`](../../docker-compose.prod.yml), publicado pelo
`deploy/deploy.sh`, e a operação está em [`docs/deploy.md`](../deploy.md), seção 14. Na VPS, todo
comando `docker compose` leva `-f docker-compose.prod.yml`, que é o nome do arquivo lá; os
comandos deste documento já vêm assim.

## O problema

**Esta seção descreve o estado de antes da LUX-194**, que é o que motivou o documento; o que foi
entregue está nas decisões abaixo e no resumo executável.

Nenhum worker de fila rodava. O `docker-compose.yml` versionado tinha apenas `laravel.test`,
`pgsql` e `mailpit`, e o `.env.example` trazia `QUEUE_CONNECTION=database`. As cinco notificações
transacionais do sistema são `ShouldQueue`:

- `app/Notifications/InviteUserNotification.php`
- `app/Notifications/ClinicOnboardingNotification.php`
- `app/Notifications/PasswordResetNotification.php`
- `app/Notifications/PasswordChangedNotification.php`
- `app/Notifications/LoginLockedNotification.php`

Sem worker, elas ficam paradas na tabela `jobs`, e **não** em `failed_jobs`. A requisição HTTP
responde com sucesso, nada é registrado como erro e o e-mail nunca sai. É a pior forma de falha
possível: silenciosa, e justamente no caminho que dá acesso ao sistema (convite de usuário e
convite de onboarding da clínica).

## Ambiente alvo

Deploy por Docker Compose em VPS única, com aplicação, Postgres, Redis e worker na mesma máquina.
Um processo por container, então não há `systemd` nem `supervisord` no meio: **o supervisor é a
política de restart do próprio Compose**, e o worker é um serviço dedicado que reusa a imagem da
aplicação com `command` próprio.

## Decisões fechadas antes deste documento

- **Broker é Redis** (LUX-194). Cloudflare Queues foi avaliado e descartado: o consumidor pull é
  polling, então não elimina o processo supervisionado, e Worker do Cloudflare não roda Laravel.
- **Redis exclusivo da fila**, serviço próprio, não compartilhado com cache nem sessão.
- **Horizon fica fora**: sobe processo mestre, supervisores e workers, ou seja três a quatro
  processos PHP para observar um consumidor só. O substituto é `queue:work` supervisionado pelo
  Compose, mais `failed_jobs` e o log diagnosticável entregue na LUX-193.
- **`maxmemory-policy` do Redis é `noeviction`**, com persistência ligada, para que restart do
  serviço não descarte job pendente.

## Decisão 1: os serviços de Redis e de worker no Compose

Os dois blocos abaixo são a fonte que a LUX-99 copia para o Compose de produção. O Compose local
versionado é o gêmeo deles, com os desvios listados no fim desta decisão.

```yaml
redis:
    image: 'redis:7-alpine'
    command:
        - redis-server
        - '--appendonly'
        - 'yes'
        - '--maxmemory'
        - '96mb'
        - '--maxmemory-policy'
        - 'noeviction'
        - '--requirepass'
        - '${REDIS_QUEUE_PASSWORD}'
    restart: unless-stopped
    volumes:
        - 'redis-data:/data'
    healthcheck:
        test: ['CMD', 'redis-cli', '-a', '${REDIS_QUEUE_PASSWORD}', '--no-auth-warning', 'ping']
        interval: 10s
        timeout: 5s
        retries: 3
        start_period: 10s
    deploy:
        resources:
            limits:
                memory: 128M
```

O `volumes: - 'redis-data:/data'` acima pede a entrada correspondente no bloco `volumes:` de topo
do Compose de produção. Sem o volume nomeado, o AOF vive no filesystem efêmero do container e a
promessa de "restart não descarta job pendente" deixa de valer na primeira recriação.

Duas omissões deliberadas no bloco, para não serem lidas como esquecimento: ele **não** declara
`networks:`, porque a topologia de rede do Compose de produção é definida pela LUX-99 e não por
este documento — o único requisito é que aplicação, worker e Redis compartilhem uma rede interna;
e o `restart: unless-stopped` aparece aqui mas não no `redis` local, onde o default do Sail já
serve.

```yaml
worker:
    image: '${APP_IMAGE}'          # a mesma imagem da aplicação, publicada pelo CI
    command:
        - php
        - artisan
        - queue:work
        - redis
        - '--tries=3'
        - '--backoff=30,120'
        - '--timeout=60'
        - '--sleep=3'
        - '--max-jobs=500'
        - '--max-time=3600'
        - '--memory=128'
    restart: unless-stopped
    stop_grace_period: 70s
    env_file: .env
    depends_on:
        redis:
            condition: service_healthy
        pgsql:
            condition: service_healthy
    deploy:
        resources:
            limits:
                memory: 192M
    logging:
        driver: json-file
        options:
            max-size: 10m
            max-file: '3'
    # Opt-in, desligado por padrão. Só ligue junto de algo que aja sobre o `unhealthy`
    # (autoheal ou alerta) — ver decisão 3. Cada execução é um bootstrap completo do
    # Laravel dentro deste container, e o cap de 192M vale para o cgroup inteiro.
    # healthcheck:
    #     test: ['CMD', 'php', 'artisan', 'queue:heartbeat-check', '--this-worker']
    #     interval: 60s
    #     timeout: 10s
    #     retries: 3
    #     start_period: 30s
```

No `docker-compose.prod.yml` o worker não repete o `queue:work` no `command`: a imagem de produção
(PHP 8.4, `docker/prod/Dockerfile`) tem um entrypoint com três papéis, e o serviço declara só
`command: worker`. Os flags são os mesmos do bloco acima, em `docker/prod/entrypoint.sh`, e a imagem é
`ghcr.io/gabrielkaring/luxclin-backend:${BACKEND_TAG}`, a mesma do `app`. O `healthcheck` comentado
não foi para o compose de produção: ligá-lo continua sendo a decisão da decisão 3.

Pontos do serviço de Redis que **não** podem ser copiados do Compose local:

- **Sem `ports` em produção.** O bloco local publica `${FORWARD_REDIS_PORT:-6379}:6379` porque é
  assim que se inspeciona a fila da máquina de desenvolvimento. Em VPS isso é regressão de
  segurança: o Docker publica em `0.0.0.0` e escreve a regra de `iptables` **por baixo** do ufw,
  então a porta fica aberta na internet mesmo com o firewall fechado. A aplicação e o worker
  alcançam o Redis pela rede interna do Compose, que não precisa de porta publicada. Se a
  inspeção manual for realmente necessária, o mínimo aceitável é `127.0.0.1:6379:6379`, e o
  acesso passa a ser por túnel SSH.
- **`requirepass` obrigatório, com a senha da conexão `queue`.** O `.env.example` traz
  `REDIS_QUEUE_PASSWORD=null`, coerente com o Redis local sem senha numa rede de containers
  isolada. A senha de produção é a `REDIS_QUEUE_PASSWORD`, que é a chave que a conexão `queue` de
  `config/database.php` lê — **não** a `REDIS_PASSWORD`, que pertence às conexões `default` e
  `cache`. Trocar uma pela outra dá erro de autenticação só no worker, com a aplicação HTTP
  respondendo bem. E, com a senha ligada, o `healthcheck` precisa de `-a ${REDIS_QUEUE_PASSWORD}`
  e do `--no-auth-warning`: `redis-cli ping` sem credencial responde `NOAUTH` e sai com código
  diferente de zero, o que deixa o serviço permanentemente `unhealthy` e trava o
  `condition: service_healthy` do worker no `depends_on`. É o tipo de detalhe que só aparece na
  hora do deploy, por isso está registrado aqui. Atenção ao **contexto** em que a variável é
  resolvida: no bloco do `redis` ela é interpolada pelo Compose, que lê o `.env` ao lado do
  `docker-compose.yml`, enquanto o worker a recebe pelo `env_file`. São mecanismos diferentes — se
  ela existir só no `.env` da aplicação, a interpolação vira string vazia e o Redis sobe **sem
  senha**, com um `WARN` fácil de perder no meio do `up -d`.
- **`appendonly yes` com `noeviction`.** É o par que garante o que a decisão de broker prometeu:
  restart do serviço não descarta job pendente, e Redis cheio recusa escrita nova em vez de
  apagar job antigo para abrir espaço. Ver a ressalva sobre folga de memória na decisão 4.

Pontos do worker que não são estéticos e precisam ser respeitados:

- **`--timeout` menor que `retry_after`.** O `retry_after` da conexão `redis` em
  `config/queue.php` é 90 segundos (`REDIS_QUEUE_RETRY_AFTER`). Com `--timeout=60` existe folga:
  se o inverso acontecer, o Laravel devolve o job para a fila enquanto o worker ainda o executa,
  e o e-mail sai duas vezes.
- **`--tries=3` com `--backoff=30,120`.** Três tentativas espaçadas cobrem indisponibilidade
  curta do Resend. Na terceira falha o job cai em `failed_jobs` e o `failed()` da
  `LogsDeliveryFailure` registra o motivo. Sem `--tries` o job tenta para sempre e a falha
  volta a ser invisível. O backoff tem um valor a menos que o `--tries` de propósito:
  `Worker::calculateBackoff` indexa o array por `attempts() - 1`, então a espera só existe
  entre tentativas, e um terceiro valor nunca seria lido. O valor era `30,120,600` quando esta
  decisão foi escrita, e o terceiro elemento era inalcançável.
- **Sem `--queue`.** O nome da fila vem de `queue.connections.<conexão>.queue`, a mesma chave
  que o `dispatch` da aplicação lê. Fixar a fila no comando abre espaço para o worker consumir
  uma fila diferente da que a aplicação alimenta, sem erro nenhum.
- **`stop_grace_period` maior que `--timeout`.** O Docker manda SIGTERM e mata com SIGKILL 10
  segundos depois, e 10 segundos é menos que o `--timeout=60` que um job tem direito de usar.
  Job morto no meio fica reservado até o `retry_after` e volta para a fila: se o envio já tinha
  sido aceito, o e-mail sai duas vezes. Como a decisão 2 recria o container a cada publicação,
  isso aconteceria em todo deploy. Os `70s` são o `--timeout` mais folga para o encerramento, e
  seguem abaixo do `retry_after` de 90s.
- **`env_file` em vez de `environment` item a item.** O worker precisa exatamente das mesmas
  variáveis da aplicação, incluindo `RESEND_API_KEY`. Divergência entre os dois conjuntos é
  fonte clássica de "funciona no HTTP e falha na fila". No Compose local o `env_file` não
  aparece porque o `.env` já chega pelo bind mount de `.:/var/www/html`, junto do código.
- **Conexão interpolada no ambiente local.** O serviço local recebe `${QUEUE_CONNECTION:-redis}`
  no lugar do `redis` fixo, para o worker consumir a mesma conexão que a aplicação despacha.
  O efeito colateral a conhecer: `QUEUE_CONNECTION=sync` no `.env` faz os jobs rodarem inline no
  request e deixa o worker girando em vazio, sem erro nenhum.
- **`image` fixada em variável, não `build`.** O build acontece no CI (LUX-99, CA 01) e a VPS só
  baixa a imagem. Rodar `composer install` e build de assets em VPS de 1 GB a 2 GB compete com
  Postgres e Redis por memória durante a publicação.
- **`healthcheck` só no bloco de produção, e comentado lá.** O worker local não declara
  `healthcheck` nenhum, e o de produção o traz desligado. O comando `queue:heartbeat-check` existe
  desde a LUX-194, então a ausência não é mais falta de ferramenta: é que o Compose **não**
  reinicia container `unhealthy` por si próprio, e sem autoheal nem alerta o estado só existe para
  quem rodar `docker compose -f docker-compose.prod.yml ps` — a mesma audiência do campo `queue` do `/api/health`, que não
  gasta processo nenhum. Ligar antes disso é pagar um bootstrap de Laravel por minuto dentro do
  cap de memória do worker em troca de um sinal que ninguém lê.
- **`image` literal e ausência de `build` no bloco local.** No Compose local o worker declara
  `image: 'sail-8.4/app'` e nenhuma seção `build`, porque reusa a imagem que o `laravel.test`
  constrói — no `sail up` completo a fase de build roda antes da de criação e funciona. O efeito
  colateral a conhecer: `docker compose up worker` isolado, em clone novo que ainda não construiu
  a imagem, tenta **baixar** `sail-8.4/app` de registry e falha com erro que não explica a causa.
  Em produção o problema não existe, porque a imagem vem do registry de propósito.

## Decisão 2: comportamento na publicação

**O caminho oficial é recriar o container do worker na publicação**, junto da aplicação:

```bash
docker compose -f docker-compose.prod.yml pull app worker
docker compose -f docker-compose.prod.yml up -d --no-deps app worker
```

Recriar o container é o que garante que o código novo entra: o processo PHP carrega o código uma
vez e o mantém em memória pelo resto da vida, então worker que sobrevive ao deploy continua
executando a versão anterior por tempo indeterminado.

`php artisan queue:restart` **não** é o caminho oficial. Ele funciona (grava um timestamp no cache
e o worker se encerra ao terminar o job corrente), mas depende de a aplicação e o worker
compartilharem o mesmo store de cache e de o processo estar sob supervisão que o levante de novo.
Fica registrado como saída de emergência: se em algum momento a publicação não recriar o worker,
`queue:restart` é o comando que evita código antigo em execução.

Ordem da publicação, que o `deploy/deploy.sh backend <tag>` executa:

1. `pull` da imagem nova.
2. `migrate --force` em container efêmero da imagem nova
   (`docker compose -f docker-compose.prod.yml run --rm --no-deps -T app migrate`).
3. `up -d --no-deps app worker`.
4. Espera do `/api/health` pela rede interna; sem resposta `2xx` nem `3xx` no prazo, volta à tag e à config
   anteriores ([`deploy.md`](../deploy.md), seção 14.4). O estado do worker não entra nessa decisão
   (decisão 3).

Migração antes do worker novo importa porque job serializado pela versão anterior é desserializado
pela versão nova: o schema precisa já aceitar os dois.

## Decisão 3: detecção de worker vivo mas sem consumir

`restart: unless-stopped` cobre o processo que **morre**. Não cobre o processo vivo que parou de
consumir, que é a falha mais provável (conexão com Redis pendurada, job travado em I/O sem
timeout, worker esperando por lock). A supervisão tem duas camadas.

**Camada 1, reciclagem preventiva.** `--max-jobs=500`, `--max-time=3600` e `--memory=128` fazem o
worker terminar por conta própria, e o Compose o recria. Um processo que vive no máximo uma hora
não acumula vazamento. Essa camada é grátis e resolve a maior parte dos casos, mas tem um limite
que importa para a decisão da camada 2: os três são avaliados **entre** iterações do laço
(`Worker::stopIfNecessary`), então não resgatam worker pendurado **dentro** de um job. Esse caso é
do `--timeout`, com o alarme do `pcntl` armado depois que o job é reservado. E, como o alarme só
entra aí, pendurada no próprio `pop` fica com o `read_timeout` da conexão `queue`: estourado ele,
o `getNextJob` reporta, dorme 1s e devolve o laço, onde a camada 1 volta a valer.

**Camada 2, heartbeat.** O worker registra a própria batida num conjunto ordenado no Redis da fila
no evento `Queue::looping`, represado pelo intervalo descrito abaixo, e é considerado vivo enquanto
a batida couber na janela de `queue.heartbeat.ttl`. Worker vivo e ocioso continua batendo, porque
o laço segue girando com a fila vazia; worker pendurado para de bater. É essa distinção que o
tamanho da fila não consegue fazer.

Duas escolhas de custo, porque isto roda numa VPS:

- **Escreve no máximo a cada `queue.heartbeat.interval` (20s), não a cada iteração.** Com a fila
  vazia o laço gira a cada `--sleep=3`, e com a fila cheia gira **por job** — sem a trava seria um
  round-trip ao Redis por e-mail enviado, e o custo cresceria junto com o volume. Medido: 3
  escritas por minuto, independentes da carga. A trava vive na instância, e por isso o serviço é
  singleton no container.
- **A invariante é `interval + read_timeout + --timeout < ttl`** (20 + 1,5 + 60 < 90), não
  `ttl > --timeout`. O pior intervalo entre duas batidas é uma batida no limite da trava, o `pop`
  seguinte gastando o `read_timeout` da conexão antes de reservar, e então um job ocupando o
  `--timeout` inteiro — a ordem do laço é `Looping` → `getNextJob` → job. TTL abaixo dessa soma
  marcaria de parado um worker que está só trabalhando. A invariante está cravada em
  `tests/Unit/Config/QueueWorkerSupervisionTest.php`.
- **O `--timeout` depende da `pcntl`.** É ela que arma o alarme que interrompe job estourado; sem
  a extensão na imagem, um job pode passar dos 60s e o worker aparece parado estando são. A
  imagem do Sail tem; **a imagem de produção da LUX-99 precisa ter**, junto do `phpredis`.

**Uma entrada por worker, não uma chave global.** O membro do conjunto é o hostname do container e o
score é o instante da batida, então acrescentar worker não exige mudar nada: o `/api/health` reporta
quantos estão vivos (`workers_alive`) e a batida mais recente, e o `queue:heartbeat-check
--this-worker` responde só pelo container onde roda — que é o que um healthcheck precisa, porque
worker irmão vivo não pode pintar de saudável o processo pendurado que está sendo checado. Sem o
flag, o comando responde pelo deploy inteiro. A poda das entradas vencidas acontece na própria
batida, na mesma ida ao Redis, e o conjunto ocupa 128 bytes com um worker.

Duas premissas dessa contagem, para não surpreender quem operar: a janela compara o relógio de
quem escreve com o de quem lê, e vale porque worker e aplicação são containers do **mesmo host**
(container não tem relógio próprio) — separá-los em máquinas diferentes exigiria usar o `TIME` do
Redis, ao custo de um round-trip. E, como o membro é o hostname do container, logo depois de um
`up -d` a entrada do container antigo ainda está lá: o `workers_alive` mostra **um a mais por
container substituído**, e não por "alguns segundos" — a poda só remove o que caiu fora da janela,
então a entrada órfã sobrevive até `queue.heartbeat.ttl` (90s). Observado na medição do CA 08 da
LUX-194, com
dois consumidores efêmeros: o campo reportou `3` — os dois efêmeros mais a entrada órfã do
persistente, que estava parado mas ainda dentro da janela — e voltou sozinho a `1` quando as
entradas venceram. O `--this-worker` não é afetado.

O sinal tem **duas saídas, e só uma está ligada**. A ligada é o campo `queue` do `/api/health`
(`worker`, `workers_alive` e `last_heartbeat_at`), que não custa processo nenhum porque a
requisição já existe — são 0,22 ms de Redis sobre uma resposta de ~20 ms. A desligada é o
`healthcheck` do container, que roda `queue:heartbeat-check --this-worker` e sai com código
diferente de zero quando a batida saiu da janela; ele fica **comentado** no bloco de produção da
decisão 1, e o Compose local não o declara.

**Por que nasce desligado.** O Compose não reinicia container `unhealthy` por conta própria (isso
é Swarm), e não há autoheal nem alerta no projeto. Sem alguém que aja sobre o estado, o
`unhealthy` só é visto por quem rodar `docker compose -f docker-compose.prod.yml ps` — a mesma audiência do campo do
`/api/health` — e cada execução custa um bootstrap completo do Laravel dentro do container do
worker, disputando o cap de 192M com o próprio worker. Numa VPS de 2 GB isso é gasto recorrente
sem consumidor. **Ligar o `healthcheck` é a mesma decisão que adotar o autoheal**, e as duas
pertencem à LUX-99.

**O worker para de bater em manutenção e em pausa.** Em `Worker::daemonShouldRun` o evento
`Looping` é o último operando de uma cadeia `||`, então com `php artisan down` (sem `--force` no
`command:`) ou com o worker pausado por SIGUSR2 ele nem chega a ser despachado, e a chave expira
com o processo vivo e são.

Quem enxerga esse `stale` depende da saída, e as duas **não** são equivalentes aqui:

- pelo `queue:heartbeat-check` (manual hoje, `healthcheck` se for ligado) o `stale` aparece nos
  dois casos, porque o comando não passa por middleware HTTP. Com `healthcheck` ligado e autoheal,
  `down` demorado vira ciclo de reinício do worker justamente na janela de publicação — é o
  segundo motivo de ele nascer desligado;
- pelo `/api/health` só no caso da pausa. Em manutenção o endpoint sequer chega ao controller: o
  `PreventRequestsDuringMaintenance` é middleware **global** no Laravel 12 e o `bootstrap/app.php`
  não exclui `/api/health` dele, então a resposta é o 503 de manutenção, sem campo `queue`
  nenhum. Verificado com `artisan down` no ambiente local.

A consequência prática para a LUX-99 é maior que o heartbeat: **o `/api/health` inteiro responde
503 sob `down`**, então a publicação não pode pôr a aplicação em manutenção enquanto o health
check que decide o rollback estiver rodando. A ordem da decisão 2 (`pull`, `migrate --force`,
`up -d`) não usa `down`, e é mais um motivo para não introduzi-lo.

Enquanto o `healthcheck` não é adotado, a checagem de dentro do container é manual:

```bash
# deploy inteiro: 0 se qualquer worker bateu na janela
docker compose -f docker-compose.prod.yml exec worker php artisan queue:heartbeat-check

# só o worker deste container, que é o modo do healthcheck
docker compose -f docker-compose.prod.yml exec worker php artisan queue:heartbeat-check --this-worker

# 1 = parado ou ilegível, nos dois modos
```

O heartbeat mora no Redis da fila, não no de cache, para que a queda do servidor que guarda os
jobs derrube o sinal junto.

Falha ao **gravar** o heartbeat é engolida de propósito. O listener de `Queue::looping` roda fora
do `try` que o `Worker::daemon` usa para atravessar instabilidade da conexão de fila, então
exceção ali mataria o processo: um blip do Redis derrubaria o worker que o heartbeat existe para
observar, e em ciclo de reinício o estado `stale` nunca chegaria a aparecer. Sem escrita a chave
expira sozinha e o estado vira `stale`. A causa não se perde, porque o `getNextJob` falha
na mesma conexão e reporta a exceção. Falha ao **ler** é diferente: aí o estado é `unknown`, com o
motivo em `Log::warning`.

O mesmo estado aparece como campo informativo `queue` do `/api/health` (`worker`: `ok`, `stale` ou
`unknown`, mais `workers_alive` e `last_heartbeat_at`). Ele fica **fora** de `services` e não
altera o status HTTP: a LUX-99 faz rollback quando o health check falha, e worker parado não pode
derrubar o deploy de uma aplicação que responde bem. Por isso a conexão `queue` de
`config/database.php` declara `timeout` e `read_timeout`: sem eles, Redis que some sem recusar a
conexão penduraria o `/api/health` no timeout de TCP do sistema, e o campo que não pode derrubar
o deploy pelo status o derrubaria pela latência.

Alternativa avaliada e **descartada como mecanismo principal**: `php artisan queue:monitor`. Ele
mede o tamanho da fila e dispara `QueueBusy`, o que responde "a fila está atrasada", não "o worker
morreu". Fila pequena com worker parado passa pelo monitor sem alarme. Quando este documento foi
escrito ele também exigia um runner periódico que o projeto não tinha; hoje o scheduler roda pelo
cron do host (decisão 7), e ligá-lo custaria uma entrada no `routes/console.php`, não um processo.
Fica registrado como complemento útil quando houver volume real de jobs, não como a detecção.

**Recuperação.** O Compose v2 não reinicia container marcado como `unhealthy` por si próprio (isso
é comportamento de Swarm). Portanto o `healthcheck`, uma vez ligado, apenas **detecta**, e a
recuperação automática precisa de um dos dois:

- um sidecar de autoheal, que observa containers `unhealthy` e os reinicia. Custo: um container
  minúsculo, e ele precisa do socket do Docker montado, o que é uma superfície de risco a
  aceitar consciente;
- ou reinício manual (`docker compose -f docker-compose.prod.yml restart worker`) a partir do alarme.

**Recomendação:** subir sem o sidecar e sem o `healthcheck` num primeiro momento, lendo o estado
pelo campo `queue` do `/api/health`, e adotar os dois juntos se worker pendurado acontecer na
prática — o `healthcheck` sem autoheal detecta para ninguém, e o autoheal sem `healthcheck` não
tem o que observar. A camada 1, o `--timeout` e o `read_timeout` da conexão já limitam o tempo
máximo de um worker ruim a uma hora, o que torna o risco tolerável para a escala do projeto.

**Relação com o `/api/health` da LUX-99 (CA 04):** o estado do worker **não** entra no status HTTP
do endpoint. A LUX-99 faz rollback automático quando o health check falha (CA 05), e worker parado
não deve derrubar o deploy de uma aplicação que está respondendo bem. Por isso o `queue` do
`HealthController` (`app/Http/Controllers/Api/V1/HealthController.php`) é um campo de topo, **fora
do `services`**, que é o array de onde sai o código de resposta. Os checks de `redis` e de
`storage` entraram em `services` com a LUX-99 (Redis fora derruba para `503`, storage fora mantém
`200` com `degraded`); o `queue` continuou de fora.

## Decisão 4: tetos de recursos e orçamento de memória

Limites propostos por serviço, para que um worker em fuga não estrangule o Postgres:

| Serviço | Limite | Observação |
|---|---|---|
| aplicação (nginx + php-fpm) | 512 MB | ajustar `pm.max_children` ao limite, não ao host |
| pgsql | 512 MB | folga menor do que parece: 214 MB ocioso, parte disso cache reclamável |
| redis (fila) | 128 MB | `maxmemory` em 96 MB, `noeviction`, persistência ligada |
| worker | 192 MB | `--memory=128` faz o worker sair antes de o container ser morto |
| reverb (WebSocket) | 128 MB | processo de longa duração; ocioso, cerca de 56 MB na imagem do Sail ([documento 20](./20-tempo-real-websocket.md)) |

Soma dos limites dos quatro primeiros: cerca de 1,3 GB. No `docker-compose.prod.yml` o nginx saiu do
`app` para um serviço próprio, de 128 MB, e entraram o front (`web`, 512 MB), o ML (`ml`, 384 MB) e
o servidor de WebSocket (`reverb`, 128 MB): a soma da pilha inteira é de cerca de 2,5 GB. O `--memory=128` do worker existe justamente para o processo se
encerrar por decisão própria antes de o kernel matá-lo por exceder o limite do container: worker
morto pelo OOM killer pode deixar job em estado reservado até o `retry_after`.

Duas ressalvas sobre esses números, para que a LUX-99 não os leia como margem maior do que é:

- **O `maxmemory` de 96 MB não é o consumo máximo do Redis.** Ele contabiliza o dataset, e fica
  de fora tanto o buffer de rewrite do AOF quanto o copy-on-write do fork que o
  `BGREWRITEAOF` faz. Dataset perto do teto no momento do rewrite é o caminho clássico para o
  OOM killer levar o Redis dentro do cap de 128 MB. Na carga atual é irrelevante — o payload dos
  jobs são notificações de e-mail e nunca se aproxima de 96 MB — mas se algum dia entrar job com
  payload grande, o teto do dataset precisa cair bem abaixo da metade do limite do container.
- **O `--memory=128` do worker mede a arena do PHP, não o RSS do processo.** O valor é comparado
  com `memory_get_usage(true)`, então binário, extensões, opcache e buffers do phpredis ficam
  fora da conta. A ordem está certa (128 < 192), só que a folga real até o cap de 192 MB é da
  ordem de 60 MB, e não os 64 MB que a subtração direta sugere.
- **Se o `healthcheck` da decisão 3 for ligado, ele gasta dessa mesma folga.** Cada execução sobe
  um segundo processo PHP com bootstrap completo do Laravel **dentro do container do worker**, e o
  cap de 192 MB vale para o cgroup inteiro, não por processo. É uma das razões de ele nascer
  desligado. Quem ligar mede de novo com ele de pé e sobe o cap para 256 MB se o pico somado
  chegar perto do teto.

**Estimativa de consumo em repouso**, para dimensionar o plano (valores de referência, não
medição):

| Faixa de plano | Veredito |
|---|---|
| 1 GB | insuficiente. A soma dos limites já passa do total, e não sobra margem para picos nem para o `migrate` da publicação |
| 2 GB | suficiente para o conjunto atual, com folga de cerca de 30 por cento sobre os limites |
| 4 GB | confortável, com espaço para um segundo worker ou para um container de scheduler, se um dia ele sair do cron do host (decisão 7) |

### Medição executada (LUX-194, 2026-09-03)

Conjunto completo de pé, `docker stats --no-stream` após cinco minutos ocioso, 200 notificações de
convite enfileiradas e nova coleta com o worker consumindo. Dois desvios da metodologia prescrita,
para não serem lidos como cumpridos:

- **os limites da tabela acima não estavam todos aplicados.** No Compose local só `redis` (128M) e
  `worker` (192M) declaram `deploy.resources.limits`; aplicação e Postgres rodaram sem teto;
- **quem consumiu foi um container efêmero criado a partir do serviço `worker`** (`docker compose
  run worker`), com o worker persistente parado e o mailer apontado para o Mailpit — o `.env` local
  envia pelo Resend, e 200 e-mails reais não são aceitáveis numa medição. O efêmero usa a mesma
  imagem e os mesmos flags, mais `--stop-when-empty`, e **carrega o cap do serviço**: o
  `docker inspect` do container mostra `HostConfig.Memory = 201326592`, ou seja, os 192 MiB. A
  rodada usou mais de um efêmero, em execuções separadas — a da carga, a da verificação de falha
  e a da linha de base ociosa —, e é daí que vem o `workers_alive` em 3 citado na decisão 3.

| Serviço | Ocioso | Fila cheia, worker parado | Consumindo | Teto no Compose local |
|---|---|---|---|---|
| aplicação (`laravel.test`) | 40,8 MB | 40,8 MB | 40,8 MB | sem teto |
| pgsql | 214,1 MB | 214,1 MB | 212,0 MB | sem teto |
| redis (fila) | 5,9 MB | 6,0 MB | 6,3 MB | 128 MB |
| worker (persistente) | 49,9 MB | — (parado) | — | 192 MB |
| worker (efêmero, o que consumiu) | 50,3 MB | — | **66,0 MB** | 192 MB |
| **soma dos quatro** | **310,7 MB** | — | **325,1 MB** | — |

O `mailpit` (11,6 MB ocioso, 32,6 MB com as 200 mensagens retidas) fica **fora** da soma: ele não
existe em produção, onde o envio sai pelo Resend. A queda de 2,0 MB do Postgres entre ocioso e
consumindo é ruído de coleta, porque o working set inclui cache de página, que é reclamável —
carga de fila praticamente não toca o banco, que é o que a coluna mostra.

Leitura dos números:

- **O worker não é o gargalo.** Contra o cap de container de 192 MB, o efêmero que consumiu os 200
  jobs ficou em 66,0 MB — a maior de três amostras de `docker stats --no-stream` colhidas durante o
  consumo (66,0 / 65,3 / 62,3), não um pico contínuo. Comparado com **ele mesmo ocioso e com a fila
  vazia** (50,3 MB), consumir os 200 jobs custou 15,7 MB, sem acumular ao longo da execução.
  Atenção ao que este número **não** diz: o `MEM USAGE` do `docker stats` é o working set do
  cgroup (inclui parte do cache de página), e o `--memory=128` do worker é medido em
  `memory_get_usage(true)`, que é só a arena do PHP — grandezas diferentes, pela ressalva acima.
  A medição valida o cap de container de 192 MB, e **não** a arena de 128 MB.
- **O serviço mais folgado é o Redis**, com margem larga. É o `used_memory` do `INFO memory` que o
  `maxmemory` de 96 MB governa, não os 6,0 MB de working set do container: o dataset inteiro vai de
  **1,51 MB** com a fila vazia a **1,76 MB** com os 200 jobs enfileirados. Ou seja, as duzentas
  notificações custaram **0,25 MB**, pouco mais de 0,25% do teto do dataset — confirma na prática a
  previsão da decisão 4 de que o payload é irrelevante nesta carga.
- **A soma medida é um piso ocioso, não um teto sob carga.** Ela não "confirma" o orçamento de
  1,3 GB da tabela: nada nela o contradiz, que é coisa diferente. A recomendação de 2 GB continua
  apoiada na soma dos limites, que é como nasceu.

**O que esta medição não cobre — e a LUX-99 precisa saber antes de contratar.** Dos quatro
serviços, só o Redis e o worker foram medidos contra **um teto aplicado** — e, no caso do worker,
apenas o cap de container: a arena de 128 MB do `--memory`, que é o que de fato encerra o processo,
segue sem validação, e quem quiser validá-la mede `memory_get_usage(true)` dentro do processo, não
`docker stats`. Os outros dois:

- **aplicação:** medida praticamente ociosa, sem carga HTTP, e na imagem do Sail (volume montado,
  dependências de desenvolvimento), não na imagem de produção que a linha de 512 MB orçamenta.
  Quem dimensiona esse serviço é o `pm.max_children` do php-fpm sob tráfego real;
- **pgsql:** medido ocioso e **sem** o teto de 512 MB aplicado. O pico em produção é função de
  `max_connections` e de trabalho real, não de um container parado.

Ou seja: o CA 08 da LUX-194 está cumprido como **medição de piso ocioso mais validação de que fila
e worker
não são o risco**. Ficam como pendência nominal da LUX-99, que é quem terá imagem de produção e
tráfego real: a aplicação sob carga HTTP e o Postgres com o teto de 512 MB aplicado e conexões
de verdade.

**Também verificados nesta rodada**, com o mailer forçado para o Mailpit e o worker persistente
parado: as 200 notificações saíram do Redis, foram consumidas e entregues (LUX-194, CA 01), e um
job com
destino SMTP inválido esgotou as três tentativas, aterrou em `failed_jobs` com a
`TransportException` como motivo e voltou a ser entregue depois de `queue:retry` (LUX-194, CA 04).

Recomendação de contratação, à luz da estimativa: **2 GB de RAM**, com o build sempre no CI e
nunca na VPS.

## Decisão 5: leitura do log de falha de entrega

Em container o log precisa sair pelo stdout/stderr, não para arquivo dentro do container, que
desaparece a cada recriação. Em produção (decisão de 01/10/2026, que substituiu o
`LOG_STACK=stderr` original deste documento):

```dotenv
LOG_CHANNEL=stack
LOG_STACK=json,sentry_logs
LOG_LEVEL=info
```

O canal `json` escreve uma linha JSON por evento em `php://stderr`, que o Docker captura, e o
`sentry_logs` manda ao Sentry o recorte a partir de `warning`, com a retenção de 30 dias
([documento 15](15-observabilidade.md)). Com o `logging: json-file` da decisão 1, a rotação fica
em 3 arquivos de 10 MB por serviço, o que impede o log de encher o disco da VPS.

O registro entregue na LUX-193 (`app/Notifications/Concerns/LogsDeliveryFailure.php`) grava
`Falha ao entregar e-mail transacional.` com a notificação, o destinatário, a clínica e a exceção.
Comandos para consultá-lo:

```bash
# acompanhar o worker em tempo real
docker compose -f docker-compose.prod.yml logs -f --tail=100 worker

# procurar falhas de entrega nas últimas 24 horas
docker compose -f docker-compose.prod.yml logs --since 24h worker | grep 'Falha ao entregar e-mail transacional'

# jobs que esgotaram as tentativas
docker compose -f docker-compose.prod.yml exec app php artisan queue:failed
```

O `queue:failed` é a contraparte obrigatória: o log diz **por que** falhou, a tabela
`failed_jobs` diz **o que** falhou e permite reprocessar com `queue:retry`.

## Decisão 6: quantos workers

**Um.** O sistema tem um consumidor de fila e nenhum job pesado: são notificações de e-mail. Um
processo dá conta, e cada processo a mais custa memória fixa numa VPS compartilhada.

Gatilhos que fazem revisar o número:

- job de longa duração entrando na fila (geração de relatório, exportação, processamento de
  imagem), que bloquearia o e-mail transacional atrás dele. Nesse caso a resposta correta é
  **fila separada** com worker próprio, não mais workers na mesma fila;
- atraso persistente medido por `queue:monitor` com o volume real de clínicas;
- plano da VPS acima de 4 GB, onde o custo de um segundo processo deixa de importar.

## Decisão 7: o scheduler roda pelo cron do host

O `routes/console.php` agenda duas rotinas diárias, `ml:build-features` e `clinic:process-trials`,
e até a LUX-256 nenhum processo chamava o scheduler: no Compose, o único serviço PHP com `command`
próprio é o worker, que roda `queue:work`, e o `ml:build-features` só rodava à mão. A rotina do teste gratuito não pode depender de alguém
lembrar de rodá-la, então o scheduler passou a ter caminho de produção.

**O cron do host chama `schedule:run` a cada minuto dentro do container da aplicação**, com
`docker compose -f docker-compose.prod.yml exec -T app`. A linha está versionada em
`docker/scheduler/luxclin.cron`, com o diretório do deploy e o nome do serviço como placeholders, e o
`deploy/bootstrap.sh` a instala em `/etc/cron.d/luxclin` com o `DEPLOY_PATH` e o serviço `app`. A
conferência está em [`docs/deploy.md`](../deploy.md), seção "Scheduler".

A alternativa descartada é um container dedicado com `schedule:work`, no molde do worker. O motivo
é memória, e é a tabela de faixas da decisão 4 que decide: a VPS contratada é de 2 GB, faixa que
comporta o conjunto atual com folga de cerca de 30 por cento, e é a de 4 GB que tem espaço para um
processo PHP persistente a mais. Um container de scheduler seria esse processo, ocioso quase o
dia inteiro e com teto próprio a reservar. O `schedule:run` do cron é um processo que nasce,
confere o relógio e sai, dentro do teto de 512 MB que a aplicação já tem.

O que essa escolha custa:

- **As rotinas rodam no teto da aplicação.** O pico do `ml:build-features` é de 90 MB numa clínica
  de 20 mil clientes ([documento 16](16-feature-store-ml.md)), e ele divide os 512 MB com o php-fpm
  na madrugada, quando o tráfego é mínimo.
- **O cron é estado da VPS, fora do Compose.** Recriar a máquina sem reinstalar a linha desliga as
  duas rotinas sem erro nenhum, porque o `schedule:list` continua listando o que está agendado.
  Por isso a linha é versionada e a instalação está no checklist do `deploy.md`.
- **A trava é do cache.** `withoutOverlapping()` e `onOneServer()` usam a trava do cache
  `database`, na tabela `cache_locks`. Hoje há um container de aplicação só; o `onOneServer()` é o
  que mantém a rotina única no dia em que houver dois, desde que o cache continue compartilhado.

O gatilho para rever: VPS de 4 GB ou mais, ou rotina agendada que precise rodar em intervalo menor
que um minuto ou com supervisão própria. Nesse dia o container com `schedule:work` entra no molde
do worker da decisão 1, com teto de memória próprio.

**Nota de 15/10/2026:** a VPS prevista passou a ser a Hostinger KVM 2, de 8 GB, o que atinge o
gatilho de memória. A revisão não foi feita na LUX-99: o cron do host continua, e a pilha foi
dimensionada com ele.

## Pré-requisitos que a LUX-194 precisa cobrir

Levantados na verificação do código durante este estudo. O estado descrito em cada um é o de
**antes** da LUX-194; a marcação no fim diz o que já foi entregue:

- **`pcntl` na imagem.** É ela que arma o alarme do `--timeout`; sem ela job estourado não é
  interrompido e o heartbeat reporta parado um worker são. Ver a camada 2 da decisão 3.
- **Cliente Redis na imagem.** `config/database.php` usa `phpredis` por padrão
  (`REDIS_CLIENT=phpredis`) e o `predis/predis` não é dependência direta do projeto: é apenas
  sugestão do framework no `composer.lock`. A imagem de produção precisa da extensão compilada,
  ou o `predis` entra como dependência.
- **Conexão Redis dedicada à fila.** `config/database.php` definia só `default` e `cache`. O
  Redis exclusivo da fila pede uma conexão própria apontando para o serviço novo, com
  `REDIS_QUEUE_CONNECTION` referenciando ela. **Entregue pela LUX-194.**
- **`QUEUE_CONNECTION=redis`** no `.env.example` e nos secrets, mais as variáveis de Redis, que
  não existiam no `.env.example`. `REDIS_QUEUE_TIMEOUT` e `REDIS_QUEUE_READ_TIMEOUT` ficaram de
  fora na época e entraram pela LUX-225, com a restrição do `read_timeout` escrita no próprio
  arquivo.
- **`timeout` e `read_timeout` na conexão `queue`** de `config/database.php` (1,5s cada), sem os
  quais Redis que some sem recusar a conexão pendura o `/api/health` no timeout de TCP do sistema.
  O `read_timeout` é termo da invariante do heartbeat (`interval + read_timeout + --timeout < ttl`)
  e teto do `pop` não bloqueante. Ligar o `block_for` da fila (hoje `null`) exige subi-lo junto:
  `block_for` maior ou igual ao `read_timeout` faz **todo** `pop` estourar, e o worker gira em erro
  com o heartbeat ainda batendo, porque o `Queue::looping` roda antes do `pop`. A relação está
  cravada em `tests/Unit/Config/QueueWorkerSupervisionTest.php`.
- **Comando `queue:heartbeat-check`** e o listener de `Queue::looping` que grava o heartbeat,
  entregues pela LUX-194. É o que alimenta o campo `queue` do `/api/health` e o que torna possível
  ligar o `healthcheck` do worker quando houver autoheal ou alerta.

## Resumo executável para a LUX-99

O que a LUX-99 entregou, item a item, com o caminho de cada um. A operação está em
[`docs/deploy.md`](../deploy.md), seção 14.

1. **Build só no CI.** O `.github/workflows/deploy.yml` constrói a imagem de `docker/prod/Dockerfile`
   (PHP 8.4) e a publica no GHCR com a tag do SHA. A VPS só baixa.
2. **Redis e worker no `docker-compose.prod.yml`**, conforme a decisão 1: Redis **sem `ports`**, **com
   `requirepass`** interpolado da `REDIS_QUEUE_PASSWORD` (e o `-a` no healthcheck), AOF e volume
   `redis-data`; worker com a imagem do `app`, `command: worker`, `env_file: .env` e
   `stop_grace_period: 70s`. Todos na rede `internal`, depois separada: hoje app, worker e Redis
   ficam na rede `backend` ([`../deploy.md`](../deploy.md), seção 14.1).
3. **Publicação** pelo `deploy/deploy.sh backend <tag>`: `pull`, `migrate --force` em container efêmero,
   `up -d --no-deps app worker`, espera do health e rollback de tag e config. Nenhum worker antigo
   sobrevive, e não há `artisan down`.
4. **Limites de memória** da decisão 4 nos quatro serviços, mais nginx (128M), `web` (512M) e `ml` (384M).
5. **Log** com `LOG_STACK=json,sentry_logs` e rotação `json-file` de 3 × 10 MB (decisão 5).
6. **Um worker só**, fora do status HTTP do `/api/health`: o campo `queue` é informativo, assim como o
   `oauth_cleanup` ([03-autenticacao-passport.md](03-autenticacao-passport.md)). O `healthcheck` de
   heartbeat ficou fora do compose de produção; ligá-lo é a mesma decisão que adotar o autoheal
   (decisão 3).
7. **Scheduler** pelo cron do host: o `deploy/bootstrap.sh` instala a linha de
   `docker/scheduler/luxclin.cron` em `/etc/cron.d/luxclin`, e a conferência é o `schedule:list`
   ([`deploy.md`](../deploy.md), seção "Scheduler").
