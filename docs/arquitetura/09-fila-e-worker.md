# 9. Fila e worker: execução e supervisão na VPS

Este documento é a decisão de referência sobre **como o consumidor da fila roda em staging e
produção e quem garante que ele continua rodando**. Ele existe para que o provisionamento
(LUX-99) e a troca do driver para Redis (LUX-194) sejam executados sem reabrir escolhas.

## O problema

Nenhum worker de fila roda hoje. O `docker-compose.yml` versionado tem apenas `laravel.test`,
`pgsql` e `mailpit`, e o `.env.example` traz `QUEUE_CONNECTION=database`. As cinco notificações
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
    #     test: ['CMD', 'php', 'artisan', 'queue:heartbeat-check']
    #     interval: 60s
    #     timeout: 10s
    #     retries: 3
    #     start_period: 30s
```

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
  hora do deploy, por isso está registrado aqui.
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
- **`healthcheck` só no bloco de produção.** O worker do Compose local **não** tem `healthcheck`,
  e a diferença é deliberada: o `queue:heartbeat-check` que o teste invoca ainda não existe no
  repo — ele é entregue pela própria LUX-194, no checkpoint do heartbeat, junto do listener de
  `Queue::looping`. Copiar o `healthcheck` antes do comando existir é pior que não tê-lo: o
  `artisan` sai com código diferente de zero por comando inexistente, o container fica
  permanentemente `unhealthy` e o falso negativo mora justo no sinal em que toda a recuperação da
  decisão 3 se apoia — worker saudável marcado como quebrado. **A LUX-99 só adota este
  `healthcheck` depois que o comando estiver no `main`.**
- **`image` literal e ausência de `build` no bloco local.** No Compose local o worker declara
  `image: 'sail-8.4/app'` e nenhuma seção `build`, porque reusa a imagem que o `laravel.test`
  constrói — no `sail up` completo a fase de build roda antes da de criação e funciona. O efeito
  colateral a conhecer: `docker compose up worker` isolado, em clone novo que ainda não construiu
  a imagem, tenta **baixar** `sail-8.4/app` de registry e falha com erro que não explica a causa.
  Em produção o problema não existe, porque a imagem vem do registry de propósito.

## Decisão 2: comportamento na publicação

**O caminho oficial é recriar o container do worker na publicação**, junto da aplicação:

```bash
docker compose pull
docker compose up -d --no-deps app worker
```

Recriar o container é o que garante que o código novo entra: o processo PHP carrega o código uma
vez e o mantém em memória pelo resto da vida, então worker que sobrevive ao deploy continua
executando a versão anterior por tempo indeterminado.

`php artisan queue:restart` **não** é o caminho oficial. Ele funciona (grava um timestamp no cache
e o worker se encerra ao terminar o job corrente), mas depende de a aplicação e o worker
compartilharem o mesmo store de cache e de o processo estar sob supervisão que o levante de novo.
Fica registrado como saída de emergência: se em algum momento a publicação não recriar o worker,
`queue:restart` é o comando que evita código antigo em execução.

Ordem da publicação, para a LUX-99 executar direto:

1. `docker compose pull` da imagem nova.
2. `php artisan migrate --force` em container efêmero da imagem nova.
3. `docker compose up -d --no-deps app worker`.
4. Health check da aplicação (LUX-99, CA 04) e verificação do worker (decisão 3).

Migração antes do worker novo importa porque job serializado pela versão anterior é desserializado
pela versão nova: o schema precisa já aceitar os dois.

## Decisão 3: detecção de worker vivo mas sem consumir

`restart: unless-stopped` cobre o processo que **morre**. Não cobre o processo vivo que parou de
consumir, que é a falha mais provável (conexão com Redis pendurada, job travado em I/O sem
timeout, worker esperando por lock). A supervisão tem duas camadas.

**Camada 1, reciclagem preventiva.** `--max-jobs=500`, `--max-time=3600` e `--memory=128` fazem o
worker terminar por conta própria, e o Compose o recria. Um processo que vive no máximo uma hora
não acumula vazamento e não fica pendurado indefinidamente em estado ruim. Essa camada é grátis e
resolve a maior parte dos casos.

**Camada 2, heartbeat com healthcheck de container.** O worker grava uma chave no Redis a cada
iteração do laço (evento `Queue::looping`), com TTL curto. Um comando artisan próprio
(`queue:heartbeat-check`, a implementar na LUX-194) sai com código diferente de zero quando a
chave não existe mais, e é ele que roda no `healthcheck` do serviço. Worker vivo e ocioso
continua batendo o heartbeat, porque o laço segue girando com a fila vazia; worker pendurado para
de bater. É essa distinção que o tamanho da fila não consegue fazer.

**Esta camada nasce desligada.** Enquanto o `queue:heartbeat-check` não estiver publicado, o
`healthcheck` do bloco de produção da decisão 1 fica comentado e nenhum dos dois ambientes o
declara — só a camada 1 está de pé. Descomentar antes do comando existir é pior que não ter
healthcheck nenhum, porque marca de `unhealthy` um worker saudável.

Alternativa avaliada e **descartada como mecanismo principal**: `php artisan queue:monitor`. Ele
mede o tamanho da fila e dispara `QueueBusy`, o que responde "a fila está atrasada", não "o worker
morreu". Fila pequena com worker parado passa pelo monitor sem alarme, e ele exige um runner
periódico (`schedule:work`), ou seja um processo a mais para observar um consumidor só. Fica
registrado como complemento útil quando houver volume real de jobs, não como a detecção.

**Recuperação.** O Compose v2 não reinicia container marcado como `unhealthy` por si próprio (isso
é comportamento de Swarm). Portanto o `healthcheck`, uma vez ligado, apenas **detecta**, e a
recuperação automática precisa de um dos dois:

- um sidecar de autoheal, que observa containers `unhealthy` e os reinicia. Custo: um container
  minúsculo, e ele precisa do socket do Docker montado, o que é uma superfície de risco a
  aceitar consciente;
- ou reinício manual (`docker compose restart worker`) a partir do alarme.

**Recomendação:** subir sem o sidecar num primeiro momento, com o healthcheck marcando o estado e
o alarme chegando por log, e adotar o autoheal se acontecer na prática. A camada 1 já limita o
tempo máximo de um worker ruim a uma hora, o que torna o risco tolerável para a escala do
projeto.

**Relação com o `/api/health` da LUX-99 (CA 04):** o estado do worker **não** entra no status HTTP
do endpoint. A LUX-99 faz rollback automático quando o health check falha (CA 05), e worker parado
não deve derrubar o deploy de uma aplicação que está respondendo bem. O `HealthController`
(`app/Http/Controllers/Api/V1/HealthController.php`) pode expor `queue` como campo informativo ao
lado de `database`, `redis` e `storage`, sem influenciar o código de resposta.

## Decisão 4: tetos de recursos e orçamento de memória

Limites propostos por serviço, para que um worker em fuga não estrangule o Postgres:

| Serviço | Limite | Observação |
|---|---|---|
| aplicação (nginx + php-fpm) | 512 MB | ajustar `pm.max_children` ao limite, não ao host |
| pgsql | 512 MB | `shared_buffers` padrão de 128 MB cabe com folga |
| redis (fila) | 128 MB | `maxmemory` em 96 MB, `noeviction`, persistência ligada |
| worker | 192 MB | `--memory=128` faz o worker sair antes de o container ser morto |

Soma dos limites: cerca de 1,3 GB. O `--memory=128` do worker existe justamente para o processo se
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

**Estimativa de consumo em repouso**, para dimensionar o plano (valores de referência, não
medição):

| Faixa de plano | Veredito |
|---|---|
| 1 GB | insuficiente. A soma dos limites já passa do total, e não sobra margem para picos nem para o `migrate` da publicação |
| 2 GB | suficiente para o conjunto atual, com folga de cerca de 30 por cento sobre os limites |
| 4 GB | confortável, com espaço para um segundo worker ou para o scheduler entrar depois |

**Pendência declarada:** a medição real (aplicação, Postgres, Redis e worker juntos, sob carga
equivalente) **não foi feita**, porque não existe hoje serviço de Redis nem de worker no Compose
para medir, e o plano da VPS ainda não foi contratado. A medição fica com a LUX-194, que é quem
cria esses serviços. Metodologia a executar lá:

1. Subir o conjunto completo com os limites desta tabela.
2. `docker stats --no-stream` em repouso, após cinco minutos de aplicação ociosa.
3. Enfileirar 200 notificações e repetir a coleta com o worker consumindo.
4. Registrar o pico de `MEM USAGE` por serviço e a soma, e comparar com o plano contratado.

Recomendação de contratação, à luz da estimativa: **2 GB de RAM**, com o build sempre no CI e
nunca na VPS.

## Decisão 5: leitura do log de falha de entrega

Em container o log precisa sair pelo stdout/stderr, não para arquivo dentro do container, que
desaparece a cada recriação. Em staging e produção:

```dotenv
LOG_CHANNEL=stack
LOG_STACK=stderr
LOG_LEVEL=info
```

O canal `stderr` já existe em `config/logging.php` e escreve em `php://stderr`, que o Docker
captura. Com o `logging: json-file` da decisão 1, a rotação fica em 3 arquivos de 10 MB por
serviço, o que impede o log de encher o disco da VPS.

O registro entregue na LUX-193 (`app/Notifications/Concerns/LogsDeliveryFailure.php`) grava
`Falha ao entregar e-mail transacional.` com a notificação, o destinatário, a clínica e a exceção.
Comandos para consultá-lo:

```bash
# acompanhar o worker em tempo real
docker compose logs -f --tail=100 worker

# procurar falhas de entrega nas últimas 24 horas
docker compose logs --since 24h worker | grep 'Falha ao entregar e-mail transacional'

# jobs que esgotaram as tentativas
docker compose exec app php artisan queue:failed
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

## Pré-requisitos que a LUX-194 precisa cobrir

Levantados na verificação do código durante este estudo:

- **Cliente Redis na imagem.** `config/database.php` usa `phpredis` por padrão
  (`REDIS_CLIENT=phpredis`) e o `predis/predis` não é dependência direta do projeto: é apenas
  sugestão do framework no `composer.lock`. A imagem de produção precisa da extensão compilada,
  ou o `predis` entra como dependência.
- **Conexão Redis dedicada à fila.** `config/database.php` define hoje só `default` e `cache`. O
  Redis exclusivo da fila pede uma conexão própria apontando para o serviço novo, com
  `REDIS_QUEUE_CONNECTION` referenciando ela.
- **`QUEUE_CONNECTION=redis`** no `.env.example` e nos secrets, mais as variáveis de Redis, que
  hoje não existem no `.env.example`.
- **Comando `queue:heartbeat-check`** e o listener de `Queue::looping` que grava o heartbeat.
  Enquanto ele não existir, nem o Compose local nem o de produção declaram `healthcheck` no
  worker, pelo motivo registrado na decisão 1.

## Resumo executável para a LUX-99

1. Publicar a imagem no registry pelo CI. A VPS nunca faz build.
2. Adicionar os serviços `redis` e `worker` ao Compose de produção conforme a decisão 1,
   respeitando os desvios ali listados: Redis **sem `ports`** e **com `requirepass`** (e o `-a`
   no healthcheck), e worker com `image` do registry e `env_file`.
3. Publicação: `pull`, `migrate --force`, `up -d --no-deps app worker`. Nunca deixar o worker
   antigo sobreviver ao deploy.
4. Definir os limites de memória da decisão 4 nos quatro serviços.
5. Configurar `LOG_STACK=stderr` e a rotação `json-file` da decisão 5.
6. Manter um worker só e não incluir o worker no status HTTP do `/api/health`. O healthcheck de
   heartbeat da decisão 3 só entra **depois** que a LUX-194 publicar o `queue:heartbeat-check`;
   até lá o worker sobe sem `healthcheck`, como no Compose local.
