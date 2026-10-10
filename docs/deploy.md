# Guia de Deploy — Luxclin Backend

> **Destino:** `luxclin-backend/docs/deploy.md` (CA 03 da [LUX-112](https://gabhenkar.atlassian.net/browse/LUX-112)).
>
> ⚠️ **Este guia ainda não foi validado em ambiente limpo**, como exige a RN 02 do card. Ele foi escrito a partir do estado real da `develop` (`docker-compose.yml`, `.env.example`, `composer.json`, seeders e migrations), mas a execução ponta a ponta em máquina ou container zerado ainda precisa ser feita antes de o CA 03 ser considerado cumprido. Ao validar, corrija aqui qualquer passo que não bata.

---

## 1. Pré-requisitos

| Requisito | Versão | Observação |
|---|---|---|
| Docker | Engine 24+ | Com o plugin Compose v2 (`docker compose`) |
| Git | qualquer recente | — |
| Bash ou Zsh | — | Os comandos usam `$(id -u)` |

**Não é preciso instalar PHP, Composer, PostgreSQL nem Node na máquina.** Tudo roda na imagem do Laravel Sail (`sail-8.4/app`), que já traz PHP 8.4 com as extensões necessárias — `pgsql`, `gd`, `imagick`, `pcov`. A única exceção é o `composer install` inicial, que precisa rodar antes de o Sail existir e por isso é executado dentro de um container avulso (passo 3).

**Portas ocupadas na máquina host:**

| Porta | Serviço | Variável para trocar |
|---|---|---|
| 80 | Aplicação (`laravel.test`) | `APP_PORT` |
| 5432 | PostgreSQL | `FORWARD_DB_PORT` |
| 1025 | Mailpit SMTP | `FORWARD_MAILPIT_PORT` |
| 8025 | Mailpit dashboard | `FORWARD_MAILPIT_DASHBOARD_PORT` |

> Se outro projeto já usa 80 ou 1025, defina `APP_PORT` e `FORWARD_MAILPIT_PORT` no `.env` antes do `sail up` — subir com a porta ocupada falha o container.

---

## 2. Variáveis de ambiente obrigatórias

O `.env.example` já traz valores funcionais para desenvolvimento. As variáveis abaixo são as que **exigem ação**:

| Variável | Obrigatória | Como obter | Se ficar vazia |
|---|---|---|---|
| `APP_KEY` | Sim | `sail artisan key:generate` (passo 5) | A aplicação não sobe |
| `PASSPORT_PROXY_CLIENT_ID` | Sim | Um UUID que você escolhe — `uuidgen` serve. A coluna `oauth_clients.id` é `uuid` | Login retorna erro; o `PassportSeeder` é pulado com aviso |
| `PASSPORT_PROXY_CLIENT_SECRET` | Sim | String aleatória — `openssl rand -hex 32` | Idem |
| `APP_FRONTEND_URL` | Sim em qualquer ambiente que não seja localhost | URL onde o frontend está servido. Vem como `http://localhost:3000` no `.env.example` | Com mailer de entrega real, nenhum e-mail é despachado. Ver a nota abaixo |
| `DB_PASSWORD` | Já preenchida | Vem como `password` no `.env.example` | — |

> ⚠️ **Sem `APP_FRONTEND_URL`, e-mail nenhum sai.** Ela é lida por `config/app.php` (`app.frontend_url`) e usada pelo `InviteUserNotification` para montar o link de definição de senha. Esquecê-la já não erra em silêncio: o `MailConfigurationGuard` recusa o despacho quando o mailer entrega de verdade e essa URL está vazia, aponta para um host local ou usa domínio reservado por RFC (`.test`, `.local`, `.invalid`, `.example`), e o motivo sai no log e na resposta, com o código `MAIL_CONFIGURATION_ERROR`. O preço do esquecimento passou a ser e-mail nenhum saindo, em vez de link errado chegando, então confira essa variável antes de subir ambiente novo.

### Variáveis relevantes só em produção

| Variável | Valor em dev | Valor em produção |
|---|---|---|
| `APP_ENV` | `local` | `production` |
| `APP_DEBUG` | `true` | `false` |
| `CLINICAL_DISK` | `local` | `clinical` (Cloudflare R2) |
| `R2_ACCESS_KEY_ID`, `R2_SECRET_ACCESS_KEY`, `R2_BUCKET`, `R2_ENDPOINT` | vazias | obrigatórias quando `CLINICAL_DISK=clinical` |
| `MAIL_MAILER`, `MAIL_HOST`, `MAIL_PORT` | `smtp` para o Mailpit (`mailpit:1025`) | `resend`; `MAIL_HOST` e `MAIL_PORT` deixam de ser usados |
| `MAIL_FROM_ADDRESS` | `noreply@luxclin.app.br` | o `noreply@` do domínio verificado |
| `MAIL_SUPPORT_ADDRESS` | `luxclin.app@gmail.com` | a caixa de suporte monitorada; é o Reply-To de todo e-mail e o endereço impresso no rodapé |
| `RESEND_API_KEY` | vazia | obrigatória quando `MAIL_MAILER=resend`, e o `MAIL_FROM_ADDRESS` precisa estar no domínio verificado |
| `RESEND_WEBHOOK_SECRET` | vazia | obrigatória: sem ela a rota de webhook recusa **todo** evento de devolução, e o sistema para de aprender quais endereços não recebem mais |
| `OPERATOR_ALERT_EMAIL` | vazia | a caixa de quem opera o sistema: recebe o alerta de situação que exige ação manual, como a clínica de teste retida. Vazia, o alerta sai só no log em nível de erro (e no Sentry) |
| `TRIAL_FINGERPRINT_KEY` | vazia (vale a `APP_KEY`) | uma chave aleatória própria, preenchida **antes da primeira impressão gravada**, ou seja, antes da primeira clínica criada no ambiente. É a chave do HMAC das impressões de e-mail e CNPJ que impedem um segundo teste gratuito. Preencher depois, ou trocar, equivale a trocar a chave em uso: as impressões já gravadas deixam de casar e quem já teve teste ganha outro. Com ela preenchida, a `APP_KEY` pode ser rotacionada sem apagar a antifraude ([documento 18](arquitetura/18-teste-gratuito-ciclo-de-vida.md), seção "Um teste por e-mail e por CNPJ") |

> **O remetente é `noreply@` no domínio, e a resposta vai para o suporte.** O corpo do e-mail convida a responder e mostra o endereço de suporte, então todo e-mail sai com `Reply-To` igual ao `MAIL_SUPPORT_ADDRESS` (`mail.reply_to` em `config/mail.php`). Assim o remetente fica no domínio verificado e a resposta ainda chega numa caixa viva: caixa de retorno morta contradiz o próprio corpo e joga contra a reputação do domínio, porque provedor grande lê isso como sinal de remetente descuidado. A caixa de suporte precisa estar monitorada por alguém.

As fotos clínicas são dado sensível de saúde: o disco `clinical` é declarado com `visibility: private` e o acesso é sempre por URL assinada com TTL de `CLINICAL_PHOTO_URL_TTL` minutos (padrão 60). **Nunca aponte `CLINICAL_DISK` para um disco público.**

> **`R2_BUCKET` precisa ser preenchida, mesmo tendo default.** `config/filesystems.php` cai em `luxclin-clinical` quando ela vem vazia, e esse nome está reservado ao bucket de produção. Qualquer ambiente que aponte para o R2 sem declarar o próprio bucket grava junto com os dados reais.

> **O disco `clinical` depende do pacote `league/flysystem-aws-s3-v3`**, que é quem fornece o driver `s3` ao Flysystem. Ele está declarado no `composer.json`; se for removido, o upload de foto volta a responder 500 com `Class "League\Flysystem\AwsS3V3\PortableVisibilityConverter" not found`, e apenas em runtime, porque nenhuma verificação de subida cobre isso. O teste `tests/Unit/Config/ClinicalDiskDriverTest.php` existe para transformar essa remoção em suíte vermelha.

### Variáveis que existem e não são usadas

`REVERB_*` e `BROADCAST_CONNECTION=reverb` estão no `.env.example` e o `laravel/reverb` está no `composer.json`, mas **não há nenhum broadcast no código** (`grep` por `ShouldBroadcast` em `app/` não retorna nada). Não é preciso subir o servidor Reverb nem preencher essas variáveis. `SCRIBE_AUTH_KEY` só é usada ao gerar a documentação da API.

---

## 3. Instalar as dependências

O `composer install` roda num container avulso porque o Sail ainda não existe neste ponto:

```bash
docker run --rm -u "$(id -u):$(id -g)" \
  -v "$(pwd):/var/www/html" -w /var/www/html \
  laravelsail/php84-composer:latest \
  composer install --ignore-platform-reqs
```

Depois disso o `sail` está disponível em `./vendor/bin/sail`. Os comandos seguintes assumem que ele está no PATH ou que você usa o caminho completo.

---

## 4. Criar o arquivo de ambiente

```bash
cp .env.example .env
```

O `.env.example` traz `PASSPORT_PROXY_CLIENT_ID` e `PASSPORT_PROXY_CLIENT_SECRET` **vazias** — preencha as duas linhas com valores gerados agora:

```bash
uuidgen              # → PASSPORT_PROXY_CLIENT_ID
openssl rand -hex 32 # → PASSPORT_PROXY_CLIENT_SECRET
```

Edite as linhas existentes no `.env` em vez de acrescentar duplicatas: o Laravel usa a última ocorrência, o que funciona mas confunde na revisão.

Se o frontend não estiver em `http://localhost:3000`, ajuste também o `APP_FRONTEND_URL`.

> O `client_secret` fica em texto puro só no `.env`; o banco guarda apenas o hash bcrypt.

---

## 5. Subir os containers e gerar a chave

```bash
export WWWUSER=$(id -u) WWWGROUP=$(id -g)
sail up -d
sail artisan key:generate
```

O `pgsql` tem healthcheck (`pg_isready`); aguarde-o ficar saudável antes do próximo passo:

```bash
docker compose ps
```

> **A senha do Postgres é gravada no volume na primeira subida.** Se você mudar `DB_PASSWORD` depois, o container continuará com a senha antiga — é preciso `sail down -v` para descartar o volume `sail-pgsql` e recriar. O `SETUP.md` pede `DB_PASSWORD=secret` enquanto o `.env.example` traz `password`: use o valor do `.env.example` e não mexa depois de subir.

---

## 6. Migrations

```bash
sail artisan migrate --force
```

Cria também as tabelas de OAuth do Passport, `cache` e `sessions` — os drivers de **cache e sessão** são `database`, por decisão de custo. A **fila** roda em Redis desde a [LUX-194](https://gabhenkar.atlassian.net/browse/LUX-194) (`QUEUE_CONNECTION` tem default `redis`), então a tabela `jobs` existe pela migration padrão do Laravel mas não é usada no caminho normal.

---

## 7. Configurar o Passport

Gerar as chaves RSA que assinam os tokens:

```bash
sail artisan passport:keys --force
```

O client de Password Grant é criado pelo **seeder**, que lê `PASSPORT_PROXY_CLIENT_ID` e `PASSPORT_PROXY_CLIENT_SECRET` do `.env` e faz `upsert` em `oauth_clients` — é idempotente e pode ser reexecutado:

```bash
sail artisan db:seed --class=PassportSeeder
```

Saída esperada: `Passport client criado/atualizado: <uuid>`. Se aparecer `PASSPORT_PROXY_CLIENT_ID ou PASSPORT_PROXY_CLIENT_SECRET não definidos no .env. Pulando PassportSeeder.`, volte ao passo 4.

> Há um caminho alternativo no `SETUP.md`: rodar `passport:client --password` e copiar o `client_id`/`client_secret` gerados para o `.env`. Funciona, mas é manual e não reproduzível — para deploy prefira o seeder, que parte do `.env` como fonte da verdade.

---

## 8. Dados iniciais

**Papéis e permissões** (obrigatório em qualquer ambiente — sem isso nenhuma rota autorizada funciona):

```bash
sail artisan db:seed --class=RolesAndPermissionsSeeder
```

Cria o catálogo de permissões (enum `PermissionName`) e o papel global `client`, e reprovisiona os papéis de equipe de cada clínica que já existe. Os papéis de equipe (`owner`, `admin`, `professional`, `receptionist`) são de cada clínica e nascem no provisionamento dela (`clinic:provision`); por isso o seeder roda **antes** de provisionar qualquer clínica.

> **Banco criado antes das permissões por clínica:** os papéis de equipe eram globais e conviveriam com os da clínica, deixando a resolução de papel ambígua. Não há migração de dados: recrie o banco com `sail artisan migrate:fresh --seed`, que apaga tudo — vale porque ainda não há ambiente com dados reais (ver [Autorização](arquitetura/04-autorizacao-spatie-teams.md)).

**Contas e dados de teste** (só em desenvolvimento — não rodar em produção):

```bash
sail artisan db:seed
```

Roda `PassportSeeder`, `RolesAndPermissionsSeeder`, `TestUsersSeeder` e `ProcedureProfessionalSeeder`. Contas criadas:

| E-mail | Senha | Papel |
|---|---|---|
| `owner@luxclin.app.br` | `password` | owner |
| `admin@luxclin.app.br` | `password` | admin |
| `profissional@luxclin.app.br` | `password` | professional |

---

## 9. Processos de apoio

As notificações (convite de equipe, convite de onboarding, redefinição de senha) são enfileiradas e **só saem com um worker rodando**. A fila usa Redis, que o `docker-compose.yml` já sobe como serviço `redis` (`redis:7-alpine`).

Quem consome é o serviço `worker` do Compose, que sobe junto com `sail up -d` e se mantém de pé por `restart: unless-stopped`. **Não levante um `queue:work` manual ao lado dele:** os dois disputariam a mesma fila, e os flags de supervisão do serviço (`--tries=3`, `--backoff=30,120`, `--timeout=60`) não valeriam para o processo avulso.

**Um worker parado é uma falha silenciosa:** a tela responde normalmente e o e-mail simplesmente não chega. Para checar se o consumidor está vivo:

```bash
sail artisan queue:heartbeat-check
```

Em produção o worker precisa de supervisor — a [LUX-194](https://gabhenkar.atlassian.net/browse/LUX-194) entregou isso, e o desenho está em [`docs/arquitetura/09-fila-e-worker.md`](arquitetura/09-fila-e-worker.md).

---

## 10. Scheduler

Quatro rotinas diárias estão agendadas em `routes/console.php`, todas com `withoutOverlapping()`, `onOneServer()` e `Log::error` na falha. O horário é o do fuso da aplicação, que é UTC:

| Comando | UTC | Brasília | O que faz |
|---|---|---|---|
| `ml:build-features` | 03:10 | 00:10 | Materializa a feature store do dia anterior ([documento 16](arquitetura/16-feature-store-ml.md)) |
| `clinic:process-trials` | 04:00 | 01:00 | Vence o teste gratuito, avisa o owner e elimina a clínica não convertida ([documento 18](arquitetura/18-teste-gratuito-ciclo-de-vida.md)) |
| `clinic:discard-expired-registrations` | 04:30 | 01:30 | Apaga as intenções de cadastro público vencidas sem confirmação ([documento 8](arquitetura/08-provisionamento-clinica.md), "Abuso e repetição") |
| `portal:discard-expired-registrations` | 04:35 | 01:35 | Apaga as intenções de autocadastro do portal vencidas sem confirmação, com o CPF digitado ([documento 8](arquitetura/08-provisionamento-clinica.md), "Repetição, abuso e descarte") |

Quem dispara é o **cron do host**, que chama `schedule:run` a cada minuto dentro do container da aplicação. Não há container de scheduler, por causa da memória da VPS (a decisão está em [`09-fila-e-worker.md`](arquitetura/09-fila-e-worker.md), "Decisão 7"). A linha versionada é [`docker/scheduler/luxclin.cron`](../docker/scheduler/luxclin.cron).

**Sem o cron, nenhuma delas roda.** A falha é silenciosa: o `schedule:list` lista as rotinas do mesmo jeito, e nada avisa que ninguém as chama.

### Instalar

1. Troque os dois placeholders da linha de `docker/scheduler/luxclin.cron`: `<DIR_DO_DEPLOY>` é o diretório do `docker-compose.yml` de produção e `<SERVICO_APP>` é o serviço da aplicação nesse Compose, não o `worker`. Os dois são definidos pela [LUX-99](https://gabhenkar.atlassian.net/browse/LUX-99).
2. Instale a linha no crontab do usuário que faz o deploy, o mesmo que roda `docker compose` na VPS:

   ```bash
   crontab -e      # cole a linha já com os valores
   crontab -l      # confere
   ```

3. Rode a linha uma vez à mão, sem o redirecionamento, para provar o diretório e o nome do serviço:

   ```bash
   cd <DIR_DO_DEPLOY> && docker compose exec -T <SERVICO_APP> php artisan schedule:run
   ```

   Fora do horário das rotinas a saída esperada é `No scheduled commands are ready to run.`. Erro de serviço inexistente ou de diretório aqui é o mesmo erro que o cron vai ter em silêncio, porque a linha manda a saída para `/dev/null`.

4. Confira o que está agendado:

   ```bash
   docker compose exec <SERVICO_APP> php artisan schedule:list
   ```

   ```
     10 3 * * *  php artisan ml:build-features ............ Next Due: ...
     0  4 * * *  php artisan clinic:process-trials ........ Next Due: ...
     30 4 * * *  php artisan clinic:discard-expired-registrations ... Next Due: ...
     35 4 * * *  php artisan portal:discard-expired-registrations ... Next Due: ...
   ```

### As travas moram no cache `database`

O `onOneServer()` e o `withoutOverlapping()` precisam de um cache com trava atômica. O cache do projeto é `database` (`CACHE_STORE` no `.env.example`, `config/cache.php`), e a trava fica na tabela `cache_locks`, criada pela migration `0001_01_01_000001_create_cache_table`. Trocar o `CACHE_STORE` por um driver sem trava compartilhada entre os containers (`array`, ou `file` com mais de um container) desliga as duas garantias sem erro nenhum.

A trava do `withoutOverlapping()` vale 24 horas. Se o container cair no meio de uma rotina, a próxima execução pode ser pulada até ela vencer. Para soltar antes:

```bash
docker compose exec <SERVICO_APP> php artisan schedule:clear-cache
```

### Efeito colateral: o `ml:build-features` passa a rodar

O `ml:build-features` está agendado desde a feature store, mas nenhum processo chamava o scheduler, então até aqui ele só rodava à mão. Com o cron instalado ele passa a varrer todas as clínicas toda madrugada, dentro do container da aplicação e portanto no teto de memória dela (512 MB, [documento 9](arquitetura/09-fila-e-worker.md), decisão 4). O pico medido é de 90 MB numa clínica de 20 mil clientes ([documento 16](arquitetura/16-feature-store-ml.md), "Volume e memória").

### Runbook da rotina do teste gratuito

Provisionar uma clínica em teste (14 dias de uso pleno, padrão de `config/trial.php`):

```bash
docker compose exec <SERVICO_APP> php artisan clinic:provision "Nome" <cnpj> "Dono" dono@clinica.com.br --trial
```

Sem `--trial` a clínica nasce `active` e o comando exige uma assinatura manual: `--plan=essencial|profissional|premium` e `--until=AAAA-MM-DD` (último dia, no fuso da clínica) ou `--indefinite`, com `--interval=monthly|annual` opcional. O `--trial` não vale com `--resend`, e as opções do plano não valem com nenhum dos dois: o comando recusa.

Converter, enquanto não existe a assinatura pelo produto ([LUX-200](https://gabhenkar.atlassian.net/browse/LUX-200)):

```bash
docker compose exec <SERVICO_APP> php artisan clinic:convert-trial <cnpj> --plan=profissional --until=2027-01-31
```

Vale para clínica em `trial` ou `trial_expired`, inclusive depois do aviso de eliminação, e devolve a escrita na hora sem perda de dado. Clínica já `active` ou CNPJ inexistente terminam com erro em português e código de saída 1.

O `clinic:process-trials` imprime **uma linha por clínica tocada**, com o id e o que aconteceu, e no fim o total:

| Linha | Significa |
|---|---|
| `teste vencido` | O fim do teste chegou e o estado foi gravado como `trial_expired` |
| `owner avisado da eliminação` | O e-mail de aviso foi enfileirado para um owner ativo |
| `nenhum owner ativo recebe e-mail, admin avisado da eliminação` | A clínica não tem owner ativo, ou nenhum owner ativo tem e-mail que receba: o aviso foi para um admin ativo |
| `aviso não entregue, nenhum owner ou admin ativo recebe e-mail: clínica retida; alerta ao operador, um por janela` | Ninguém para avisar. A clínica não é avisada nem eliminada, e o alerta ao operador é disparado, a menos que o mesmo alerta já tenha saído nas últimas 20 horas. Sem `OPERATOR_ALERT_EMAIL`, ele sai só no log |
| `eliminada` | Banco da clínica apagado; os arquivos saem do storage ou ficam pendentes para a próxima execução |
| `estado mudou antes do processamento, nada feito` | Uma conversão ou outra execução chegou antes, entre a seleção e o lock; no aviso, também a conversão entre o despacho e a gravação da marca (o e-mail saiu, a marca não), ou o endereço escolhido bloqueado entre a escolha e o despacho (nada sai). Sem marca, a clínica ainda devida volta no dia seguinte |
| `falhou, ver log` | Exceção nessa clínica. As outras seguem, e o comando termina com código 1 |

Quando a execução tentou de novo arquivos que ficaram no storage em eliminações anteriores, sai também uma linha `arquivos pendentes` com quantos saíram e quantos continuam pendentes; se a nova tentativa falhar inteira, a linha diz `falhou, ver log` e o comando termina com código 1. Cada arquivo que não sai fica em `pending_file_deletions` e sobe um `error` no log com o disco e os caminhos.

A linha de clínica retida **se repete a cada dia**, junto de um `warning` no log com o `clinic_id`, e a clínica fica em `trial_expired` indefinidamente, sem eliminação, porque a eliminação exige o aviso despachado. O alerta ao operador (`error` no log e e-mail para `OPERATOR_ALERT_EMAIL`) sai no máximo uma vez a cada 20 horas por clínica. As retidas são listadas por:

```bash
docker compose exec <SERVICO_APP> php artisan clinic:retained-trials
```

Para resolver:

- **Converter**, se a clínica assinou;
- **E-mail bloqueado:** o bloqueio transitório vence sozinho em 72 horas e a rotina tenta de novo no dia seguinte. O permanente não tem desbloqueio ([documento 12](arquitetura/12-email-transacional.md), "Pendências conhecidas"): o caminho é o owner ou o admin trocar o e-mail pelo `/me/email-change`, que continua aberto com o teste vencido;
- **Sem owner nem admin ativo:** não há comando que atribua owner a uma clínica existente, então é intervenção manual no banco.

---

## 11. Verificação de saúde

```bash
curl -i http://localhost/api/health
```

Resposta esperada — HTTP 200:

```json
{
  "status": "ok",
  "timestamp": "2026-08-05T08:00:00-03:00",
  "services": { "database": "ok" }
}
```

Se o banco estiver inacessível, o endpoint responde **HTTP 503** com `"status": "degraded"` e `"database": "error"`. O check cobre apenas a conexão com o PostgreSQL (`DB::connection()->getPdo()`); não verifica storage nem o provedor de e-mail.

### Verificação do fluxo de autenticação

O health check não exercita o Passport. Para confirmar que o passo 7 funcionou:

```bash
curl -s -X POST http://localhost/api/v1/auth/login \
  -H 'Content-Type: application/json' \
  -d '{"email":"admin@luxclin.app.br","password":"password"}'
```

Deve retornar `{"data": {...}}` com `access_token` e `refresh_token`. Erro aqui, com o health check em `ok`, aponta para o client de Password Grant — confira o `PassportSeeder` e as chaves RSA.

### Checklist final

- [ ] `docker compose ps` mostra `laravel.test`, `pgsql` e `mailpit` de pé
- [ ] `GET /api/health` responde 200 com `database: ok`
- [ ] `POST /api/v1/auth/login` devolve tokens
- [ ] `sail artisan migrate:status` não lista migration pendente
- [ ] Mailpit acessível em `http://localhost:8025` (dev)
- [ ] serviço `redis` de pé e serviço `worker` consumindo — sem isso nenhum convite ou e-mail de senha é entregue
- [ ] `queue:heartbeat-check` responde que o worker está vivo
- [ ] linha do scheduler no crontab do usuário do deploy e `schedule:list` mostrando `ml:build-features` e `clinic:process-trials` (seção 10) — sem isso as rotinas diárias não rodam

---

## 12. Comandos de manutenção

```bash
sail up -d                          # sobe os containers
sail down                           # derruba, preservando o volume do banco
sail down -v                        # derruba e DESCARTA o banco
sail artisan migrate:fresh --seed    # recria o banco com dados de teste
sail artisan config:clear            # limpa o cache de configuração
sail artisan optimize:clear          # limpa config, rotas, views e eventos
sail test                            # roda a suite Pest
sail bin pint --test                 # verifica o code style (mesma checagem da CI)
```

Se o Laravel não conseguir escrever logs:

```bash
sudo chown -R $USER:$USER storage bootstrap/cache
chmod -R 775 storage bootstrap/cache
```

---

## 13. Deploy em cloud

**Não existe ainda.** O sistema não está em produção; o deploy em nuvem com CI/CD é a [LUX-99](https://gabhenkar.atlassian.net/browse/LUX-99), pendente. Este guia cobre o ambiente reproduzível via Sail, que é o que existe hoje.

Quando a LUX-99 for executada, este arquivo precisa ganhar: build da imagem de produção (sem Xdebug nem pcov), `php artisan config:cache route:cache view:cache`, provisionamento do bucket R2, `APP_DEBUG=false`, backup do PostgreSQL, rotação de segredos, e o nginx e o `TRUSTED_PROXIES` (ver a subseção abaixo). O nome do serviço da aplicação e o diretório do deploy que ela definir são os placeholders da linha do scheduler (seção 10). Nada disso está escrito aqui porque nada disso foi decidido ou testado. O worker de fila supervisionado saiu desta lista: a [LUX-194](https://gabhenkar.atlassian.net/browse/LUX-194) já o entregou, e o procedimento está em [`docs/arquitetura/09-fila-e-worker.md`](arquitetura/09-fila-e-worker.md).

### IP do cliente: pré-requisito de topologia

Os tetos por IP das rotas sem sessão só contam por cliente se o deploy seguir esta topologia:

```
Navegador → nginx → Next → API
```

- **O nginx na frente do Next é obrigatório, e precisa ser exatamente um proxy.** Ele acrescenta o IP do cliente ao header com `proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;`. O Next lê o último hop da lista, o único que o navegador não controla, e repassa só ele à API.
- **Proxy que não envia o header vira balde único.** O Next 15.3.1 preenche o `x-forwarded-for` com o endereço da conexão quando o header não vem, então o último hop passa a ser o IP do proxy, igual para todos os clientes.
- **Sem proxy não serve para produção.** O Next só preenche o header quando ele não vem: se o navegador mandar um, ele fica como está, e o cliente escolhe o próprio balde. Proxy que repassa o header sem acrescentar dá no mesmo. Dois proxies em série fazem o último hop ser o endereço do primeiro proxy.
- **O endereço de onde o Next conecta na API vai no `TRUSTED_PROXIES`.** O Laravel só lê o `X-Forwarded-For` de conexão vinda de um endereço dessa lista (`config/app.php`). Mesmo host: o loopback, `127.0.0.1,::1`. Container: o IP ou o CIDR da rede Docker. Nunca `*`, que deixaria qualquer origem forjar o header. O Next conecta direto na API; se entrar um proxy entre os dois, o IP dele também vai para a lista, porque o Laravel percorre a cadeia de hops confiáveis.

Sem isso, estes tetos viram um balde único para a instalação inteira:

| Rota | Limiter | Teto por IP |
|---|---|---|
| `POST /api/v1/auth/login` | `login` | 60 por minuto |
| `POST /api/v1/auth/forgot-password` | `password-reset` | 5 por minuto |
| `POST /api/v1/onboarding/resend` | `onboarding-resend` | 5 por minuto |
| `POST /api/v1/portal/register` | `portal-register` | 30 por minuto e 60 por hora |
| `POST /api/v1/auth/register-clinic` | `clinic-registration` | 5 por minuto e 20 por hora |
| `POST /api/v1/auth/set-password`, `POST /api/v1/auth/reset-password` e `POST /api/v1/portal/register/confirm` | `credential-exchange` | piso de 30 por minuto e 200 por hora |

`POST /api/v1/onboarding/session` (`credential-exchange`, piso de 30 por minuto e 200 por hora) e `POST /api/v1/auth/refresh` (`token-refresh`, piso de 600 por minuto) saem do Next sem `X-Forwarded-For` por desenho, então o piso por IP deles já é balde da instalação inteira em qualquer topologia, o que foi aceito em 06/10/2026. O teto principal desses dois é pela chave do token. Os pisos são os padrões de `credential_throttle` em `config/auth.php`, ajustáveis por variável de ambiente. O teto `authenticated` conta por usuário e não depende de nada desta subseção.

O `POST /api/webhooks/resend` (`mail-webhook`, 60 por minuto por IP) fica fora dessa topologia: o Resend chama a API direto, sem passar pelo Next, e o IP contado é o do Resend, ou o do proxy na frente da API, se houver um.

**A falha é silenciosa.** Nada quebra e o backend não loga nada: o teto só passa a valer para todos os clientes juntos. O único aviso é a linha `[client-ip]` no log do servidor Next. A parte do frontend está em `docs/arquitetura/02-bff-proxy-api.md`, no repositório `luxclin-frontend`, seção "IP do cliente: login e BFF".

---

## Referências

- Setup detalhado para desenvolvimento: [`../SETUP.md`](../SETUP.md)
- Arquitetura em camadas: [`arquitetura/01-camadas.md`](./arquitetura/01-camadas.md)
- Autenticação Passport: [`arquitetura/03-autenticacao-passport.md`](./arquitetura/03-autenticacao-passport.md)
- Diagramas C4: [`arquitetura/10-c4-contexto.md`](arquitetura/10-c4-contexto.md) e [`arquitetura/11-c4-container.md`](arquitetura/11-c4-container.md)
