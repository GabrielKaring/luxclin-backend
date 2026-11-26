# Guia de Deploy — Luxclin Backend

> **Destino:** `luxclin-backend/docs/deploy.md` (CA 03 da [LUX-112](https://gabhenkar.atlassian.net/browse/LUX-112)).
>
> **Três ambientes, nenhum de homologação.** As seções 1 a 9 e 13 montam o ambiente de desenvolvimento com o Laravel Sail, que não vai para produção. O ensaio local da pilha de produção roda na máquina de desenvolvimento, com o `docker-compose.prod.local.yml` por cima do `docker-compose.prod.yml` (o comando está no cabeçalho do arquivo), e nunca entra na VPS. A produção numa VPS, com publicação pelo GitHub Actions, está na [seção 14](#14-produção-na-vps); as seções 10 a 12 valem para o Sail e a produção, e os comandos delas são os da VPS.
>
> **Produção no ar desde 19/10/2026.** O release #105 publicou o backend na VPS real, e os deploys seguintes saíram pelo mesmo pipeline. Antes disso, a pilha, a publicação com rollback, o bootstrap numa VPS de ensaio zerada, o backup e o restore foram ensaiados localmente. O que a VPS real já provou e o que ainda falta, com a evidência, está na [seção 14.12](#1412-o-que-a-vps-real-já-provou-e-o-que-falta).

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

A lista completa do `.env` de produção, com a marcação do que a trava exige, do que é segredo e do que vale o default, é o [`.env.production.example`](../.env.production.example). A tabela abaixo explica as que pedem cuidado.

| Variável | Valor em dev | Valor em produção |
|---|---|---|
| `APP_ENV` | `local` | `production` |
| `APP_DEBUG` | `true` | `false` |
| `CLINICAL_DISK` | `local` | `clinical` (Cloudflare R2) |
| `R2_ACCESS_KEY_ID`, `R2_SECRET_ACCESS_KEY`, `R2_BUCKET`, `R2_ENDPOINT` | vazias | obrigatórias quando `CLINICAL_DISK=clinical` |
| `MAIL_MAILER`, `MAIL_HOST`, `MAIL_PORT` | `smtp` para o Mailpit (`mailpit:1025`) | `resend`; `MAIL_HOST` e `MAIL_PORT` deixam de ser usados |
| `BROADCAST_CONNECTION` | `reverb` | `reverb`: o aviso de tempo real sai pelo serviço `reverb` da pilha |
| `REVERB_APP_KEY`, `REVERB_APP_SECRET` | valores locais fixos do `.env.example` | gerados com `openssl rand -hex 16`; a trava recusa subir com qualquer uma vazia (seção 14.2). A chave é pública e o frontend recebe a mesma; o segredo fica só no backend |
| `REVERB_HOST`, `REVERB_PORT`, `REVERB_SCHEME` | `reverb`, `8080`, `http` (o serviço do Sail) | os mesmos: app e worker publicam no `reverb` pela rede interna. O navegador não usa estas; ele chega por `wss` no `API_DOMAIN` |
| `MAIL_FROM_ADDRESS` | `noreply@luxclin.app.br` | o `noreply@` do domínio verificado |
| `MAIL_SUPPORT_ADDRESS` | `luxclin.app@gmail.com` | a caixa de suporte monitorada; é o Reply-To de todo e-mail, menos o lembrete de atendimento da clínica com e-mail cadastrado e válido, e o endereço impresso no rodapé |
| `RESEND_API_KEY` | vazia | obrigatória quando `MAIL_MAILER=resend`, e o `MAIL_FROM_ADDRESS` precisa estar no domínio verificado |
| `RESEND_WEBHOOK_SECRET` | vazia | obrigatória: sem ela a rota de webhook recusa **todo** evento de devolução, e o sistema para de aprender quais endereços não recebem mais |
| `MAIL_LEGAL_LINE` | vazia | o endereço e o CNPJ do Luxclin, numa linha. Vai no rodapé dos e-mails e no recibo em PDF do pagamento da assinatura, como dado de quem recebeu. **Preencha antes de cobrar a primeira assinatura:** vazia, o recibo sai sem identificar o recebedor |
| `MAIL_REMINDER_DAILY_LIMIT`, `MAIL_REMINDER_MONTHLY_LIMIT` | `60`, `2400` | os mesmos, ou o teto que o plano do provedor de e-mail permitir. São o teto do lembrete de atendimento, comparado com **todo** e-mail que saiu no dia e no mês, no fuso de São Paulo: atingido, o lembrete deixa de sair e a marca fica `quota_exhausted`; os outros e-mails nunca são barrados ([documento 21](arquitetura/21-lembrete-e-confirmacao-por-email.md), "O orçamento e o contador") |
| `OPERATOR_ALERT_EMAIL` | vazia | a caixa de quem opera o sistema: recebe o alerta de situação que exige ação manual, como a clínica de teste retida, o pagamento divergente, a assinatura inesperada e o aviso por e-mail que não sai ([documento 15](arquitetura/15-observabilidade.md), "O alerta ao operador"). Vazia, o alerta sai só no log em nível de erro (e no Sentry) |
| `TRIAL_FINGERPRINT_KEY` | vazia (vale a `APP_KEY`) | uma chave aleatória própria, **preenchida antes de subir esta versão**, isto é, antes da primeira impressão gravada. É a chave do HMAC das impressões de e-mail e CNPJ que impedem um segundo teste gratuito. Preencher depois, ou trocar, equivale a trocar a chave em uso: as impressões já gravadas deixam de casar e quem já passou pelo Luxclin ganha outro teste. Com ela preenchida, a `APP_KEY` pode ser rotacionada sem apagar a antifraude ([documento 18](arquitetura/18-teste-gratuito-ciclo-de-vida.md), seção "Um teste por e-mail e por CNPJ") |
| `BILLING_ENFORCE_MODULES` | sem valor (desligada fora de produção) | **sem valor** (o `.env.production.example` a declara vazia). Ausente ou vazia, a chave liga sozinha com `APP_ENV=production` e cada clínica usa só os módulos do plano; com valor que não é booleano, também liga. Ela vem comentada no `.env.example` de propósito, porque `false` dá todos os módulos a todas as clínicas: em produção, a trava `deploy:check-config` recusa subir com ela desligada |
| `ABACATEPAY_API_KEY` | chave de Dev Mode | a chave de produção da AbacatePay, com as permissões mínimas da seção 10. O ambiente (produção ou Dev Mode) vem da chave, não do endereço |
| `ABACATEPAY_DEV_MODE` | sem valor (vale `true` fora de produção) | sem valor em produção (vale `false`); a trava recusa subir com `true` (seção 14.2). Toda resposta do gateway e todo evento do webhook com `devMode` diferente deste são recusados: evento de teste não ativa nada em produção |
| `ABACATEPAY_URL`, `ABACATEPAY_TIMEOUT` | `https://api.abacatepay.com/v2`, `10` | os mesmos. O timeout é por chamada, em segundos; estourado, a rota responde 503 sem nova tentativa |
| `ABACATEPAY_WEBHOOK_SECRET` | o segredo do webhook de Dev Mode | obrigatória: o segredo cadastrado no webhook da AbacatePay (seção 10). Sem ela o webhook responde 503 a todo evento, o operador é alertado e o gateway reentrega por até 18 horas |
| `ABACATEPAY_WEBHOOK_PUBLIC_KEY` | sem valor | sem valor: vale a chave pública que a AbacatePay publica para o HMAC do corpo. Só muda se a AbacatePay trocar a chave |

> **O remetente é `noreply@` no domínio, e a resposta vai para o suporte.** O corpo do e-mail convida a responder e mostra o endereço de suporte, então todo e-mail sai com `Reply-To` igual ao `MAIL_SUPPORT_ADDRESS` (`mail.reply_to` em `config/mail.php`). Assim o remetente fica no domínio verificado e a resposta ainda chega numa caixa viva: caixa de retorno morta contradiz o próprio corpo e joga contra a reputação do domínio, porque provedor grande lê isso como sinal de remetente descuidado. A caixa de suporte precisa estar monitorada por alguém. A exceção é o lembrete de atendimento, que responde para o e-mail da clínica quando ela tem um válido ([documento 21](arquitetura/21-lembrete-e-confirmacao-por-email.md), "O Reply-To").

As fotos clínicas são dado sensível de saúde: o disco `clinical` é declarado com `visibility: private` e o acesso é sempre por URL assinada com TTL de `CLINICAL_PHOTO_URL_TTL` minutos (padrão 60). **Nunca aponte `CLINICAL_DISK` para um disco público.**

> **As chaves do bucket são organizadas por clínica e paciente.** A foto clínica vai para `clinics/{clinic_id}/clients/{client_id}/photos/{record_id}/{uuid}.{ext}`, com a miniatura na mesma pasta como `thumb_{uuid}.jpg` (ou com a extensão do original, quando o redimensionamento não é possível; se a gravação da miniatura falhar, a foto fica sem miniatura), e o documento do paciente para `clinics/{clinic_id}/clients/{client_id}/documents/{uuid}.{ext}`. Clínica e paciente vêm do servidor (do prontuário, na foto; da clínica de quem envia e do paciente da rota, no documento), o nome é um UUID e a extensão sai do conteúdo, nunca da requisição. Os arquivos gravados antes dessa estrutura continuam em `clinical-records/{record_id}/` e `client-documents/{client_id}/` e não foram migrados: leitura, URL assinada e exclusão usam o `path` gravado no banco, então as duas estruturas convivem.

> **`R2_BUCKET` precisa ser preenchida, mesmo tendo default.** `config/filesystems.php` cai em `luxclin-clinical` quando ela vem vazia, e esse nome está reservado ao bucket de produção. Qualquer ambiente que aponte para o R2 sem declarar o próprio bucket grava junto com os dados reais.

> **O disco `clinical` depende do pacote `league/flysystem-aws-s3-v3`**, que é quem fornece o driver `s3` ao Flysystem. Ele está declarado no `composer.json`; se for removido, o upload de foto volta a responder 500 com `Class "League\Flysystem\AwsS3V3\PortableVisibilityConverter" not found`, e apenas em runtime, porque nenhuma verificação de subida cobre isso. O teste `tests/Unit/Config/ClinicalDiskDriverTest.php` existe para transformar essa remoção em suíte vermelha.

### Variáveis que existem e não são usadas

`SCRIBE_AUTH_KEY` só é usada ao gerar a documentação da API.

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

As portas do `docker-compose.yml` (aplicação, Postgres, Redis, Mailpit e Reverb) são publicadas só em `127.0.0.1`: outra máquina da rede local não alcança o ambiente de desenvolvimento.

> **A senha do Postgres é gravada no volume na primeira subida.** Se você mudar `DB_PASSWORD` depois, o container continuará com a senha antiga — é preciso `sail down -v` para descartar o volume `sail-pgsql` e recriar. Use o `password` do `.env.example` e não mexa depois de subir.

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

> O `.env` é a fonte da verdade do client: o mesmo seeder cria o client em produção (seção 14.9).

---

## 8. Dados iniciais

**Papéis e permissões** (obrigatório em qualquer ambiente — sem isso nenhuma rota autorizada funciona):

```bash
sail artisan db:seed --class=RolesAndPermissionsSeeder
```

Cria o catálogo de permissões (enum `PermissionName`) e o papel global `client`, e reprovisiona os papéis de equipe de cada clínica que já existe. Os papéis de equipe (`owner`, `admin`, `professional`, `receptionist`) são de cada clínica e nascem no provisionamento dela (`clinic:provision`); por isso o seeder roda **antes** de provisionar qualquer clínica.

**Preços da assinatura** (obrigatório em qualquer ambiente que venda):

```bash
sail artisan db:seed --class=BillingPriceSeeder
sail artisan billing:catalog-sync
```

O seeder cria os dez preços do catálogo atual (Essencial, Profissional e Premium, mensal e anual; Essencial e Profissional também com o preço de fundadora), sem duplicar o que já existe pelo `external_id`. A tabela está no [documento 19](arquitetura/19-assinatura-e-cobranca.md), seção "Catálogo e preços". O `billing:catalog-sync` cria na AbacatePay o produto de cada preço ativo que ainda não tem um e vincula o que já existe lá com o mesmo `externalId`. Ele precisa da `ABACATEPAY_API_KEY` e roda **depois** do seeder: checkout de preço sem produto no gateway responde 503. A saída tem uma linha por preço sem produto. `produto do gateway com o mesmo externalId tem outro preço ou ciclo, nada vinculado` e `gateway indisponível, ver log` fazem o comando terminar com código 1; rodar de novo é seguro.

**Ambiente que já existia antes da assinatura:** rode as migrations, o `RolesAndPermissionsSeeder` **de novo** (sem o `billing.manage` no catálogo, o `clinic:provision` falha com "O catálogo de permissões não existe neste ambiente" e o owner das clínicas existentes não recebe a permissão), o `BillingPriceSeeder` e o `billing:catalog-sync`, nesta ordem. A migration `2026_10_10_000004_grant_legacy_subscriptions_to_active_clinics` dá às clínicas `active` existentes uma assinatura Premium sem data de fim (`legacy`), então nenhuma perde módulo.

> **Banco criado antes das permissões por clínica:** os papéis de equipe eram globais e conviveriam com os da clínica, deixando a resolução de papel ambígua. Não há migração de dados: recrie o banco com `sail artisan migrate:fresh --seed`, que apaga tudo — vale porque ainda não há ambiente com dados reais (ver [Autorização](arquitetura/04-autorizacao-spatie-teams.md)).

**Contas e dados de teste** (só em desenvolvimento — não rodar em produção):

```bash
sail artisan db:seed
```

Roda `PassportSeeder`, `RolesAndPermissionsSeeder`, `BillingPriceSeeder`, `TestUsersSeeder` e `ProcedureProfessionalSeeder`. A clínica de teste ganha uma assinatura manual Premium sem data de fim. Contas criadas:

| E-mail | Senha | Papel |
|---|---|---|
| `owner@luxclin.app.br` | `password` | owner |
| `admin@luxclin.app.br` | `password` | admin |
| `profissional@luxclin.app.br` | `password` | professional |

---

## 9. Processos de apoio

As notificações (convite de equipe, convite de onboarding, redefinição de senha, avisos da assinatura e do teste gratuito, com o recibo em PDF montado no worker) são enfileiradas e **só saem com um worker rodando**. A fila usa Redis, que o `docker-compose.yml` já sobe como serviço `redis` (`redis:7-alpine`).

Quem consome é o serviço `worker` do Compose, que sobe junto com `sail up -d` e se mantém de pé por `restart: unless-stopped`. **Não levante um `queue:work` manual ao lado dele:** os dois disputariam a mesma fila, e os flags de supervisão do serviço (`--tries=3`, `--backoff=30,120`, `--timeout=60`) não valeriam para o processo avulso.

**Um worker parado é uma falha silenciosa:** a tela responde normalmente e o e-mail simplesmente não chega. Para checar se o consumidor está vivo:

```bash
sail artisan queue:heartbeat-check
```

Em produção o worker é o serviço `worker` do `docker-compose.prod.yml`, supervisionado pelo `restart: unless-stopped` e recriado a cada publicação do backend junto do `app` (seção 14.4). O desenho está em [`docs/arquitetura/09-fila-e-worker.md`](arquitetura/09-fila-e-worker.md).

O servidor de WebSocket é o serviço `reverb`, que também sobe com `sail up -d` (`reverb:start` na 8080 do container) e publica no host a porta `FORWARD_REVERB_PORT` (padrão 8080), que é onde o frontend local abre o WebSocket. Em worktree, onde a 8080 costuma estar ocupada, defina outra no `.env`. Mudança nas `REVERB_*` ou em `config/reverb.php` só vale depois de `sail restart reverb`. O desenho está em [`docs/arquitetura/20-tempo-real-websocket.md`](arquitetura/20-tempo-real-websocket.md).

---

## 10. Gateway de pagamento (AbacatePay)

A assinatura é cobrada pela AbacatePay ([documento 19](arquitetura/19-assinatura-e-cobranca.md)). Antes de abrir o checkout em produção:

1. **Uma loja exclusiva do Luxclin.** O webhook trata como inesperada, e cancela no gateway, toda assinatura que o Luxclin não abriu. Loja compartilhada com outro produto teria as assinaturas dele canceladas.
2. **A chave de API com o mínimo.** A chave da AbacatePay não é editável: faltou permissão, é criar outra, e chamada sem a permissão responde 401 `Insufficient permissions`. O backend chama só estes endpoints:

   | Endpoint | Quem chama |
   |---|---|
   | `GET /products/get`, `POST /products/create` | `billing:catalog-sync` e a cobrança da diferença do upgrade |
   | `POST /customers/create` | checkout |
   | `POST /subscriptions/create`, `GET /subscriptions/checkouts/get`, `GET /subscriptions/checkouts/list`, `POST /subscriptions/checkouts/delete` | checkout, webhook e reconciliação |
   | `GET /subscriptions/get`, `GET /subscriptions/list`, `POST /subscriptions/cancel`, `POST /subscriptions/change-plan` | webhook, reconciliação, troca de plano e cancelamento |
   | `POST /checkouts/create`, `GET /checkouts/get` | cobrança avulsa da diferença do upgrade |

   Pelos nomes de permissão do painel, isso é `PRODUCT:CREATE/READ`, `CUSTOMER:CREATE`, `CHECKOUT:CREATE/READ` e `SUBSCRIPTION:CREATE/READ/DELETE`. Webhook, cupom, reembolso e transparente ficam de fora: o webhook é cadastrado no painel e o reembolso é feito lá. Qual permissão cobre o `change-plan` e o delete de checkout de assinatura não foi conferido (a validação em Dev Mode usou uma chave de escopo completo): crie a chave mínima em Dev Mode primeiro, faça um checkout, uma troca de plano e um cancelamento, e só então crie a de produção com o mesmo conjunto.
3. **O catálogo no gateway:** `BillingPriceSeeder` e `billing:catalog-sync` (seção 8).
4. **O webhook.** No painel da AbacatePay, em produção (não em Dev Mode), cadastre o endereço `https://api.luxclin.app.br/api/webhooks/abacatepay` (o `API_DOMAIN`), **sem** query, com um segredo aleatório (`openssl rand -hex 24`) que vai também para a `ABACATEPAY_WEBHOOK_SECRET`. A AbacatePay acrescenta `?webhookSecret=<segredo>` em cada entrega. Marque os eventos que o backend trata:

   - `subscription.completed`, `checkout.completed`, `subscription.renewed`, `subscription.payment_failed` e `subscription.cancelled`;
   - `checkout.refunded` e `checkout.disputed`, que só alertam o operador;
   - `subscription.plan_changed`, que só confere a troca pedida pelo Luxclin e a registra na trilha (ou alerta a divergência).

   Outros eventos não fazem mal: respondem 200 `ignored`.
5. **O segredo fora dos logs do nginx, só no host da API.** Os webhooks sempre apontam para `https://<API_DOMAIN>/api/webhooks/...` (`https://api.luxclin.app.br/...`), nunca para o `APP_DOMAIN`: no host do app a requisição vai para o Next, e o access log desse host usa o formato padrão, com a query e o segredo. Na porta 80 a proteção vale para os dois hosts, mas o 301 manda o provedor para o mesmo caminho em `https`, e lá vale o host que ele usou. O segredo vai na URL, e o access log padrão do nginx grava a linha da requisição inteira, com a query. O backend tira o `webhookSecret` da requisição antes de qualquer log da aplicação, e o nginx versionado faz o mesmo do lado dele: as locations de `/api/webhooks/` gravam o access log sem a query e só registram erro a partir de `crit`, porque a mensagem de erro de upstream traz a query e não tem formato (seção 14.5). Quem mudar o template não pode tirar o `include snippets/webhook-logs.conf` dessas locations. Quem tem o segredo consegue entregar evento falso. Pagamento, renovação e cancelamento falsos não ativam nada, porque são conferidos no gateway, mas geram ruído e alerta. Uma troca de plano falsa (`subscription.plan_changed`) também não muda acesso, plano nem assinatura: no máximo vira um alerta de divergência ou de assinatura desconhecida, ou uma linha na trilha confirmando um pedido de troca que a própria clínica fez pelo Luxclin; e a falha de cobrança é conferida só pela assinatura, então dá para forjar uma falha para uma assinatura real e mandar aos owners um e-mail de falha indevido por período, sem mudar o acesso ([documento 19](arquitetura/19-assinatura-e-cobranca.md), "Riscos aceitos").
6. **A conferência.** `billing:status` lista o plano efetivo, a origem, o acesso e o último dia de cada clínica (seção 11, "Runbook da assinatura").

O endereço do webhook fica fora da topologia Navegador → nginx → Next → API da seção 14: a AbacatePay chama o host público da API, onde o nginx só deixa passar `POST /api/webhooks/*` e o health, e o teto `billing-webhook` (120 por minuto) conta o IP dela.

---

## 11. Scheduler

Oito rotinas estão agendadas em `routes/console.php`, sete diárias e uma de hora em hora, todas com `withoutOverlapping()`, `onOneServer()` e `Log::error` na falha. O horário é o do fuso da aplicação, que é UTC, menos o da `appointments:send-reminders`, agendada no fuso de São Paulo:

| Comando | UTC | Brasília | O que faz |
|---|---|---|---|
| `ml:build-features` | 03:10 | 00:10 | Materializa a feature store do dia anterior ([documento 16](arquitetura/16-feature-store-ml.md)) |
| `clinic:process-trials` | 04:00 | 01:00 | Lembra o fim do teste gratuito (D-4, D-1), vence o teste (D0), avisa da eliminação e elimina a clínica não convertida ([documento 18](arquitetura/18-teste-gratuito-ciclo-de-vida.md)) |
| `billing:reconcile` | 04:05 | 01:05 | Confere no gateway os checkouts pendentes e as assinaturas pagas: ativa o pagamento sem webhook, grava o cancelamento feito lá, aplica a renovação perdida, pede a troca de plano agendada na véspera da cobrança e alerta divergências ([documento 19](arquitetura/19-assinatura-e-cobranca.md)) |
| `billing:process` | 04:15 | 01:15 | Grava a régua de acesso da assinatura, manda os avisos de prazo e tenta de novo os de evento, aplica o plano menor já cobrado, tira o preço de fundadora, descarta o checkout pendente de clínica a eliminar e apaga o corpo dos eventos antigos do webhook ([documento 19](arquitetura/19-assinatura-e-cobranca.md)) |
| `clinic:discard-expired-registrations` | 04:30 | 01:30 | Apaga as intenções de cadastro público vencidas sem confirmação ([documento 8](arquitetura/08-provisionamento-clinica.md), "Abuso e repetição") |
| `portal:discard-expired-registrations` | 04:35 | 01:35 | Apaga as intenções de autocadastro do portal vencidas sem confirmação, com o CPF digitado ([documento 8](arquitetura/08-provisionamento-clinica.md), "Repetição, abuso e descarte") |
| `appointments:send-reminders` | 13:00 | 10:00 | Enfileira o lembrete por e-mail dos atendimentos pendentes de amanhã, no fuso de cada clínica com o lembrete ligado, e marca quem ficou sem ([documento 21](arquitetura/21-lembrete-e-confirmacao-por-email.md)) |
| `clients:expire-exports` | toda hora, aos 20 min | toda hora, aos 20 min | Apaga do disco o CSV das exportações de pacientes com as 24 horas vencidas e marca o pedido como `expired`, inclusive o que parou em `pending` ou `processing`. O minuto 20 fica longe da virada da hora e dos minutos das rotinas diárias, e o arquivo vencido dura no disco no máximo uma hora além do prazo; a consulta já o dá como `expired` no vencimento, sem esperar a rotina |

Quem dispara é o **cron do host**, que chama `schedule:run` a cada minuto dentro do container `app`. Não há container de scheduler, por causa da memória da VPS (a decisão está em [`09-fila-e-worker.md`](arquitetura/09-fila-e-worker.md), "Decisão 7"). A linha versionada é [`docker/scheduler/luxclin.cron`](../docker/scheduler/luxclin.cron).

**Sem o cron, nenhuma delas roda.** O `schedule:list` lista as rotinas do mesmo jeito, e o servidor não avisa que ninguém as chama. Quem avisa é o Sentry, pelo monitor de cron da `clinic:process-trials` (`sentryMonitor('clinic-process-trials')` em `routes/console.php`), a única rotina que elimina a clínica inteira, prontuário incluso. Ela manda um check-in no início e outro no fim, e o monitor marca a execução perdida quando o check-in não chega no horário e o erro quando a rotina falha; como todas rodam pelo mesmo cron, o check-in perdido dela é também o aviso de que as outras pararam. As outras sete não têm monitor, porque o plano gratuito do Sentry tem cota de 1: a exceção não tratada delas sobe ao Sentry como erro, e a saída com código diferente de 0 sem exceção fica no `Log::error` do `onFailure`. Onde olhar: **Crons**, no painel do Sentry, projeto `luxclin-backend`. O monitor nasce no primeiro check-in, então só aparece depois da primeira execução publicada; o porquê de uma rotina só e a cota estão no [documento 15](arquitetura/15-observabilidade.md), "O que está ligado no painel".

> **Os comandos desta seção e das seções 10 e 12 são da VPS.** Rode como o usuário de deploy, de dentro do `DEPLOY_PATH` (`sudo -iu deploy`, depois `cd /opt/luxclin`), e sempre com `-f docker-compose.prod.yml`: o arquivo da VPS tem esse nome, e sem o `-f` o Compose procura um `docker-compose.yml` que lá não existe. Em desenvolvimento, `docker compose -f docker-compose.prod.yml exec app php artisan` vira `sail artisan`.

### Instalar

O `deploy/bootstrap.sh` instala a linha (seção 14.9): ele monta o `/etc/cron.d/luxclin` a partir dos modelos do repositório, troca `<DIR_DO_DEPLOY>` pelo `DEPLOY_PATH` e `<SERVICO_APP>` por `app`, e põe o usuário de deploy em cada linha. O mesmo arquivo leva a renovação do certificado, a limpeza semanal de imagens e, quando configurado, o backup (seção 14.10). Modelo alterado no repositório só chega ao `/etc/cron.d/luxclin` rodando o bootstrap de novo (seção 14.9, "Rodar o bootstrap de novo"). Com o backup ligado, o arquivo dessa rodada precisa trazer todas as `BACKUP_S3_*` e a `BACKUP_AGE_RECIPIENT`: faltando uma das chaves de credencial, bucket ou destinatário, o cron é reescrito sem a linha do backup, e o único aviso é um `PENDENTE` no fim; `BACKUP_S3_PROVIDER` e `BACKUP_S3_REGION` vazias mantêm a linha, mas reescrevem o `rclone.conf` com provider `Cloudflare` e sem região (seção 14.9).

1. Confira o arquivo:

   ```bash
   cat /etc/cron.d/luxclin
   ```

2. Rode a linha uma vez à mão, sem o redirecionamento, para provar o diretório e o nome do serviço:

   ```bash
   cd /opt/luxclin && docker compose -f docker-compose.prod.yml exec -T app php artisan schedule:run
   ```

   Fora do horário das rotinas a saída esperada é `No scheduled commands are ready to run.`. Erro de serviço inexistente ou de diretório aqui é o mesmo erro que o cron vai ter em silêncio, porque a linha manda a saída para `/dev/null`.

3. Confira o que está agendado:

   ```bash
   docker compose -f docker-compose.prod.yml exec app php artisan schedule:list
   ```

   ```
     10 3 * * *  php artisan ml:build-features ............ Next Due: ...
     0  4 * * *  php artisan clinic:process-trials ........ Next Due: ...
     5  4 * * *  php artisan billing:reconcile ............ Next Due: ...
     15 4 * * *  php artisan billing:process .............. Next Due: ...
     30 4 * * *  php artisan clinic:discard-expired-registrations ... Next Due: ...
     35 4 * * *  php artisan portal:discard-expired-registrations ... Next Due: ...
     0 13 * * *  php artisan appointments:send-reminders .. Next Due: ...
     20 * * * *  php artisan clients:expire-exports ....... Next Due: ...
   ```

### As travas moram no cache `database`

O `onOneServer()` e o `withoutOverlapping()` precisam de um cache com trava atômica. O cache do projeto é `database` (`CACHE_STORE` no `.env.example`, `config/cache.php`), e a trava fica na tabela `cache_locks`, criada pela migration `0001_01_01_000001_create_cache_table`. Trocar o `CACHE_STORE` por um driver sem trava compartilhada entre os containers (`array`, ou `file` com mais de um container) desliga as duas garantias sem erro nenhum.

A trava do `withoutOverlapping()` vale 24 horas. Se o container cair no meio de uma rotina, a próxima execução pode ser pulada até ela vencer. Para soltar antes:

```bash
docker compose -f docker-compose.prod.yml exec app php artisan schedule:clear-cache
```

### Efeito colateral: o `ml:build-features` passa a rodar

O `ml:build-features` está agendado desde a feature store, mas nenhum processo chamava o scheduler, então até aqui ele só rodava à mão. Com o cron instalado ele passa a varrer todas as clínicas toda madrugada, dentro do container da aplicação e portanto no teto de memória dela (512 MB, [documento 9](arquitetura/09-fila-e-worker.md), decisão 4). O pico medido é de 90 MB numa clínica de 20 mil clientes ([documento 16](arquitetura/16-feature-store-ml.md), "Volume e memória").

### Runbook da rotina do teste gratuito

Provisionar uma clínica em teste (14 dias de uso pleno, padrão de `config/trial.php`):

```bash
docker compose -f docker-compose.prod.yml exec app php artisan clinic:provision "Nome" <cnpj> "Dono" dono@clinica.com.br --trial
```

Sem `--trial` a clínica nasce `active` e o comando exige uma assinatura manual: `--plan=essencial|profissional|premium` e `--until=AAAA-MM-DD` (último dia, no fuso da clínica) ou `--indefinite`, com `--interval=monthly|annual` opcional. O `--trial` não vale com `--resend`, e as opções do plano não valem com nenhum dos dois: o comando recusa.

A clínica sai do teste sozinha quando o owner assina pelo checkout. Converter à mão, com uma assinatura manual (cortesia ou acordo fora do checkout):

```bash
docker compose -f docker-compose.prod.yml exec app php artisan clinic:convert-trial <cnpj> --plan=profissional --until=2027-01-31
```

Vale para clínica em `trial` ou `trial_expired`, inclusive depois do aviso de eliminação, e devolve a escrita na hora sem perda de dado. Clínica já `active` ou CNPJ inexistente terminam com erro em português e código de saída 1.

O `clinic:process-trials` imprime **uma linha por clínica tocada**, com o id e o que aconteceu, e no fim o total:

| Linha | Significa |
|---|---|
| `owners lembrados do fim do teste` | Lembrete D-4 ou D-1 enfileirado para os owners ativos |
| `nenhum owner ativo recebe e-mail, admin lembrado do fim do teste` | O lembrete foi para o admin ativo mais antigo |
| `lembrete do fim do teste não enviado: nenhum owner ou admin ativo recebe e-mail; alerta ao operador` | Ninguém para lembrar; o teste segue normalmente |
| `teste vencido` | O fim do teste chegou, o estado foi gravado como `trial_expired` e o aviso do fim do teste (D0) saiu ou não era devido |
| `teste vencido, mas o aviso do fim do teste falhou, ver log` | A clínica venceu, o D0 não saiu e não volta a ser tentado; o comando termina com código 1 |
| `owners avisados da eliminação` | O aviso de eliminação foi enfileirado para todos os owners ativos que recebem e-mail, e a marca foi gravada |
| `nenhum owner ativo recebe e-mail, admin avisado da eliminação` | A clínica não tem owner ativo, ou nenhum owner ativo tem e-mail que receba: o aviso foi para o admin ativo mais antigo |
| `aviso de eliminação enviado só a parte dos destinatários, marca gravada; os demais ficam sem ele, ver log` | O despacho falhou no meio. A marca vale para quem recebeu, e o comando termina com código 1 |
| `aviso de eliminação enviado, mas a clínica mudou (assinou) antes da marca: aviso sem marca, nada mais feito` | A clínica assinou entre a escolha dos destinatários e a gravação, ou outra execução da rotina gravou a marca antes: o e-mail saiu, a marca desta execução não. Uma execução manual simultânea à do agendador cai aqui e manda o aviso duas vezes no mesmo dia, porque o `withoutOverlapping()` só separa as execuções do agendador |
| `aviso de eliminação enviado só a parte dos destinatários, e a clínica mudou (assinou) antes da marca: ...` | As duas coisas acima juntas; código 1 |
| `aviso não entregue, nenhum owner ou admin ativo recebe e-mail: clínica retida; alerta ao operador, um por janela` | Ninguém para avisar. A clínica não é avisada nem eliminada, e o alerta ao operador é disparado, a menos que o mesmo alerta já tenha saído nas últimas 20 horas. Sem `OPERATOR_ALERT_EMAIL`, ele sai só no log |
| `eliminada` | Banco da clínica apagado; os arquivos saem do storage ou ficam pendentes para a próxima execução |
| `estado mudou antes do processamento, nada feito` | Uma conversão ou outra execução chegou antes, entre a seleção e o lock; no aviso de eliminação, também todos os endereços escolhidos bloqueados entre a escolha e o despacho (nada sai, nada é gravado). Sem marca, a clínica ainda devida volta no dia seguinte. Clínica com checkout pendente cai aqui na eliminação até o `billing:process` descartar o checkout |
| `falhou, ver log` | Exceção nessa clínica. As outras seguem, e o comando termina com código 1 |

Quando a execução tentou de novo arquivos que ficaram no storage em eliminações anteriores, sai também uma linha `arquivos pendentes` com quantos saíram e quantos continuam pendentes; se a nova tentativa falhar inteira, a linha diz `falhou, ver log` e o comando termina com código 1. Cada arquivo que não sai fica em `pending_file_deletions` e sobe um `error` no log com o disco e os caminhos.

A linha de clínica retida **se repete a cada dia**, junto de um `warning` no log com o `clinic_id`, e a clínica fica em `trial_expired` indefinidamente, sem eliminação, porque a eliminação exige o aviso despachado. O alerta ao operador (`error` no log e e-mail para `OPERATOR_ALERT_EMAIL`) sai no máximo uma vez a cada 20 horas por clínica. As retidas são listadas por:

```bash
docker compose -f docker-compose.prod.yml exec app php artisan clinic:retained-trials
```

Para resolver:

- **Converter**, se a clínica assinou fora do checkout (`clinic:convert-trial`);
- **E-mail bloqueado:** o bloqueio transitório vence sozinho em 72 horas e a rotina tenta de novo no dia seguinte. O permanente não tem desbloqueio ([documento 12](arquitetura/12-email-transacional.md), "Pendências conhecidas"): o caminho é o owner ou o admin trocar o e-mail pelo `/me/email-change`, que continua aberto com o teste vencido;
- **Sem owner nem admin ativo:** não há comando que atribua owner a uma clínica existente, então é intervenção manual no banco.

### Runbook da assinatura

Os comandos do operador localizam a clínica pelo CNPJ, com ou sem máscara, e terminam com mensagem em português e código 1 quando recusam. O desenho por trás de cada um está no [documento 19](arquitetura/19-assinatura-e-cobranca.md).

```bash
# Situação de todas as clínicas: acesso efetivo, plano, origem, ciclo, último dia (no fuso da clínica) e fundadora
docker compose -f docker-compose.prod.yml exec app php artisan billing:status

# Cortesia: assinatura manual, que substitui a manual vigente
docker compose -f docker-compose.prod.yml exec app php artisan billing:grant <cnpj> --plan=profissional --until=2027-01-31
docker compose -f docker-compose.prod.yml exec app php artisan billing:grant <cnpj> --plan=premium --indefinite

# Encerra a assinatura manual vigente: a clínica passa ao Essencial
docker compose -f docker-compose.prod.yml exec app php artisan billing:revoke <cnpj>

# Preço de fundadora
docker compose -f docker-compose.prod.yml exec app php artisan billing:founder <cnpj> --enable
docker compose -f docker-compose.prod.yml exec app php artisan billing:founder <cnpj> --disable
```

- **`billing:grant`** aceita `--interval=monthly|annual`, opcional. Recusa clínica em teste (o caminho é o `clinic:convert-trial`) e clínica com assinatura paga ativa no gateway: a cortesia não substitui nem encerra uma assinatura paga. `--until` é o último dia, no fuso da clínica, e precisa ser futuro; a assinatura com data de fim segue a régua de atraso depois dela. `--indefinite` não tem fim: confira as cortesias esquecidas no `billing:status`.
- **`billing:revoke`** só encerra assinatura manual ou legado. Atenção: ele não confere o estado de acesso, e a clínica sem assinatura fica `active` no Essencial, mesmo que estivesse suspensa ou bloqueada.
- **`billing:founder`** vale para o próximo checkout e a próxima troca de plano. A rotina tira a flag de quem entra em `suspended`, `canceled` ou `blocked`.

**Reembolso e contestação.** A AbacatePay não reembolsa assinatura pela API e não avisa estorno de assinatura por evento. O reembolso é feito no painel, e o registro, aqui:

```bash
# Depois de reembolsar no painel: encerra o período pago, cancela no gateway, clínica em canceled
docker compose -f docker-compose.prod.yml exec app php artisan billing:refund <cnpj> [--checkout=bill_...]

# Contestação aberta no cartão: clínica em somente leitura, sem fundadora, assinatura cancelada no gateway
docker compose -f docker-compose.prod.yml exec app php artisan billing:chargeback <cnpj> [--checkout=bill_...]
```

Sem `--checkout`, vale o último pagamento de período da assinatura vigente. Pagamento de assinatura já substituída, ou a diferença avulsa de um upgrade, só é marcado, com alerta para o operador decidir o resto. Gateway fora do ar desfaz o registro (`Nada foi registrado, rode de novo.`). Pagamento já registrado como reembolso ou contestação é recusado.

**As rotinas, à mão.** Os três comandos são seguros de repetir:

```bash
docker compose -f docker-compose.prod.yml exec app php artisan billing:reconcile
docker compose -f docker-compose.prod.yml exec app php artisan billing:process
docker compose -f docker-compose.prod.yml exec app php artisan billing:catalog-sync
```

O `billing:reconcile` imprime uma linha por item com mudança ou divergência (`<clinic_id> <id no gateway>` e o resultado: `activated`, `renewed`, `upgraded`, `recorded`, `already_applied`, `unmatched` ou `rejected`) e termina com código 1 se algum item falhar. O `billing:process` imprime:

| Linha | Significa |
|---|---|
| `<de> → <para>` | Transição de acesso gravada (por exemplo `active → past_due`), com `, plano agendado aplicado (<plano>)` e `, preço de fundadora removido` quando for o caso |
| `<status>, preço de fundadora removido` ou `<status>, plano agendado aplicado (<plano>)` | Sem transição de acesso: só a fundadora saiu, ou só o plano menor foi gravado |
| `aviso por e-mail (<marco>): enviado aos owners` | Aviso de prazo enviado, ou aviso de evento pendente enviado na nova tentativa |
| `aviso por e-mail (<marco>): nenhum owner ativo recebe e-mail, enviado a um admin` | Foi para o admin ativo mais antigo |
| `aviso por e-mail (<marco>): não enviado: nenhum owner ou admin ativo recebe e-mail; alerta ao operador` | Ninguém para avisar. O aviso volta a ser tentado no dia seguinte |
| `aviso por e-mail (<marco>): falhou, ver log` | O despacho falhou; o comando termina com código 1 |
| `aviso por e-mail: falhou, ver log` | A rotina não conseguiu nem decidir o aviso de prazo da clínica (exceção antes de escolher o marco); código 1 |
| `avisos pendentes: falhou, ver log` | A nova tentativa inteira falhou; código 1 |
| `checkout pendente descartado, eliminação liberada` | Clínica em teste vencida e avisada com checkout aberto: o checkout foi descartado e a eliminação acontece na próxima execução do `clinic:process-trials` |

Fora da tabela, a linha informativa `<n> evento(s) antigo(s) do webhook sem o corpo.` diz quantos eventos tiveram o corpo apagado pela retenção de 90 dias, e o total `<n> clínica(s) atualizada(s).` fecha a execução sem falha.

**Checkout pendente que o gateway já apagou.** Se o delete de um checkout pendente passou no gateway e o commit local falhou, o pendente continua aqui com a URL de um checkout que o gateway já apagou. Os sintomas, se o gateway recusar o delete de um checkout já apagado:

- pedir **outro** plano, outro ciclo ou outra finalidade responde 503 a cada tentativa, e o log mostra a falha no `subscriptions/checkouts/delete`;
- pedir o **mesmo** plano, ciclo e finalidade não dá erro: o checkout devolve o pendente sem tentar apagá-lo, com a URL que o gateway já apagou, e o `pending_checkout` do `GET /billing/subscription` mostra essa mesma URL. O owner chega a uma página de pagamento que não existe mais.

Confira no painel que o `bill_` do pendente não está mais na lista de checkouts e, só então, marque a linha dele em `billing_checkouts` como `status = 'discarded'`, com `discarded_at` preenchido. Não há comando para isso. Esse caminho não foi reproduzido: ele depende do que o gateway responde nesse caso.

**Os alertas.** Cada alerta sai como `error` no log e e-mail para `OPERATOR_ALERT_EMAIL`, com o tipo no título ([documento 15](arquitetura/15-observabilidade.md), "O alerta ao operador"). Os que pedem ação:

- **assinatura inesperada, pagamento sem clínica, renovação de assinatura cancelada ou substituída, cobrança avulsa não aplicada:** a assinatura indevida já foi cancelada no gateway quando cabia; confira no painel e reembolse lá;
- **pagamento recusado (valor, produto ou cliente divergente):** nada foi ativado nem estendido; confira no painel. Renovação recusada que foi cobrada deixa a clínica entrar na régua de atraso no fim do período. Não há comando que estenda o período de uma assinatura paga (o `billing:grant` a recusa): reembolse a cobrança, ou estenda o `current_period_end` no banco;
- **reembolso ou contestação no gateway:** registre com `billing:refund` ou `billing:chargeback`;
- **assinatura divergente:** compare cliente, valor e estado no painel; a cancelada aqui e ativa lá precisa ser cancelada no painel. Quando a origem é uma falha de cobrança que o gateway não confirmou, nada foi registrado nem avisado à clínica: confira se a falha existiu;
- **troca de plano não registrada no gateway, assinatura substituída não cancelada:** a reconciliação tenta de novo a troca; o cancelamento da substituída é no painel;
- **webhook não configurado ou recusado em sequência:** confira a `ABACATEPAY_WEBHOOK_SECRET` contra o segredo cadastrado no painel;
- **aviso por e-mail sem destinatário ou abandonado:** confira os usuários ativos da clínica, os endereços devolvidos e a configuração de e-mail.

---

## 12. Verificação de saúde

`GET /api/health` fica fora do `/v1` e não exige login. Ele sonda três dependências a cada chamada, sem cache:

| Chave em `services` | O que a sonda faz | Fora do ar |
|---|---|---|
| `database` | abre uma conexão nova com o Postgres | `503` |
| `redis` | `PING` na conexão da fila (`queue`), com `timeout` e `read_timeout` de 1,5 s | `503` |
| `storage` | `exists` numa chave sentinela do disco `clinical`, sem gravar objeto, com timeout de 1,5 s | `200`, com `status: "degraded"` |

O `status` do corpo é `ok` (tudo de pé), `degraded` (só o storage fora, `200`) ou `unavailable` (banco ou Redis fora, `503`). Cada serviço vem como `ok` ou `error`. A resposta não traz host, bucket nem mensagem de exceção.

```json
{
  "status": "ok",
  "timestamp": "2026-10-15T08:00:00-03:00",
  "services": { "database": "ok", "redis": "ok", "storage": "ok" },
  "queue": { "worker": "ok", "workers_alive": 1, "last_heartbeat_at": "2026-10-15T08:00:00-03:00" },
  "oauth_cleanup": { "consecutive_failures": 0, "failing_since": null }
}
```

`queue` e `oauth_cleanup` são informativos e não mudam o código de resposta: worker parado não pode derrubar a publicação de uma API que responde bem. `queue.worker` é `ok`, `stale` ou `unknown` ([documento 9](arquitetura/09-fila-e-worker.md), decisão 3); `oauth_cleanup` conta as falhas seguidas da faxina dos tokens ([documento 3](arquitetura/03-autenticacao-passport.md)).

**Um Postgres que aceita a conexão e não responde prende a sonda.** O `pdo_pgsql` 8.4 com a libpq 18 ignora o `PDO::ATTR_TIMEOUT` e o `connect_timeout`, então só o banco parado falha rápido (0,1 s). O teto vem de fora: o php-fpm encerra a requisição em 30 s (`request_terminate_timeout`, `docker/prod/php-fpm.conf`), o nginx desiste em 45 s (`fastcgi_read_timeout`, `docker/nginx/snippets/laravel-fastcgi.conf`) e a espera do `deploy.sh` corta cada tentativa em 5 s (`curl --max-time 5`).

### Onde consultar

| Ambiente | Comando | Observação |
|---|---|---|
| Desenvolvimento | `curl -i http://localhost/api/health` | a porta é a do `APP_PORT` |
| VPS, pela rede interna | `docker compose -f docker-compose.prod.yml exec -T nginx curl -sS http://127.0.0.1:8080/api/health` | é o caminho que o `deploy.sh` usa para decidir o rollback; sem limite de taxa |
| Público | `curl -i https://api.luxclin.app.br/api/health` | para o monitor de uptime |

**O health público** responde só `GET` e `HEAD` em `/api/health` exato, com ou sem query string. A conferência é sobre a URI crua (`$request_uri`), porque o nginx normaliza `/api//health` e `/api/%2e/health` antes de escolher a `location`, e o Laravel receberia o caminho sem normalizar: essas variantes, outro método, `/api/v1/...` e qualquer outro caminho do host da API respondem `404`. O teto é de 2 requisições por segundo por IP, com rajada de 5, e o excedente recebe `429`. É para um monitor que consulta a cada minuto ou mais, que lê `503` como fora do ar.

**O que o corpo público expõe**, por decisão de 15/10/2026 de mantê-lo igual ao interno: quantos workers estão vivos (`queue.workers_alive`), a hora do último heartbeat (`queue.last_heartbeat_at`) e as falhas seguidas da faxina do OAuth (`oauth_cleanup`). Nenhum dado de clínica, host ou mensagem de erro.

### Verificação do fluxo de autenticação

O health check não exercita o Passport. Em desenvolvimento, para confirmar que o passo 7 funcionou:

```bash
curl -s -X POST http://localhost/api/v1/auth/login \
  -H 'Content-Type: application/json' \
  -d '{"email":"admin@luxclin.app.br","password":"password"}'
```

Deve retornar `{"data": {...}}` com `access_token` e `refresh_token`. Erro aqui, com o health check em `ok`, aponta para o client de Password Grant: confira o `PassportSeeder` e as chaves RSA. Em produção a API não é pública: a prova é entrar pelo `https://web.luxclin.app.br` com o owner provisionado (seção 14.9).

### Checklist final

Desenvolvimento:

- [ ] `docker compose ps` mostra `laravel.test`, `pgsql`, `redis`, `worker` e `mailpit` de pé
- [ ] `GET /api/health` responde 200 com `database`, `redis` e `storage` em `ok`
- [ ] `POST /api/v1/auth/login` devolve tokens
- [ ] `sail artisan migrate:status` não lista migration pendente
- [ ] Mailpit acessível em `http://localhost:8025`
- [ ] `queue:heartbeat-check` responde que o worker está vivo

Produção (cada item com o comando da seção 14.9, passo 12):

- [ ] health interno e público em `200` com os três serviços em `ok`
- [ ] login pelo `web.luxclin.app.br`
- [ ] `queue:heartbeat-check` responde que o worker está vivo
- [ ] `/etc/cron.d/luxclin` com o scheduler, a renovação e a limpeza, e `schedule:list` mostrando as sete rotinas (seção 11)
- [ ] `ABACATEPAY_*`, `MAIL_LEGAL_LINE` e `OPERATOR_ALERT_EMAIL` preenchidas, `BillingPriceSeeder` e `billing:catalog-sync` rodados, os dez preços ativos com produto no gateway (consulta da seção 14.4) e o webhook cadastrado (seção 10)

---

## 13. Comandos de manutenção

Desenvolvimento. Os da VPS estão na seção 14.10.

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

## 14. Produção na VPS

A produção é uma VPS só (Ubuntu 24.04, Hostinger KVM 2) com a pilha do [`docker-compose.prod.yml`](../docker-compose.prod.yml). Um merge na `main` de qualquer um dos três repositórios (backend, frontend e ML) publica a versão nova pelo GitHub Actions, com rollback automático quando o health não responde. A VPS nunca faz build e ninguém publica por SSH à mão: o único passo manual é o bootstrap, que também é um script versionado.

O diagrama da topologia está em [`arquitetura/11-c4-container.md`](arquitetura/11-c4-container.md#topologia-de-produção).

### 14.1 A pilha

| Serviço | Imagem | Porta | Memória | Observação |
|---|---|---|---|---|
| `nginx` | `nginx:1.28.0-alpine` | `80` e `443` publicadas; `8080` não publicada, alcançável só de dentro da pilha (`internal` e `backend`); `8001` só aceita a `backend` | 128M | único serviço com `ports` e o único nas duas redes, com `10.74.0.10` fixo na `backend` |
| `app` | `ghcr.io/gabrielkaring/luxclin-backend:${BACKEND_TAG}` | `9000` (php-fpm), só para o nginx | 512M | `env_file: .env`; `ML_SERVICE_URL=http://nginx:8001` no `environment` |
| `worker` | a mesma do `app` | — | 192M | `queue:work redis`; `stop_grace_period: 70s`; `ML_SERVICE_URL=http://nginx:8001` no `environment` |
| `reverb` | a mesma do `app` | `8080` (WebSocket), só na rede `backend` | 128M | `reverb:start`; o navegador chega pelo nginx (seção 14.5) |
| `pgsql` | `postgres:17.7-trixie` | — | 512M | `docker/postgres/postgresql.conf`; `shm_size: 128m` |
| `redis` | `redis:7.4.11-alpine` | — | 128M | `maxmemory 96mb`, `noeviction`, AOF, `requirepass` |
| `web` | `ghcr.io/gabrielkaring/luxclin-frontend:${FRONTEND_TAG}` | `3000` | 512M | `env_file: web.env` |
| `ml` | `ghcr.io/gabrielkaring/luxclin-ml-service:${ML_TAG}` | `8001` | 384M | `env_file: ml.env` |
| `certbot` | `certbot/certbot:v4.0.0` | — | — | perfil `certbot`: só roda sob demanda |

- **Rede `internal`, a borda:** `10.73.0.0/24`, com `nginx`, `web` e `ml`. Os containers ficam só no `ip_range` `10.73.0.128/25` e o gateway `10.73.0.1` fica de fora dele (é por ele que entra o cliente que o docker-proxy encaminha). Ver `TRUSTED_PROXIES` na seção 14.6.
- **Rede `backend`:** `10.74.0.0/24`, com `nginx`, `app`, `worker`, `reverb`, `pgsql` e `redis`. Os containers recebem endereço no `ip_range` `10.74.0.128/25`, e o `nginx` tem o `10.74.0.10` fixo, fora dessa faixa, que nenhum outro container recebe. Nada da borda alcança o php-fpm, o Postgres ou o Redis: o `web` e o `ml` só chegam à aplicação pelo listener 8080 do nginx, e o `app` e o `worker` só chegam ao `ml` pelo listener 8001 dele. Por isso o `ML_SERVICE_URL` do `app` e do `worker` é fixado no `environment` do compose, que vence o `.env`.
- **php-fpm só para o nginx:** o pool (`docker/prod/php-fpm.conf`, dentro da imagem) tem `listen.allowed_clients = 10.74.0.10` e recusa FastCGI de qualquer outro endereço. O `clear_env = no` continua: as variáveis do container precisam chegar ao PHP, e listá-las uma a uma no pool seria frágil; quem fecha a injeção de parâmetro FastCGI vinda de outro container é o `allowed_clients`, não o `clear_env`.
- **Volumes:** `pgsql-data`, `redis-data`, `letsencrypt` e `certbot-webroot`. Nada mais guarda estado: as fotos clínicas ficam no R2.
- **Log:** driver `json-file`, 3 arquivos de 10 MB por serviço.
- **O Compose interpola o arquivo inteiro** com `${BACKEND_TAG:?}`, `${FRONTEND_TAG:?}` e `${ML_TAG:?}`: sem as três no `.env`, nenhum comando passa, de nenhum serviço.

**O diretório da pilha** (`DEPLOY_PATH`, padrão `/opt/luxclin`, do usuário de deploy, modo 750):

| Arquivo | De onde vem |
|---|---|
| `docker-compose.prod.yml`, `deploy/`, `docker/{nginx,postgres,certbot,scheduler}/` | copiados pelo pipeline do backend a cada publicação (o bootstrap faz a primeira cópia) |
| `.env` | o secret `BACKEND_ENV`, mais as `*_TAG` e o `SENTRY_RELEASE`, que só a publicação grava. É também o arquivo de interpolação do Compose |
| `web.env`, `ml.env` | os secrets `WEB_ENV` e `ML_ENV` |
| `*.prev` | a config publicada, enquanto uma publicação está em andamento (seção 14.4) |
| `deploy.log` | o histórico dos scripts; rotação semanal, 12 arquivos (`/etc/logrotate.d/luxclin`) |
| `.deploy.lock` | o lock que serializa publicação, backup, restore, limpeza e recriação |
| `.compose-topology.sha256` | o carimbo do `docker-compose.prod.yml` com que a pilha inteira subiu, gravado pelo `deploy.sh` do backend (seção 14.4, passo 4); apagá-lo faz a próxima publicação do backend subir a pilha inteira |
| `.nginx-config.sha256` | o carimbo da config com que o nginx no ar foi criado, gravado pelo `deploy.sh` do backend e pelo `recreate.sh nginx` (seção 14.4, passo 7); apagá-lo faz a próxima publicação do backend recriar o nginx |
| `backup.age-recipients` | as chaves públicas do backup, quando ele está ligado |

> **Na VPS, todo comando roda como o usuário de deploy, de dentro do `DEPLOY_PATH`, com `-f docker-compose.prod.yml`.** Os scripts de `deploy/` acertam o diretório e o `COMPOSE_FILE` sozinhos, mas também precisam rodar como o usuário de deploy (`sudo -u deploy /opt/luxclin/deploy/<script>`): como root, o `restore.sh` lê o `rclone.conf` errado e qualquer script pode criar o `deploy.log` como root, o que derruba as publicações seguintes.

### 14.2 A imagem do backend

[`docker/prod/Dockerfile`](../docker/prod/Dockerfile), construída só no CI:

- PHP 8.4 FPM (`php:8.4.27-fpm-trixie`, fixado por digest), com `gd`, `pcntl`, `pdo_pgsql` e `redis`, e o `postgresql-client-17`, porque o primeiro `migrate` em banco vazio carrega o `database/schema/pgsql-schema.sql` pelo `psql`. Sem Xdebug nem pcov; opcache ligado, `expose_php = Off`, `upload_max_filesize` e `post_max_size` em 64M, e `session.upload_progress.enabled = Off` (mitigação da CVE-2026-115560; a API não usa a sessão nativa do PHP). A raiz é achatada numa camada, e os rótulos `org.opencontainers.image.base.name` e `base.digest` refazem a ligação com a imagem oficial.
- Vendor sem dependências de desenvolvimento, autoload `--classmap-authoritative`, usuário `www-data`. O `.dockerignore` deixa fora testes, docs, `deploy/`, o resto de `docker/`, as factories, o Scribe e os seeders de dados de teste (`DatabaseSeeder`, `TestUsersSeeder`, `DemoAgendaSeeder`, `ProcedureProfessionalSeeder`). Ficam o `PassportSeeder`, o `RolesAndPermissionsSeeder` e o `BillingPriceSeeder`, e `db:seed` sem `--class` falha de propósito.
- O AWS SDK sai da instalação só com o S3 (`removeUnusedServices` no `composer.json`). Vale também em desenvolvimento: usar outro serviço da AWS exige incluí-lo na lista e reinstalar o pacote.
- O `tinker` precisa de `-e HOME=/tmp`, porque o HOME do `www-data` não é gravável: `docker compose -f docker-compose.prod.yml exec -e HOME=/tmp app php artisan tinker`.

**Uma imagem, quatro papéis** ([`docker/prod/entrypoint.sh`](../docker/prod/entrypoint.sh)). Na subida, o entrypoint recusa subir com `APP_ENV` diferente de `production` (sai com erro antes de qualquer comando, e o papel não chega a rodar), roda `config:cache`, `deploy:check-config`, `route:cache` e `view:cache` (o `.env` só existe em runtime) e então executa o papel: `app` (php-fpm), `worker` (`queue:work redis --tries=3 --backoff=30,120 --timeout=60 --sleep=3 --max-jobs=500 --max-time=3600 --memory=128`), `reverb` (`reverb:start --host=0.0.0.0 --port=8080`) ou `migrate` (`migrate --force`). Qualquer outro argumento é executado como comando, e é assim que se rodam os seeders num container efêmero.

**A trava de produção** (`php artisan deploy:check-config`, `app/Services/Deploy/ProductionConfigService.php`). Com `APP_ENV=production`, o container recusa subir se: `APP_KEY` vazia; `APP_DEBUG` verdadeiro; o disco clínico não for `s3`; `DB_CONNECTION` diferente de `pgsql`; `QUEUE_CONNECTION` diferente de `redis`; `MAIL_MAILER` diferente de `resend`; `TRUSTED_PROXIES` com `*`; `TRIAL_FINGERPRINT_KEY` vazia ou igual à `APP_KEY`; `PASSPORT_PRIVATE_KEY` ou `PASSPORT_PUBLIC_KEY` vazia; `REVERB_APP_KEY` ou `REVERB_APP_SECRET` vazia com `BROADCAST_CONNECTION=reverb`; `ABACATEPAY_DEV_MODE` resolvida como verdadeira (o gateway em Dev Mode); `BILLING_ENFORCE_MODULES` resolvida como falsa (todos os módulos pagos liberados para todas as clínicas). A mensagem nomeia a chave, nunca o valor. A trava só confere com `APP_ENV=production`; quem impede a imagem de subir com outro valor, e assim desligar a trava, é o entrypoint.

### 14.3 O pipeline

O [`.github/workflows/deploy.yml`](../.github/workflows/deploy.yml) roda quando o `CI — Backend` termina verde num push da `main` (`workflow_run`). Merge que só muda arquivo `.md` não roda o CI (`paths-ignore: ['**/*.md']` no `ci.yml`) e, portanto, não publica. Um deploy por vez (`concurrency: deploy-production`, sem cancelar o que está rodando), no environment `production`, com 30 minutos de teto, no runner da variável `DEPLOY_RUNS_ON` (vazia, `ubuntu-latest`).

Passos, na ordem:

1. **Guarda da ponta.** Publica o SHA se ele é a ponta da `main`, ou um ancestral dela quando, entre os dois, só mudou o que o `paths-ignore` do `ci.yml` da ponta ignora. Se veio código depois, o job encerra verde sem tocar na VPS: a publicação fica com o commit mais novo. É o que protege contra CIs que terminam fora de ordem e contra o Re-run de um commit velho. Quando o SHA não é a ponta, `paths:` no push do `ci.yml`, `paths-ignore` que não é lista, erro do git ou runner sem o PyYAML (`python3-yaml`) deixam o job vermelho. Quando é a ponta, a guarda termina antes de ler o `ci.yml`, e um runner sem PyYAML publica normalmente: a falta só aparece no primeiro deploy fora de ordem.
2. **Build e push** para o GHCR com o `GITHUB_TOKEN`: `linux/amd64`, tag igual ao SHA, `provenance: mode=max`, rótulos `org.opencontainers.image.source` e `revision`, cache `type=gha` no escopo `backend-prod`. Cada versão do backend ocupa cerca de 415 MB.
3. **SSH**, com tudo no `RUNNER_TEMP` (o `~/.ssh` de um runner self-hosted não é tocado), `StrictHostKeyChecking yes` contra a variável `DEPLOY_KNOWN_HOSTS`.
4. **Cópia da pilha:** `docker-compose.prod.yml`, `deploy/` e `docker/{nginx,postgres,certbot,scheduler}` vão num tar para `$DEPLOY_PATH/.incoming-<run>-<tentativa>` e só entram no lugar sob o lock das publicações (`flock -w 900`). A cópia **não apaga** da VPS arquivo removido do repositório. Por isso o template do nginx é montado por arquivo, e não pela pasta: um template novo exige também a linha de montagem no compose. Os snippets (`docker/nginx/snippets/`) são montados pela pasta inteira: um snippet novo não precisa de linha no compose, e um snippet removido do repositório continua na VPS (inofensivo enquanto nenhum template o incluir; para tirá-lo, apague-o à mão no `DEPLOY_PATH`).
5. **`.env`:** `deploy/write-env.sh .env`, com o `BACKEND_ENV` pela entrada padrão.
6. **Publicação:** `deploy/deploy.sh backend <sha> --registry-user <ator>`, com o `GITHUB_TOKEN` pela entrada padrão (seção 14.4). O passo também roda o `billing:catalog-sync` e o `failed-jobs:scrub-pii`, rematerializa a feature store que ficou noutra `feature_version` e, quando a config do nginx mudou, recria o nginx: depois do job não há comando à mão na VPS. Os avisos do sync, do filtro do `failed_jobs` e da rematerialização que falharam e o erro do nginx que não foi recriado aparecem no resumo do job.
7. **Limpeza do GHCR**, só depois de publicar (seção 14.3.1).
8. **Remoção da chave**, sempre.

O frontend e o ML têm o mesmo pipeline, com `deploy.sh web` e `deploy.sh ml` e os secrets `WEB_ENV` e `ML_ENV`. A `API_URL` é obrigatória no `WEB_ENV` (`API_URL=http://nginx:8080`): sem ela o Next de produção recusa subir, o health do `web` reprova e a publicação volta atrás. A linha `SENTRY_DSN=<DSN do projeto luxclin-frontend>` é opcional no `WEB_ENV`: sem ela, o servidor do front sobe sem Sentry.

#### 14.3.1 Limpeza do GHCR

Cada publicação deixa no GHCR um índice com a tag do SHA e, sem tag, a imagem e a atestação de provenance que ele referencia. O passo mantém os `KEEP: 10` índices mais novos com tudo o que eles referenciam (lido do registry com `docker buildx imagetools inspect --raw`) e apaga o resto, inclusive órfão sem tag. O SHA recém-publicado fica sempre, e é para ele que o rollback automático da publicação seguinte volta; as outras nove são para voltar à mão a uma versão mais velha. No pior caso, cerca de 4 GB no backend.

- **Falha fechada:** listagem ou `inspect` recusados, ou o SHA publicado fora dos 10 mais novos, deixam o passo vermelho sem apagar nada. Como ele vem depois da publicação, **vermelho aqui não é deploy ruim**: a versão nova já está no ar. O vermelho também aparece quando a listagem do GHCR, que roda minutos depois do push, ainda não traz a versão recém-publicada e o SHA não é encontrado: também não é deploy ruim, e a próxima publicação limpa.
- **`GITHUB_TOKEN` nos endpoints de pacote:** a documentação do GitHub diz que esses endpoints não aceitam o token de instalação, mas no backend o passo passou em todas as publicações desde 19/10/2026 (seção 14.12). Se a listagem ou o `DELETE` derem `403`, libere o repositório com papel **Admin** em Package settings → Manage Actions access, no pacote `luxclin-backend` (e no do front e do ML).
- **Dependências do runner:** `gh`, `python3` e `docker buildx` neste passo, e o PyYAML (`python3-yaml`) na guarda da ponta (passo 1), que lê o `ci.yml` com `import yaml`. Os quatro vêm no `ubuntu-latest`; num runner self-hosted, os quatro precisam estar instalados. Sem o PyYAML, a guarda só fica vermelha (e nada é publicado) quando o SHA não é a ponta da `main`.

#### 14.3.2 Secrets e variáveis

Nos três repositórios, no environment `production` ou no repositório:

| Nome | Tipo | Conteúdo |
|---|---|---|
| `BACKEND_ENV` / `WEB_ENV` / `ML_ENV` | secret | o arquivo inteiro do serviço; o do backend segue o [`.env.production.example`](../.env.production.example) |
| `DEPLOY_SSH_KEY` | secret | a chave privada do par cuja pública está em `DEPLOY_PUBKEY` do bootstrap |
| `DEPLOY_HOST` | variável | IP ou nome da VPS |
| `DEPLOY_USER` | variável | o usuário de deploy (`deploy`) |
| `DEPLOY_PATH` | variável | o diretório da pilha (`/opt/luxclin`) |
| `DEPLOY_KNOWN_HOSTS` | variável | a linha do `ssh-keyscan` da VPS, conferida uma vez contra a impressão digital que o provedor mostra |
| `DEPLOY_PORT` | variável, opcional | padrão 22 |
| `DEPLOY_RUNS_ON` | variável, opcional | label do runner; vazia, `ubuntu-latest` |

O `GITHUB_TOKEN` é o do próprio job (`packages: write`): não há token pessoal no pipeline.

### 14.4 A publicação: `deploy/deploy.sh`

```bash
deploy/deploy.sh <backend|web|ml> <tag> [--registry-user <usuário>]
```

1. Pega o lock e anota a tag anterior (a do `.env`).
2. `pull` da imagem nova. Com `--registry-user`, o token chega pela entrada padrão e vale só para esse pull, num `DOCKER_CONFIG` descartável: a credencial de pull permanente da VPS (`~deploy/.docker`, gravada pelo bootstrap) continua lá para o rollback e para o que roda à mão.
3. Só no backend: `migrate --force` num container efêmero da imagem nova e, se ele passou, `billing:catalog-sync` em outro, da mesma imagem. O sync roda antes de recriar os serviços de propósito: o rollback não desfaz a migration, e um catálogo novo precisa de produto no gateway mesmo que esta imagem reprove no health. Se ele falhar, o deploy segue e a saída não muda: o `deploy.log` ganha um `AVISO` e o job, uma anotação `::warning` "Catálogo de preços". Em seguida, ainda na imagem nova, `failed-jobs:scrub-pii`: ele aplica à coluna `exception` das linhas já gravadas no `failed_jobs` o mesmo filtro de dado pessoal que o registro de job falho aplica ([documento 07](arquitetura/07-lgpd-privacidade.md), "Jobs que falham"), atualiza só a linha cujo texto muda, não apaga nenhuma e não toca no `payload`. O que o registro de job falho grava já sai no formato que o comando produz, então depois da primeira publicação com o filtro as seguintes atualizam 0 linhas. Se ele falhar, o deploy também segue com a saída inalterada: o `deploy.log` ganha um `AVISO` e o job, uma anotação `::warning` "failed_jobs". Para rodar à mão (o `--dry-run` só conta, sem gravar), como o usuário de deploy no `DEPLOY_PATH`:

    ```bash
    docker compose -f docker-compose.prod.yml exec app php artisan failed-jobs:scrub-pii --dry-run
    docker compose -f docker-compose.prod.yml exec app php artisan failed-jobs:scrub-pii
    ```
4. Grava a tag no `.env` (no backend, também o `SENTRY_RELEASE` igual ao SHA) e recria o serviço com `up -d --no-deps`. O backend recria `app`, `worker` e `reverb` juntos, para nenhum worker sobreviver com o código anterior; recriar o `reverb` derruba as conexões de WebSocket abertas, e o cliente reconecta. Nenhum outro container é recriado neste passo (o nginx, só no passo 7), e a aplicação não entra em `artisan down`.

    **Quando o compose muda.** No backend, se o `docker-compose.prod.yml` é diferente do carimbo `$DEPLOY_PATH/.compose-topology.sha256` (ou o carimbo não existe), o passo troca a recriação dos três por um `up -d --wait --force-recreate` da pilha inteira, uma vez: é assim que entram rede, endereço fixo, variável de `environment` e serviço novos sem passo à mão na VPS. Todos os containers são recriados, inclusive `nginx`, `pgsql` e `redis`; a recriação é forçada para que o nginx leia o template atual mesmo quando a definição dele no compose não mudou, e por isso o passo 7 não o recria de novo (antes disso, e antes do `migrate` do passo 3, o mesmo `nginx -t` sem rede do passo 7 confere a config uma vez: reprovado, a publicação desiste com a saída 9, sem recriar nada, sem migrar e sem trocar tag, config ou carimbos, e o nginx antigo segue no ar). O `--wait` espera cada serviço ficar de pé antes do health, **inclusive `web` e `ml`**: um deles em crash-loop reprova a publicação do backend que muda o compose e leva ao rollback, mesmo com a API sã. Nessa publicação, o `migrate`, o `billing:catalog-sync` e o `failed-jobs:scrub-pii` do passo 3 rodam com o container efêmero também na rede `internal` (`deploy/topology-transition.compose.yml`): antes da subida, o `pgsql` e o `redis` ainda podem estar na topologia anterior, e na separação das redes estavam. Os carimbos, o hash do compose e o da config do nginx (`.nginx-config.sha256`), só são gravados depois do health verde (passo 5). Health reprovado leva a um rollback diferente do de sempre: com a tag anterior no `.env`, o `up -d --wait` sobe a pilha inteira de novo (sem `--no-deps` e sem lista de serviço), porque o nginx e o resto já estão na topologia nova e voltar só `app`, `worker` e `reverb` os deixaria sem caminho até a aplicação. A saída é 6 se o health responde, e o carimbo da topologia fica o anterior: a próxima publicação do backend recria a pilha inteira de novo. Falha ao gravar um carimbo só deixa um `AVISO` no `deploy.log`, e a próxima publicação refaz o passo correspondente. **Janela de indisponibilidade:** na publicação que muda o compose, a recriação de `nginx`, `pgsql` e `redis` derruba por alguns segundos a API, o `web`, os webhooks, o health público e as conexões de WebSocket, e as requisições desse intervalo falham. Foi o caso da publicação que separou as redes `internal` e `backend`.
5. Espera o health pela rede interna, até `DEPLOY_HEALTH_TIMEOUT` (60 s), tentando a cada `DEPLOY_HEALTH_INTERVAL` (3 s), com `--max-time 5` por tentativa. Passa com `2xx` ou `3xx`. O prazo precisa passar dos 10 s do resolver do nginx (`resolver 127.0.0.11 valid=10s`), que segura o endereço antigo do container por esse tempo.

| Serviço | Health |
|---|---|
| `backend` | `http://127.0.0.1:8080/api/health`, de dentro do nginx |
| `web` | `https://$APP_DOMAIN/` pelo próprio nginx (`--resolve` para 127.0.0.1); o `/` responde `307` para o login |
| `ml` | `http://ml:8001/health`, de dentro do nginx |

6. Só no backend, depois de publicado: `ml:build-features --stale-only` num container efêmero da tag nova. Ele materializa o dia anterior só nas clínicas cuja data vigente da feature store foi gravada numa `feature_version` diferente da do código publicado; as outras saem como `pulada`, e numa publicação sem virada de versão nada é materializado ([documento 16](arquitetura/16-feature-store-ml.md), "O job"). Roda depois do health de propósito: com rollback, a tag anterior ficaria no ar servindo a versão nova. Se o comando sair com erro, o deploy segue e a saída não muda, sem rollback: o `deploy.log` ganha um `AVISO` e o job, uma anotação `::warning` "Feature store". O erro tem dois casos, e a saída do comando no job diz qual foi. Se ele parou antes de gravar uma clínica, o ML recusa as sequências dela, que ficou na versão anterior, e o próximo procedimento responde `503` até a materialização passar; o job das 03:10 grava a versão nova de qualquer jeito. Se ele acusou completude abaixo do mínimo (`Completude abaixo de …`), a clínica já foi gravada na versão atual e o ML lê as sequências dela: o aviso é o mesmo canário de regressão do job das 03:10 ([documento 16](arquitetura/16-feature-store-ml.md), "Completude: o que ela mede de verdade"). Para rodar à mão, como o usuário de deploy no `DEPLOY_PATH`:

    ```bash
    docker compose -f docker-compose.prod.yml exec app php artisan ml:build-features --stale-only
    ```

    A etapa roda com o lock das publicações seguro e dentro dos 30 minutos do job (seção 14.3). Hoje a produção tem volume mínimo; o tempo de referência é de 26 s numa clínica de 20 mil clientes, medido com a contagem `v2` das sequências e não refeito com a `v3`, que troca a consulta das transições ([documento 16](arquitetura/16-feature-store-ml.md), "Volume e memória"). Ele cresce com o número de clínicas a refazer.
7. Só no backend, depois da etapa anterior: se a config do nginx mudou desde a última recriação, recria o nginx (seção 14.5). A config é o template, os arquivos de `docker/nginx/snippets/` e os valores de `APP_DOMAIN` e `API_DOMAIN` do `.env`, que o Compose passa ao container na criação; o hash dela fica no carimbo `$DEPLOY_PATH/.nginx-config.sha256`, gravado só quando o nginx recriado fica de pé. Sem carimbo, como na primeira publicação depois do bootstrap, o nginx é recriado uma vez. A recriação é a do `recreate.sh` (seção 14.10): `nginx -t` num container à parte, sem rede (`deploy/nginx-check.compose.yml`, porque com as redes do serviço ele pediria o `10.74.0.10` que o nginx no ar ocupa, e o Docker recusa com `Address already in use`), e, se passar, `up -d --no-deps --force-recreate --wait nginx`. Config igual à do carimbo, o nginx não é tocado. Recriar o nginx corta por alguns segundos todos os hosts (o `web`, a API, os webhooks e o health público) e derruba as conexões de WebSocket, que o cliente reabre; isso acontece dentro do pipeline, só na publicação em que a config do nginx mudou.

**Rollback de tag e de config juntos.** O `write-env.sh` deixa a config que estava publicada em `<arquivo>.prev` (`.env`, `web.env` ou `ml.env`). Publicou, o `.prev` é apagado. Não publicou, o arquivo volta ao `.prev`, a tag volta à anterior e o serviço é recriado: um secret que quebra o serviço é revertido mesmo com a tag igual à publicada. Sem tag anterior, volta só a config. No primeiro deploy a tag anterior é a `nao-publicada` do bootstrap, que não existe no registry: se esse deploy reprovar, o rollback não tem para onde ir e a saída é 7.

| Saída | Significa |
|---|---|
| 0 | publicado |
| 1 | erro inesperado (`set -e`): o estado pode ter ficado no meio; leia o `deploy.log` |
| 2 | uso: serviço, tag ou argumento inválido, token vazio com `--registry-user` ou `DEPLOY_HEALTH_TIMEOUT` de 10 s ou menos |
| 3 | outra operação segurou o lock por mais de `DEPLOY_LOCK_TIMEOUT` (900 s) |
| 4 | login ou pull recusado; tag e config continuam as publicadas |
| 5 | migration falhou (só backend); containers, tag e config continuam os publicados |
| 6 | health reprovou e o rollback respondeu: tag e config de volta às publicadas |
| 7 | health reprovou e não havia para onde voltar, ou o rollback também reprovou |
| 8 | publicado, mas o nginx não foi recriado: `nginx -t` reprovou (o nginx no ar não foi tocado) ou o nginx recriado não ficou de pé; ou o nginx foi recriado e está de pé, mas o carimbo não foi gravado. A tag e a config novas ficam no ar, sem rollback, e, sem carimbo, a próxima publicação do backend recria o nginx de novo. O job mostra a anotação `::error` "nginx" com o caso; o motivo está no `deploy.log` |
| 9 | só na publicação do backend que muda o compose: `nginx -t` reprovado antes de recriar a pilha. Nada foi recriado nem migrado; tag, config e carimbos continuam os publicados, e o nginx antigo segue no ar. Corrigido o template, a próxima publicação tenta de novo |

Qualquer saída diferente de 0 deixa o job vermelho. Nenhum caminho sem publicação (saídas 2 a 7 e 9) e nenhum deploy do `web` ou do `ml` toca no nginx nem roda o `ml:build-features --stale-only`. O `billing:catalog-sync` e o `failed-jobs:scrub-pii` rodam só no deploy do backend, nunca no do `web` ou do `ml`, e só depois de um `migrate` que passou: não rodam nas saídas 2 a 5 e 9, nem na 1 quando o erro vem antes deles, e rodam nas 6 e 7, porque vêm antes do health.

- **Migration é aditiva e não é desfeita no rollback.** A imagem anterior precisa rodar sobre o schema novo: coluna nova anulável ou com default, tabela nova. Remover ou renomear leva duas publicações, primeiro o código que para de usar, depois a migration que remove.
- **Fora da publicação que muda o compose, o `deploy.sh` não recria `pgsql` nem `redis`, e o `nginx` só pela config dele** (passo 7). Mudança na definição desses três serviços no compose (portas, montagens, imagem, redes) vale na publicação seguinte do backend, que sobe a pilha inteira (passo 4). Mudança no `postgresql.conf`, que não está no compose, fica fora dos dois carimbos e só vale depois do `deploy/recreate.sh` (seção 14.10).
- **Janela do `.env` não publicado.** Entre o `write-env.sh .env` do backend e o fim do `deploy.sh backend`, o `.env` já é o do secret novo. Um deploy do front ou do ML nessa janela interpola o Compose com ele; se o secret novo quebrar a interpolação, o deploy do outro serviço sai 4, e a culpa aparece no serviço errado. O `deploy.log` mostra o `write-env` do backend logo antes, e o próximo deploy do backend resolve.
- **Republicar o mesmo commit:** Actions → `Deploy — Backend` → Re-run all jobs. É também o caminho para aplicar um secret alterado (seção 14.8).
- **Publicação que troca o catálogo de preços** (a do Premium à venda, migration `2026_10_26_000001_publish_premium_and_anchor_prices`): o `migrate` do passo 3 desativa os preços anteriores e cria os novos sem produto no gateway, e o `billing:catalog-sync` do mesmo passo cria os produtos logo em seguida, antes de recriar os serviços. Entre os dois, o checkout e a troca de plano respondem 503 `SERVICE_UNAVAILABLE`, com `preço <external_id> sem produto no gateway` no log. O sync roda também quando o health reprova e o rollback acontece (saídas 6 e 7), porque o rollback devolve a tag e a config, mas não desfaz a migration. Com a imagem anterior no ar, a única diferença é que o Premium não aparece à venda.

    **Se o job mostrar o aviso "Catálogo de preços"** (o sync falhou, por conflito ou gateway indisponível; ver seção 8), o catálogo novo continua ativo e sem produto, com o 503 até um sync passar. Resolva a causa e rode o sync de novo; a consulta lista os preços ativos e serve de conferência depois de qualquer publicação que troque o catálogo. Como o usuário de deploy no `DEPLOY_PATH`:

    ```bash
    docker compose -f docker-compose.prod.yml exec app php artisan billing:catalog-sync
    docker compose -f docker-compose.prod.yml exec -e HOME=/tmp app php artisan tinker --execute 'foreach (DB::table("billing_prices")->where("active", true)->orderBy("external_id")->get() as $p) echo $p->external_id, " ", $p->amount_cents, " ", $p->gateway_product_id ?? "SEM PRODUTO", PHP_EOL;'
    ```

    São dez linhas, cada uma com o `prod_` do gateway e nenhuma com `SEM PRODUTO`. Linha sem produto é o conflito ou a indisponibilidade que o `billing:catalog-sync` imprimiu (seção 8). As assinaturas existentes seguem no preço que já tinham. Um checkout pendente aberto antes do deploy, num preço `-v1`, continua pagável no valor antigo pela URL do `pending_checkout`: ele só é trocado quando a clínica pede outro checkout, e isso é o esperado da troca de preço.
- **Publicação que troca a `feature_version`** (a `v3`, do ADR 0024 do serviço de ML): o ML na `age-band-sequence-0.3.0` só lê sequência `v3`, e o ML na `0.2.0` leria a `v3` em silêncio, reportando a versão antiga. Por isso, na `main`, o **ML vai antes do backend**, ou junto: com o ML novo e o backend velho, o próximo procedimento responde `503` até o deploy do backend, que rematerializa no passo 6; com o backend novo e o ML velho, a resposta sai com a identidade errada. Não há trava em código: o deploy é por repositório, e a ordem é a dos merges.
- **Voltar a uma versão mais velha:** o caminho normal é reverter o commit na `main`, que publica pelo pipeline. Em emergência, na VPS, como o usuário de deploy: `/opt/luxclin/deploy/deploy.sh backend <sha>` com um dos SHAs mantidos no GHCR, que usa a credencial de pull permanente. A imagem velha roda sobre o schema atual, e a `main` continua apontando para o commit novo: o próximo merge publica de novo o código da ponta.

### 14.5 nginx

O template é [`docker/nginx/templates/default.conf.template`](../docker/nginx/templates/default.conf.template), com `${APP_DOMAIN}` e `${API_DOMAIN}` preenchidos na subida pelo `envsubst` da imagem oficial. Os nomes vêm do `.env` (`web.luxclin.app.br` e `api.luxclin.app.br`, registros A para a VPS).

| Listener | Host | O que faz |
|---|---|---|
| `80` | qualquer outro | fecha a conexão (`444`) |
| `80` | `APP_DOMAIN`, `API_DOMAIN` | serve `/.well-known/acme-challenge/` do webroot do certbot; o resto vai com `301` para `https` |
| `443` | qualquer outro | recusa o handshake (`ssl_reject_handshake`) |
| `443` | `APP_DOMAIN` | proxy para `web:3000`, acrescentando o IP do cliente ao `X-Forwarded-For` |
| `443` | `API_DOMAIN` | só `POST /api/webhooks/*` e `GET`/`HEAD /api/health` chegam ao php-fpm, e só `/app/` chega ao `reverb` (WebSocket); todo o resto é `404` |
| `8080` | qualquer | só `/api/v1/` (o Next), `/api/internal/` (o serviço de ML) e `= /api/health` (o health do deploy) chegam ao php-fpm, sem limite de taxa; todo o resto, inclusive `/up`, `/oauth/*` e `/api/webhooks/*`, é `404`. A porta não é publicada |
| `8001` | qualquer | proxy para `ml:8001`, por onde `app` e `worker` chegam ao ML (`ML_SERVICE_URL=http://nginx:8001`). Só aceita a rede `backend` (`allow 10.74.0.0/24; deny all;`, `403` para o resto), e a porta não é publicada |

- **TLS:** um certificado só, com o nome do `APP_DOMAIN`, cobrindo os dois hosts. TLS 1.2 e 1.3, `ssl_session_tickets off`, HTTP/2. HSTS (`max-age=31536000; includeSubDomains`) só nos dois blocos com certificado, o do `APP_DOMAIN` e o da `API_DOMAIN`, com o mesmo valor. O nginx é a fonte única do cabeçalho: o middleware `SecurityHeaders` da aplicação não manda HSTS.
- **Os outros cabeçalhos de segurança do web ficam a cargo do Next:** CSP com nonce, `X-Frame-Options`, `X-Content-Type-Options` e `Referrer-Policy` são responsabilidade do frontend, e o bloco do `APP_DOMAIN` manda só o HSTS; o nginx não os repete, para que nada saia em dobro. O HSTS fica no nível do `server`, com `always` para valer também nas respostas de erro, e nenhuma `location` dos blocos com certificado declara `add_header`, que descartaria o herdado.
- **Webhooks fora do log com o segredo:** só no host da API, que é o endereço que se cadastra no provedor (`https://<API_DOMAIN>/api/webhooks/...`; um webhook cadastrado no `APP_DOMAIN` passaria pelo Next e iria ao log no formato padrão, com o segredo). As duas `location ^~ /api/webhooks/` (a do host da API e a do redirecionamento na porta 80) e o servidor padrão da porta 80 gravam o access log no formato `webhook`, com método e `$uri` no lugar de `$request`: a query, onde a AbacatePay manda o `webhookSecret`, não entra. O `error_log` não tem formato, e toda mensagem de erro de upstream traz a linha da requisição com a query; por isso essas locations só registram erro a partir de `crit` (`docker/nginx/snippets/webhook-logs.conf`). O preço é não ver no error log o motivo de um webhook que não chegou à aplicação; a falha continua visível pelo status (`502`, `504`) no access log, e o resto do nginx segue com o formato e o nível padrão.
- **Gerais:** `server_tokens off`, `client_max_body_size 64M` (10 fotos de 5 MB por requisição, casando com o PHP), `fastcgi_read_timeout 45s`, e `app`, `web`, `reverb`, `ml` e o php-fpm resolvidos pelo DNS do Docker a cada 10 s, o que deixa o nginx subir antes deles e acompanhar o IP novo de um container recriado.
- **Health público:** `limit_req` de 2 r/s por IP, rajada 5, `429` (seção 12).
- **WebSocket no host da API:** `location ^~ /app/` encaminha para `reverb:8080` com `proxy_http_version 1.1`, `Upgrade`/`Connection "upgrade"` e `proxy_read_timeout` de 120 s. É a única coisa do host da API que o navegador usa: a API HTTP continua só para o Next, pelo listener 8080, e a API HTTP do Reverb (`/apps/`, por onde app e worker publicam) não passa do nginx. O Reverb só aceita `Origin` no host do `APP_FRONTEND_URL`. O 8080 do `reverb` é a porta do container dele, não o listener interno do nginx. Ver [`arquitetura/20-tempo-real-websocket.md`](arquitetura/20-tempo-real-websocket.md).
- **O php-fpm não enxerga outro `.php`:** toda requisição vai para `/var/www/public/index.php` (`docker/nginx/snippets/laravel-fastcgi.conf`).
- **Conhecidos e aceitos:** `TRACE` responde `405`, não `404`. Uma requisição a um host que o nginx não serve, mas que caia num nome dele na porta 443, recusa o handshake e não chega a ter linha de requisição.
- **Mudou o template, um snippet ou um dos domínios:** a publicação do backend que trouxe a mudança recria o nginx sozinha (seção 14.4, passo 7). `nginx -t` reprovado ou nginx que não sobe deixam a aplicação publicada e o job vermelho com a saída 8; corrigido o template, a próxima publicação tenta de novo. Mudou só o `BACKEND_ENV` com um domínio novo: republique o backend (seção 14.8). Mudança na definição do `nginx` no compose entra pela publicação do backend que sobe a pilha inteira (seção 14.4, passo 4).

**Certificado.** O nginx não sobe sem o arquivo do certificado, e o webroot precisa do nginx: a primeira emissão é feita pelo bootstrap com o certbot em `--standalone`, na porta 80, antes de o nginx existir. Em seguida o bootstrap passa a renovação para o webroot (`certbot reconfigure`), que é o que a linha de [`docker/certbot/renew.cron`](../docker/certbot/renew.cron) usa às 04:17 UTC, recarregando o nginx depois. A falha de renovação aparece só no `journalctl -t luxclin-certbot`: o Let's Encrypt não avisa mais por e-mail.

### 14.6 IP do cliente e `TRUSTED_PROXIES`

Os tetos por IP das rotas sem sessão só contam por cliente nesta topologia, que é a da pilha:

```
Navegador → nginx (443) → Next (web:3000) → nginx (8080) → php-fpm (app:9000)
```

- **O nginx na frente do Next acrescenta o IP do cliente** com `proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;`. O Next lê o último hop da lista, o único que o navegador não controla, e repassa só ele à API.
- **O listener 8080 não é um segundo proxy HTTP.** Ele entrega a requisição ao php-fpm por FastCGI, com o `REMOTE_ADDR` igual ao endereço do container do Next e o `X-Forwarded-For` que o Next mandou, sem acrescentar nada.
- **`TRUSTED_PROXIES=10.73.0.128/25`**, o `ip_range` da rede `internal`. O Laravel só lê o `X-Forwarded-For` de conexão vinda de endereço dessa lista (`config/app.php`), e o `web` sempre recebe endereço nesse intervalo. Nunca `*` (a trava recusa) e nunca a `/24` inteira: o gateway `10.73.0.1` é por onde entra o cliente que o docker-proxy encaminha (IPv6, loopback), e confiar nele deixaria esse cliente escolher o próprio IP.
- **IPv6:** o DNS só tem registros A. Se um dia entrar um AAAA, todo cliente IPv6 chega ao nginx com o endereço do gateway e passa a dividir um balde só, nos tetos abaixo e no limite do health público.
- **Proxy que não envia o header vira balde único.** O Next 15.3.1 preenche o `x-forwarded-for` com o endereço da conexão quando o header não vem, então o último hop passa a ser o IP do proxy, igual para todos os clientes. Um segundo proxy em série na frente do nginx (um CDN, o proxy laranja da Cloudflare) faz o último hop ser o endereço dele: os registros ficam em DNS only.

Sem isso, estes tetos viram um balde único para a instalação inteira:

| Rota | Limiter | Teto por IP |
|---|---|---|
| `POST /api/v1/auth/login` | `login` | 60 por minuto |
| `POST /api/v1/auth/forgot-password` | `password-reset` | 5 por minuto |
| `POST /api/v1/onboarding/resend` | `onboarding-resend` | 5 por minuto |
| `POST /api/v1/portal/register` | `portal-register` | 30 por minuto e 60 por hora |
| `POST /api/v1/auth/register-clinic` | `clinic-registration` | 5 por minuto e 20 por hora |
| `POST /api/v1/auth/set-password`, `POST /api/v1/auth/reset-password` e `POST /api/v1/portal/register/confirm` | `credential-exchange` | piso de 30 por minuto e 200 por hora |

`POST /api/v1/onboarding/session` (`credential-exchange`, piso de 30 por minuto e 200 por hora) e `POST /api/v1/auth/refresh` (`token-refresh`, piso de 600 por minuto) saem do Next sem `X-Forwarded-For` por desenho, então o piso por IP deles já é balde da instalação inteira em qualquer topologia, o que foi aceito em 06/10/2026. O teto principal desses dois é pela chave do token. Os pisos são os padrões de `credential_throttle` em `config/auth.php`, ajustáveis por variável de ambiente. O teto `authenticated` conta por usuário e não depende de nada desta subseção, nem os tetos por conta das rotas autenticadas: `POST /api/v1/auth/change-password` (`password-change`, 5 por minuto e 10 por hora por usuário) e `POST /api/v1/users` com `POST /api/v1/professionals` (`InviteSendLimiter`, 50 convites por dia por clínica, somadas as duas rotas e contado só o cadastro que passou da validação).

Os webhooks (`POST /api/webhooks/resend`, `mail-webhook`, 60 por minuto, e `POST /api/webhooks/abacatepay`, `billing-webhook`, 120 por minuto) ficam fora dessa topologia: o provedor chama o host público da API, e o IP contado é o dele.

**A falha é silenciosa.** Nada quebra e o backend não loga nada: o teto só passa a valer para todos os clientes juntos. O único aviso é a linha `[client-ip]` no log do servidor Next. A parte do frontend está em `docs/arquitetura/02-bff-proxy-api.md`, no repositório `luxclin-frontend`, seção "IP do cliente: login e BFF".

### 14.7 Sentry e logs

- **Erros e logs:** `SENTRY_LARAVEL_DSN` vem no `BACKEND_ENV`. Com `LOG_STACK=json,sentry_logs`, cada evento sai como uma linha JSON no stderr do container (que o Docker guarda na rotação de 3 × 10 MB) e, a partir de `warning` (`SENTRY_LOG_LEVEL`), vai também para o Sentry, que é o destino com retenção de 30 dias ([documento 15](arquitetura/15-observabilidade.md)). `SENTRY_ENABLE_LOGS=true` anda junto do `sentry_logs` no stack; `SENTRY_TRACES_SAMPLE_RATE=0.2`; `SENTRY_ENVIRONMENT=production`.
- **Release:** o `deploy.sh` grava `SENTRY_RELEASE` igual ao SHA publicado, junto da `BACKEND_TAG`, e o devolve ao anterior no rollback. O secret não precisa trazê-lo.
- **Front e ML:** o Sentry de cada um entra pelo `WEB_ENV` e pelo `ML_ENV`.
- **Uptime e alertas:** o monitor de uptime bate no health público (`https://api.luxclin.app.br/api/health`, seção 12) a cada 5 minutos, e o alerta por e-mail cobre a queda, a taxa de erro acima de 5% e o p95 acima de 2 s. Os monitores, o alerta e o monitor de cron da `clinic:process-trials` (seção 11) estão no [documento 15](arquitetura/15-observabilidade.md), "O que está ligado no painel".
- **Ler o log na VPS:** `docker compose -f docker-compose.prod.yml logs --since 1h app worker nginx`.

### 14.8 Segredos e rotação

**Onde cada segredo mora:**

| Segredo | Onde |
|---|---|
| `.env` do backend, `web.env`, `ml.env` | secrets `BACKEND_ENV`, `WEB_ENV`, `ML_ENV`; na VPS, arquivos 600 do usuário de deploy |
| chave privada do SSH de deploy | secret `DEPLOY_SSH_KEY` nos três repositórios |
| token de pull do GHCR | arquivo do bootstrap (apagado depois); na VPS, `~deploy/.docker/config.json`, **sem criptografia** |
| token do bucket de backup | arquivo do bootstrap (apagado depois); na VPS, `~deploy/.config/rclone/rclone.conf` (600) |
| chave privada do backup (age) | fora da VPS, em dois lugares; nunca no repositório nem nos secrets |
| chave do operador | só com o operador |

**Gerar.** Segredo aleatório com `openssl rand -hex 32`, que não produz `$`. **Valor com `$` é interpolado pelo Compose** no `.env` e nos `env_file`: sem aspas ou entre aspas duplas, `abc$def` chega como `abc`; entre aspas simples, fica literal. A `APP_KEY` é `base64:` seguido de 32 bytes aleatórios (`echo "base64:$(openssl rand -base64 32)"`). As chaves do Passport são um par RSA de 4096 bits, cada uma numa linha só, entre aspas duplas, com `\n` no lugar das quebras:

```bash
openssl genrsa -out oauth-private.key 4096
openssl rsa -in oauth-private.key -pubout -out oauth-public.key
printf 'PASSPORT_PRIVATE_KEY="%s"\n' "$(awk '{ printf "%s\\n", $0 }' oauth-private.key)"
printf 'PASSPORT_PUBLIC_KEY="%s"\n' "$(awk '{ printf "%s\\n", $0 }' oauth-public.key)"
shred -u oauth-private.key oauth-public.key   # depois de colar no BACKEND_ENV
```

**Rotação.** Trocar um valor do secret só vale com uma publicação: Actions → o workflow de deploy do repositório → Re-run all jobs (ou o próximo merge). O `write-env.sh` grava o secret novo, o `deploy.sh` recria o serviço com ele e, se o health reprovar, volta à config anterior (saída 6).

| Segredo | Como trocar |
|---|---|
| `RESEND_API_KEY`, `RESEND_WEBHOOK_SECRET`, `ABACATEPAY_API_KEY`, `ABACATEPAY_WEBHOOK_SECRET`, `R2_ACCESS_KEY_ID`/`R2_SECRET_ACCESS_KEY`, `SENTRY_LARAVEL_DSN` | gerar o novo no provedor, trocar no secret, republicar, e só então revogar o antigo. O segredo de webhook muda junto no painel do provedor |
| `REVERB_APP_SECRET` | trocar no secret e republicar o backend. Entre a recriação do `reverb` e a do `app`, a entrada em canal pode falhar, e o cliente tenta de novo |
| `REVERB_APP_KEY` | é pública e o frontend recebe a mesma: trocar no `BACKEND_ENV` e na configuração do frontend e publicar os dois em seguida. Entre as duas publicações o WebSocket não conecta, e o aviso chega pela consulta da tela |
| `ML_SERVICE_TOKEN` | o `ml.env` aceita mais de um valor: pôr o novo ao lado do antigo no `ML_ENV` e publicar o ML; trocar no `BACKEND_ENV` e publicar o backend; tirar o antigo do `ML_ENV` e publicar o ML |
| `ML_FEATURE_STORE_TOKEN` | o mesmo valor nos dois secrets: trocar nos dois e publicar o backend e o ML em seguida. Entre as duas publicações a leitura da feature store falha |
| `PASSPORT_PROXY_CLIENT_SECRET` | o banco guarda o hash: trocar no secret, republicar o backend e rodar `docker compose -f docker-compose.prod.yml exec app php artisan db:seed --class=PassportSeeder --force` logo depois. Entre os dois, login e renovação falham |
| `DB_PASSWORD` | o Postgres guarda a senha no volume desde a primeira subida. Primeiro `docker compose -f docker-compose.prod.yml exec pgsql psql -U luxclin -d luxclin -c "ALTER USER luxclin PASSWORD '<nova>'"`, depois trocar no secret e republicar o backend. Entre os dois, a API responde 503 |
| `REDIS_QUEUE_PASSWORD` | vira o `requirepass` na criação do `redis`, e o health reprova enquanto a aplicação e o Redis discordam. Primeiro `docker compose -f docker-compose.prod.yml exec redis redis-cli --no-auth-warning -a '<atual>' CONFIG SET requirepass '<nova>'`, depois trocar no secret, republicar o backend e, por fim, `sudo -u deploy /opt/luxclin/deploy/recreate.sh redis`, para o comando e o healthcheck do serviço passarem a usar a nova |
| `DEPLOY_SSH_KEY` | par novo; trocar o `DEPLOY_PUBKEY` no arquivo do bootstrap e rodá-lo de novo (ele substitui a chave anterior), e o secret nos três repositórios |
| `GHCR_TOKEN` | token clássico novo só com `read:packages`; `GHCR_USER` e `GHCR_TOKEN` no arquivo do bootstrap e rodá-lo de novo |
| token do bucket de backup | as `BACKUP_S3_*` no arquivo do bootstrap e rodá-lo de novo |
| chave do backup (age) | seção 14.11 |
| `APP_KEY`, `TRIAL_FINGERPRINT_KEY`, `PASSPORT_PRIVATE_KEY`/`PASSPORT_PUBLIC_KEY` | **gerados uma vez e não trocados sem plano.** a `APP_KEY` trocada invalida as URLs assinadas pela aplicação e tudo o que o Laravel cifrou com ela; a `TRIAL_FINGERPRINT_KEY` trocada faz quem já teve teste gratuito ganhar outro ([documento 18](arquitetura/18-teste-gratuito-ciclo-de-vida.md)); o par do Passport trocado derruba toda sessão aberta |

As trocas de `DEPLOY_SSH_KEY`, `GHCR_TOKEN` e do token do bucket de backup rodam o bootstrap de novo, com o repositório e o arquivo de configuração refeitos (seção 14.9, "Rodar o bootstrap de novo"). **Com o backup ligado, todas as `BACKUP_S3_*` e a `BACKUP_AGE_RECIPIENT` vão no arquivo de qualquer rodada**, mesmo para trocar só a chave SSH. Faltando `BACKUP_S3_ENDPOINT`, `BACKUP_S3_ACCESS_KEY_ID`, `BACKUP_S3_SECRET_ACCESS_KEY`, `BACKUP_S3_BUCKET` ou `BACKUP_AGE_RECIPIENT`, o cron é reescrito sem a linha do backup, e o backup para sem outro aviso além do `PENDENTE`. `BACKUP_S3_PROVIDER` e `BACKUP_S3_REGION` vazias mantêm o cron, mas o `rclone.conf` é reescrito com provider `Cloudflare` e sem região, o que quebra o envio para o B2.

As trocas de `DB_PASSWORD`, `REDIS_QUEUE_PASSWORD`, `PASSPORT_PROXY_CLIENT_SECRET` e dos tokens do ML não foram ensaiadas: faça a primeira fora do horário de uso e acompanhe o `deploy.log`.

Se a VPS for recriada, a chave de host muda: atualize o `DEPLOY_KNOWN_HOSTS` nos três repositórios, conferido de novo contra o provedor.

### 14.9 VPS nova: do DNS ao primeiro deploy

Para subir a produção do zero, ou recriá-la noutra máquina, usando só os três repositórios e os secrets. O bootstrap pode ser repetido quantas vezes for preciso: cada passo confere o estado antes de mudar, e o que depende de algo de fora fica `PENDENTE` no resumo do fim.

1. **Chaves, na sua máquina.** Um par SSH para o pipeline (`ssh-keygen -t ed25519 -f luxclin-deploy -N '' -C luxclin-deploy`): a privada vai para o secret `DEPLOY_SSH_KEY`, a pública para o `DEPLOY_PUBKEY`. A chave do operador é a sua, de uso pessoal.
2. **A VPS.** Ubuntu 24.04 zerado. Anote o IP e a impressão digital da chave de host que o provedor mostra.
3. **DNS** (Cloudflare): registros A de `web` e `api` para o IP, em **DNS only**, sem AAAA. Confira antes de seguir: `dig +short web.luxclin.app.br` e `dig +short api.luxclin.app.br` devolvem o IP.
4. **O `BACKEND_ENV`** a partir do [`.env.production.example`](../.env.production.example), com os segredos da seção 14.8, o token do bucket clínico do R2, as chaves do Resend, da AbacatePay e do Sentry, os tokens do ML e a chave e o segredo do Reverb (a chave vai também para o frontend). O `WEB_ENV` precisa de `API_URL=http://nginx:8080`; o `ML_ENV`, dos tokens que casam com os do backend.
5. **Secrets e variáveis** nos três repositórios (seção 14.3.2). O `DEPLOY_KNOWN_HOSTS` sai de `ssh-keyscan -t ed25519 <ip>`, conferido contra a impressão digital do passo 2.
6. **O repositório na VPS**, como root (antes do bootstrap, o root ainda entra por SSH). Na primeira VPS (release #105, 19/10/2026) a `main` ainda não tinha a pilha de deploy, e a cópia saiu da `develop`. Desde então a `main` tem a pilha, então a cópia sai da `origin/main` recém-buscada, ou do commit exato que vai ser publicado.

   ```bash
   # na sua máquina, no clone do backend
   git fetch origin main
   git archive --format=tar.gz -o luxclin-backend.tar.gz origin/main
   scp luxclin-backend.tar.gz root@<ip>:/root/
   # na VPS
   mkdir -p /root/luxclin-backend && tar -xzf /root/luxclin-backend.tar.gz -C /root/luxclin-backend
   ```

7. **A configuração do bootstrap**, fora do repositório e só do root:

   ```bash
   install -m 600 /root/luxclin-backend/deploy/bootstrap.env.example /root/luxclin-bootstrap.env
   install -m 600 /dev/null /root/luxclin-backend.env   # cole aqui o mesmo conteúdo do BACKEND_ENV
   ```

   Preencha o `/root/luxclin-bootstrap.env` (as chaves estão comentadas no próprio arquivo): `DEPLOY_PUBKEY`, `OPERATOR_USER`, `OPERATOR_PUBKEY`, `BACKEND_ENV_FILE=/root/luxclin-backend.env`, `CERTBOT_EMAIL`, `GHCR_USER` e `GHCR_TOKEN` (token clássico do GitHub só com `read:packages`; o GHCR não aceita token fine-grained). `DEPLOY_USER=deploy`, `DEPLOY_PATH=/opt/luxclin` e `SWAP_SIZE=2G` já vêm preenchidos. As chaves do backup ficam vazias enquanto ele estiver adiado (seção 14.11). Uma chave por linha, `CHAVE=valor`, sem aspas.

8. **Primeira rodada:**

   ```bash
   bash /root/luxclin-backend/deploy/bootstrap.sh /root/luxclin-bootstrap.env
   ```

   Instala Docker (repositório oficial, chave conferida pela impressão digital), `ufw` só com 22, 80 e 443 de entrada, swap, `vm.overcommit_memory = 1` (em `/etc/sysctl.d/60-luxclin-overcommit.conf`, aplicado na hora; sem ele o Redis avisa no log que o salvamento em disco pode falhar com a memória apertada), os usuários `deploy` (grupo `docker`, só com a chave do pipeline) e o operador (sudo sem senha), copia a pilha para o `DEPLOY_PATH`, monta o `.env` com as três tags em `nao-publicada`, cria `web.env` e `ml.env` vazios, grava a credencial de pull, emite o certificado em standalone, sobe `pgsql`, `redis` e `nginx` e instala o `/etc/cron.d/luxclin` e o logrotate. Numa VPS recém-criada ele espera até 5 minutos pelo lock do apt, que o cloud-init segura.

   **Se a emissão do certificado falhar** (DNS que ainda não propagou, porta 80 fechada no provedor), não insista contra o Let's Encrypt de produção, que limita as tentativas: ponha `CERTBOT_SERVER=https://acme-staging-v02.api.letsencrypt.org/directory` e rode de novo até a emissão de teste passar. O bootstrap não troca um certificado que já existe, então, antes de voltar ao de produção, apague o de teste e pare o nginx: `docker compose -f docker-compose.prod.yml stop nginx` e `docker compose -f docker-compose.prod.yml run --rm certbot delete --non-interactive --cert-name web.luxclin.app.br`, como o usuário de deploy no `DEPLOY_PATH`; depois esvazie o `CERTBOT_SERVER` e rode o bootstrap. Esta volta não foi ensaiada.

9. **Segunda rodada, depois de entrar como operador.** O SSH só é endurecido (sem senha e sem root) depois que o operador entrou uma vez com a própria chave, para ninguém ficar trancado fora. Noutro terminal, `ssh <operador>@<ip>`; então, dessa sessão, `sudo bash /root/luxclin-backend/deploy/bootstrap.sh /root/luxclin-bootstrap.env`. Repita até sobrarem só as pendências do backup adiado.
10. **Primeiros deploys, nesta ordem:** backend, web e ML. Na primeira VPS, o deploy de cada repositório nasceu do merge `develop` → `main` (backend e front em 19/10/2026, ML em 20/10/2026). Hoje a `main` dos três já está publicada, então numa VPS nova é Actions → o workflow de deploy → Re-run all jobs da última execução na `main`: primeiro o backend, espere ficar verde, depois o front e por último o ML. A partir do primeiro deploy, a `main` é o que está publicado. O primeiro deploy do backend roda o `migrate` em banco vazio, que carrega o `database/schema/pgsql-schema.sql`.

    **Pré-condições do primeiro deploy de qualquer serviço**, que o front e o ML também citam:

    | Pré-condição | Quem cumpre |
    |---|---|
    | a pilha (`docker-compose.prod.yml`, `deploy/`, `docker/...`) no `DEPLOY_PATH` | o bootstrap faz a primeira cópia; depois, cada publicação do backend. Por isso o backend vai primeiro: o front e o ML passam a usar a pilha do commit publicado, e não a da cópia do bootstrap |
    | as três `*_TAG` no `.env` (o Compose interpola o arquivo inteiro com `:?`) | o bootstrap semeia as três com `nao-publicada`; cada pipeline troca só a sua |
    | `web.env` e `ml.env` existindo (o `env_file` é obrigatório mesmo para publicar só o backend) | o bootstrap cria os dois vazios; o `write-env.sh` de cada pipeline os preenche |
11. **Dados iniciais**, como o usuário de deploy no `DEPLOY_PATH`:

    ```bash
    docker compose -f docker-compose.prod.yml exec app php artisan db:seed --class=PassportSeeder --force
    docker compose -f docker-compose.prod.yml exec app php artisan db:seed --class=RolesAndPermissionsSeeder --force
    docker compose -f docker-compose.prod.yml exec app php artisan db:seed --class=BillingPriceSeeder --force
    docker compose -f docker-compose.prod.yml exec app php artisan billing:catalog-sync
    docker compose -f docker-compose.prod.yml exec app php artisan clinic:provision "Nome" <cnpj> "Dono" dono@clinica.com.br --trial
    ```

    O webhook da AbacatePay e o do Resend apontam para `https://api.luxclin.app.br/api/webhooks/abacatepay` e `.../api/webhooks/resend` (seção 10).
12. **Conferência:**

    ```bash
    docker compose -f docker-compose.prod.yml ps
    docker compose -f docker-compose.prod.yml exec -T nginx curl -sS http://127.0.0.1:8080/api/health
    curl -sS https://api.luxclin.app.br/api/health
    docker compose -f docker-compose.prod.yml exec worker php artisan queue:heartbeat-check
    docker compose -f docker-compose.prod.yml exec app php artisan schedule:list
    docker compose -f docker-compose.prod.yml run --rm certbot renew --dry-run
    cat /etc/cron.d/luxclin
    swapon --show && free -h
    sysctl vm.overcommit_memory   # vm.overcommit_memory = 1
    ```

    E o login do owner provisionado pelo `https://web.luxclin.app.br`, depois de definir a senha pelo e-mail de onboarding.
13. **Recriação com dados:** se a VPS substitui outra, restaure o último backup (seção 14.11) e republique o backend, para o `migrate` levar o banco restaurado ao schema atual.
14. **Limpeza:** apague o que tem segredo e já cumpriu o papel: `shred -u /root/luxclin-bootstrap.env /root/luxclin-backend.env` e `rm -rf /root/luxclin-backend /root/luxclin-backend.tar.gz`. Rodar o bootstrap de novo depois exige refazer os passos 6 e 7 (abaixo).

#### Rodar o bootstrap de novo

Para trocar uma credencial, ligar o backup ou atualizar o cron depois da limpeza do passo 14:

1. **O repositório de volta**, como no passo 6, agora a partir da `main` remota recém-buscada (o que está publicado): `git fetch origin main` e `git archive --format=tar.gz -o luxclin-backend.tar.gz origin/main`, `scp` e `tar -xzf` em `/root/luxclin-backend`. A cópia da pilha no `DEPLOY_PATH` não é tocada: o bootstrap só copia quando não há `docker-compose.prod.yml` lá, e os modelos de cron são lidos do `DEPLOY_PATH`, que é a cópia da última publicação.
2. **O arquivo de configuração de novo**, como no passo 7, modo 600 do root. Vão sempre:
   - `DEPLOY_PUBKEY`, `OPERATOR_USER` e `OPERATOR_PUBKEY`, que toda rodada confere;
   - **com o backup ligado, todas as `BACKUP_S3_*` e a `BACKUP_AGE_RECIPIENT`.** Faltando `BACKUP_S3_ENDPOINT`, `BACKUP_S3_ACCESS_KEY_ID`, `BACKUP_S3_SECRET_ACCESS_KEY`, `BACKUP_S3_BUCKET` ou `BACKUP_AGE_RECIPIENT`, a rodada reescreve o `/etc/cron.d/luxclin` sem a linha do backup. `BACKUP_S3_PROVIDER` e `BACKUP_S3_REGION` vazias mantêm a linha, mas reescrevem o `rclone.conf` com provider `Cloudflare` e sem região, o que está errado para o B2;
   - as chaves do que se quer trocar (`GHCR_*`, por exemplo).
   O `BACKEND_ENV_FILE` só é lido se o `.env` da VPS não tiver `DB_PASSWORD`, e as `CERTBOT_*` só enquanto não houver certificado. `GHCR_*` vazias deixam a credencial que já está lá e só marcam `PENDENTE`.
3. `sudo bash /root/luxclin-backend/deploy/bootstrap.sh /root/luxclin-bootstrap.env`, conferindo o resumo do fim e o `cat /etc/cron.d/luxclin`.
4. A limpeza do passo 14 de novo.

#### VPS montada antes do overcommit no bootstrap

Uma vez, como operador, na VPS que já estava no ar quando o bootstrap passou a gravar o overcommit. É o que a próxima rodada do bootstrap faria, sem precisar refazer os passos 6 e 7:

```bash
printf 'vm.overcommit_memory = 1\n' | sudo tee /etc/sysctl.d/60-luxclin-overcommit.conf > /dev/null
sudo sysctl -p /etc/sysctl.d/60-luxclin-overcommit.conf
sysctl vm.overcommit_memory   # vm.overcommit_memory = 1
```

O valor vale na hora e sobrevive ao reboot. O aviso de overcommit no log do Redis é dado na subida dele e só some na próxima (reinício do container ou da VPS); para não esperar, `sudo -u deploy /opt/luxclin/deploy/recreate.sh redis` numa janela tranquila, que deixa o Redis fora por alguns segundos (seção 14.10).

**O `ufw` não filtra porta publicada pelo Docker:** o Docker escreve as próprias regras de `iptables` por baixo dele. É por isso que só o nginx tem `ports`, e nenhum outro serviço do compose pode ganhar um.

### 14.10 Operação

Como o usuário de deploy, no `DEPLOY_PATH`:

```bash
tail -n 50 deploy.log                                                   # publicações, backup, restore, limpeza
docker compose -f docker-compose.prod.yml ps
docker compose -f docker-compose.prod.yml logs --since 1h app worker reverb   # log JSON da aplicação
docker compose -f docker-compose.prod.yml exec app php artisan queue:failed
```

Como o operador, porque o usuário de deploy não lê o journal:

```bash
sudo journalctl -t luxclin-certbot -t luxclin-prune -t luxclin-backup --since today
```

**O cron do host** (`/etc/cron.d/luxclin`, montado pelo bootstrap):

| Modelo | Horário (UTC) | O que roda | Saída |
|---|---|---|---|
| `docker/scheduler/luxclin.cron` | a cada minuto | `schedule:run` no `app` (seção 11) | `/dev/null` |
| `docker/certbot/renew.cron` | 04:17, todo dia | `certbot renew` pelo webroot e `nginx -s reload` | `journalctl -t luxclin-certbot` |
| `deploy/maintenance.cron` | 04:45, domingo | `deploy/prune-images.sh` | `journalctl -t luxclin-prune` |
| `deploy/backup.cron` | 03:30, todo dia | `deploy/backup.sh`, só quando o backup está configurado | `journalctl -t luxclin-backup` |

Modelo alterado no repositório chega à VPS pela publicação, mas só entra no `/etc/cron.d/luxclin` rodando o bootstrap de novo (seção 14.9, "Rodar o bootstrap de novo"), e, com o backup ligado, com todas as `BACKUP_S3_*` e a `BACKUP_AGE_RECIPIENT` no arquivo, senão a linha do backup sai do cron.

**`deploy/recreate.sh <nginx|pgsql|redis>`.** O `deploy.sh` recria `app`, `worker`, `reverb`, `web` e `ml` e, na publicação do backend, o `nginx` quando o template, um snippet ou um dos domínios mudou (seção 14.4, passo 7), pela mesma função deste script (`recreate_service`, em `deploy/lib.sh`). A mudança na definição desses três serviços no compose entra pela publicação do backend, que sobe a pilha inteira quando o compose muda (seção 14.4, passo 4). Fica para cá a mudança no `postgresql.conf` e a recriação fora de uma publicação. Ele confere a configuração antes, num container à parte (`nginx -t`, sem rede; para o Postgres, `postgres -C` num cluster descartável), e, reprovada, não toca no que está no ar. Recriado o nginx, grava o carimbo da config dele, e a publicação seguinte não o recria de novo. O nginx recriado corta por alguns segundos todos os hosts (o `web`, a API, os webhooks) e derruba as conexões de WebSocket, aqui e quando é o `deploy.sh` que o recria; o `pgsql` e o `redis` também ficam fora por alguns segundos, e as requisições desse intervalo falham.

```bash
sudo -u deploy /opt/luxclin/deploy/recreate.sh nginx
```

Saída: 0 recriado e de pé; 1 erro inesperado; 2 uso; 3 lock; 4 configuração reprovada; 5 o serviço não ficou de pé; 6 o nginx foi recriado e está de pé, mas o carimbo não foi gravado (a próxima publicação do backend recria o nginx de novo).

**`deploy/prune-images.sh`**, pelo cron semanal ou à mão. De cada imagem do compose ficam a tag em uso e a mais recente entre as outras, a do rollback à mão; as demais tags do mesmo repositório saem, e depois as camadas sem tag. Imagem fora do compose não é tocada. Roda sob o lock, porque a imagem que um deploy acabou de baixar ainda não tem container. Saída: 0 limpo; 1 erro inesperado; 2 uso; 3 lock. Voltar a uma tag que já saiu da VPS funciona do mesmo jeito: o `deploy.sh` a baixa do GHCR com a credencial permanente.

**Histórico sintético de demonstração.** Só para a clínica de demonstração, nunca para clínica com paciente real: grava 3 profissionais sem senha, 8 procedimentos e 600 pacientes sintéticas com o histórico de atendimentos delas, e não há comando que desfaça. A clínica precisa do Premium com acesso ativo (`billing:grant`). Sem `--force`, o comando pede uma confirmação. Ele imprime o `clinic_id` usado no passo seguinte, que materializa a feature store de ontem sem esperar o job das 03:10 ([documento 16](arquitetura/16-feature-store-ml.md), "Histórico sintético de demonstração"):

```bash
docker compose -f docker-compose.prod.yml exec app php artisan demo:seed-ml-history <cnpj>
docker compose -f docker-compose.prod.yml exec app php artisan ml:build-features --clinic=<clinic_id impresso>
```

**Reinício do worker sem publicar:** `docker compose -f docker-compose.prod.yml restart worker`. O `stop_grace_period` de 70 s deixa o job corrente terminar.

**Reinício do Reverb sem publicar:** `docker compose -f docker-compose.prod.yml restart reverb`. As conexões abertas caem e o cliente reconecta; o que se perdeu no intervalo a tela recupera pela consulta HTTP.

#### Limitações conhecidas dos scripts

Ficaram do review do bootstrap e do restore, e foram aceitas como estão:

- **O download da chave do Docker no bootstrap não tem prazo** (`curl -fsSL` sem `--max-time`). Uma rede que aceita a conexão e não responde prende a primeira rodada nesse passo. Interrompa com Ctrl-C e rode de novo: tudo o que veio antes é conferido e pulado.
- **O fim do bootstrap roda fora do lock das publicações.** O lock só cobre a cópia da pilha e o `.env`; a credencial do GHCR, o rclone, o certificado, a subida de `pgsql`, `redis` e `nginx`, o cron e o logrotate vêm depois de soltá-lo. Não rode o bootstrap com um deploy em andamento (confira o Actions e o `tail deploy.log`).
- **O aviso do `restore.sh` sobre o `_antes_restore` é calculado antes do lock.** A frase "o `luxclin_antes_restore` de agora é apagado depois da troca" vem da consulta feita antes de esperar o lock; um restore que rode no meio pode torná-la velha. A troca em si é decidida sob o lock e não depende do aviso.

### 14.11 Backup e restore

> ⚠️ **Risco atual: a produção sobe sem backup.** Por decisão de 15/10/2026, o backup fica adiado até haver um destino: sem `BACKUP_S3_*` e `BACKUP_AGE_RECIPIENT`, o bootstrap não instala o cron do backup e mostra `PENDENTE`. Até lá, perder o disco da VPS é perder o banco inteiro, prontuário incluído. As fotos clínicas não dependem disso: estão no bucket do R2.

**Ligar o backup:**

1. **O destino.** Um bucket privado compatível com S3, **separado** do bucket clínico, com um token que só enxerga ele. Backblaze B2: `BACKUP_S3_PROVIDER=Other`, `BACKUP_S3_ENDPOINT=https://s3.<região>.backblazeb2.com` e `BACKUP_S3_REGION=<região>` (por exemplo `us-west-004`). Cloudflare R2: `BACKUP_S3_PROVIDER=Cloudflare`, `BACKUP_S3_ENDPOINT=https://<conta>.r2.cloudflarestorage.com`, sem região. O rclone usa `no_check_bucket`, porque o token de um bucket só não pode criar bucket.
2. **Recomendado: trava de objeto no bucket** (Object Lock do B2, Bucket Lock do R2). O token do backup precisa apagar, para a retenção funcionar, e quem o tiver na VPS consegue apagar os dumps; a trava impede isso dentro do prazo. Use prazo de até 30 dias: dump ainda travado quando a limpeza tentar apagá-lo faz o `backup.sh` sair 6 todo dia. Recomendação, não ensaiada.
3. **A chave**, fora da VPS: `age-keygen -o luxclin-backup.agekey`. A linha `Public key: age1...` é a `BACKUP_AGE_RECIPIENT`. A privada (o arquivo) fica em **dois lugares fora da VPS**, por exemplo o gerenciador de senhas e uma mídia offline, nunca no repositório nem nos secrets. Ela é a única que abre os dumps.
4. **O bootstrap de novo** (seção 14.9, "Rodar o bootstrap de novo"), com todas as `BACKUP_S3_*` e a `BACKUP_AGE_RECIPIENT` preenchidas no arquivo de configuração. A partir daqui elas vão em toda rodada do bootstrap. Ele grava o `rclone.conf` do usuário de deploy, confere que o bucket responde, grava o `backup.age-recipients` e instala a linha do backup no cron.
5. **O primeiro backup, na hora:** `sudo -u deploy /opt/luxclin/deploy/backup.sh`, e confira com `sudo -u deploy rclone lsf luxclin-backup:`.
6. **Prova de que abre**, na sua máquina, com a chave privada e o `age` e o `pg_restore` instalados: baixe um `.dump.age` do bucket, `age -d -i luxclin-backup.agekey -o teste.dump luxclin-<data>.dump.age` e `pg_restore --list teste.dump`.

**O `backup.sh`.** Todo dia às 03:30 UTC: `pg_dump -Fc` de dentro do `pgsql` e conferência com `pg_restore --list`, as duas sob o lock das publicações; criptografia com `age` para as chaves de `backup.age-recipients` (o dump em claro nunca sai da VPS, e sem chave pública não há envio); envio de `luxclin-<AAAAMMDDTHHMMSSZ>.dump.age` pelo remote `luxclin-backup` do rclone; e, só depois de um envio que deu certo, a remoção dos dumps com mais de `BACKUP_RETENTION_DAYS` (30) dias. Backup parado não esvazia o bucket.

| Saída | Significa |
|---|---|
| 0 | enviado |
| 1 | erro inesperado |
| 2 | uso, ou sem chave pública em `backup.age-recipients` |
| 3 | lock |
| 4 | dump, conferência ou criptografia falharam; nada foi enviado |
| 5 | envio falhou |
| 6 | enviado, mas a limpeza dos antigos falhou |

**Retenção de 30 dias e LGPD.** Cobre um defeito de dado notado semanas depois e limita a 30 dias o tempo em que um dado eliminado no sistema (titular que pediu exclusão, teste gratuito eliminado) sobrevive no backup.

**Trocar a chave:** par novo; `BACKUP_AGE_RECIPIENT=<antiga> <nova>`, as duas separadas por espaço e **sem aspas** (o arquivo é lido cru, e com aspas o bootstrap recusa a chave e sai 2), e o bootstrap de novo (seção 14.9, "Rodar o bootstrap de novo"); passados os 30 dias da retenção, só a nova e o bootstrap de novo. **Perder a chave privada** torna todos os backups existentes irrecuperáveis: gere um par novo, rode o bootstrap com a pública nova e rode o `backup.sh` na hora, para haver de novo um dump que abre.

**O `restore.sh`:**

```bash
sudo -u deploy /opt/luxclin/deploy/restore.sh --identity <arquivo> [<dump>] [--confirm <dump>]
```

- `--identity` é obrigatório: a chave privada do age, copiada para a VPS só para isto, com modo 600 e dono `deploy` (`install -m 600 -o deploy -g deploy luxclin-backup.agekey /tmp/luxclin-backup.agekey`), **apagada logo depois** (`shred -u`). Sem `<dump>`, vale o mais recente do bucket.
- Antes de pegar o lock, o script pede que se digite o nome do banco (`luxclin`), com prazo de 5 minutos. Fora de um terminal, só segue com `--confirm` e o nome exato do dump que vai restaurar.
- Baixa, descriptografa e confere o dump; restaura num banco à parte (`luxclin_restore`) com a aplicação no ar (falhou aqui, a produção não mudou); para `app` e `worker`, troca os bancos por rename e sobe de novo o que estava rodando.
- **O banco que estava em uso fica como `luxclin_antes_restore`**, para voltar atrás. É dado clínico: apague quando não for mais preciso, com `docker compose -f docker-compose.prod.yml exec -T pgsql psql -U luxclin -d postgres -c 'DROP DATABASE luxclin_antes_restore;'`. O `_antes_restore` de um restore anterior vira `luxclin_antes_restore_anterior` durante a troca e só é apagado depois que ela dá certo. Um `luxclin_restore` que sobrar de um restore interrompido sai do mesmo jeito.

| Saída | Significa |
|---|---|
| 0 | restaurado |
| 1 | erro inesperado |
| 2 | uso ou confirmação recusada; nada foi alterado |
| 3 | lock |
| 4 | download, identidade que não abre o dump ou dump ilegível |
| 5 | a restauração no banco à parte falhou; produção intacta |
| 6 | a troca dos bancos falhou; o banco em uso continua o de antes |

A saída 6 pode vir de uma conexão que ainda não tinha caído quando a troca tentou renomear o banco (o `pg_terminate_backend` não espera): rode de novo.

**O que o restore traz de volta, e o que não traz:**

- **Volta tudo o que foi eliminado depois do dump**: dados de titular apagados a pedido, clínicas de teste eliminadas pela rotina, registros cujas fotos já saíram do R2. Antes de reabrir, refaça essas eliminações; é obrigação da LGPD, não opcional.
- **A fila não volta.** Os jobs do Redis enfileirados depois do dump continuam lá e podem apontar para registro que o banco restaurado não tem; confira o `queue:failed` depois.
- **O schema é o do dump.** Se o código publicado é mais novo, republique o backend, para o `migrate` levar o banco ao schema atual.

### 14.12 O que a VPS real já provou e o que falta

O ensaio local cobriu a pilha, o pipeline com rollback (passos do `deploy.yml` contra uma VPS de ensaio zerada), o bootstrap, o backup contra um S3 local e o restore. A produção está no ar desde 19/10/2026, com o release #105. Conferido em 04/11/2026, pelo texto do PR #105, pelas execuções do `deploy.yml` e pelos hosts públicos.

**Provado na VPS real:**

- **Bootstrap:** o #105 registra a VPS preparada pelo `deploy/bootstrap.sh` em duas rodadas (seção 14.9, passo 9), com Docker, firewall, usuários `deploy` e operador, certificado, `pgsql`, `redis` e `nginx` no ar. O PR não diz que a VPS estava zerada.
- **GitHub Actions:** o `deploy.yml` disparou por `workflow_run` depois do CI da `main`, no environment `production`, e publicou em 19/10 (`24ad843`), em 23/10 (`525e2fe` e `d6a480b`) e em 27/10 (`bcbc5e6`).
- **GHCR:** nessas quatro execuções passaram o build e push da imagem e a limpeza das versões antigas com o `GITHUB_TOKEN` (seção 14.3.1).
- **Let's Encrypt de produção, emissão:** `web.luxclin.app.br` e `api.luxclin.app.br` servem certificado do Let's Encrypt emitido em 19/10/2026, às 21:14 de Brasília, válido até 17/01/2027.
- **Health público:** `https://api.luxclin.app.br/api/health` responde 200.
- **AbacatePay em produção (13/11/2026):** na VPS, `services.abacatepay.dev_mode` resolve `false`, o `GET /products/get` com a chave configurada devolve `data.devMode=false`, o `HttpAbacatePayClient::findProduct` passou e os 18 `billing_prices` têm `gateway_product_id`: os 10 ativos, vinculados pelo `billing:catalog-sync` do deploy (que só toca preço ativo), e os 8 `-v1` aposentados pela migration `2026_10_26_000001_publish_premium_and_anchor_prices`, vinculados antes por um sync sem registro.

**Falta provar** ([LUX-99](https://gabhenkar.atlassian.net/browse/LUX-99)):

- **Redes `internal` e `backend` (16/11/2026):** ensaiadas só na pilha local (`docker-compose.prod.local.yml`): o `deploy.sh backend` levou a pilha da topologia anterior para a nova numa publicação, com `migrate`, recriação da pilha inteira, health `200` e os carimbos da topologia e do nginx gravados, sem recriar o nginx de novo; com uma imagem cujo `app` não sobe, a mesma transição voltou a pilha inteira à tag anterior na topologia nova, com saída 6 e health `200`; o `recreate.sh nginx` passou com o `nginx -t` sem rede e o nginx no ar no endereço fixo; da borda, `app:9000`, `pgsql` e `redis` não resolvem e o IP do `app` na porta 9000 não conecta; da `backend`, o php-fpm derruba a conexão de quem não é o nginx; `app` e `worker` chegam ao ML por `nginx:8001`, e a borda leva `403` nessa porta. Falta a primeira publicação na VPS real, com a janela de indisponibilidade da seção 14.4, passo 4.

- **Dados iniciais e conferência (seção 14.9, passos 11 e 12):** o #105 os deixa como roteiro para depois do merge, sem registro de execução. O `billing:catalog-sync` passou a rodar dentro do deploy no release de 27/10, e a falha dele só gera aviso; o log dessa execução não está mais disponível, mas o resultado foi conferido em 13/11/2026 (os 10 preços ativos com produto no gateway).
- **Rollback na VPS real:** nenhum deploy reprovou no health. A única falha (23/10, `bb7f6fa`) parou na cópia dos arquivos para a VPS, antes do `deploy/deploy.sh`.
- **Backup e restore (seção 14.11):** o backup ficou adiado no bootstrap (as chaves `BACKUP_*`), então o destino B2 ou R2 não foi ligado e a seção não rodou na VPS.
- **Swap:** o ensaio rodou em container, sem criar o `/swapfile`, e não há registro dele na VPS.
- **HSTS único e overcommit:** entraram na `develop` pelo PR #133 (03/11) e ainda não foram publicados; hoje o `/api/health`, resposta da aplicação, sai com dois `Strict-Transport-Security` de valores diferentes (um com `includeSubDomains`, outro sem), e a raiz e o 404 da API saem com um só. O `sysctl` do overcommit só vale num host de verdade. A prova é o `sysctl vm.overcommit_memory` devolvendo `1` e o log do Redis, depois da próxima subida dele, sem o aviso de overcommit.
- **Let's Encrypt de produção, o resto:** a renovação pelo webroot (antes de 17/01/2027) e uma emissão que falha por DNS.
- **Cotas:** os minutos do GitHub Actions com os repositórios privados e o armazenamento do GHCR. Prova parcial: o CI foi enxugado em out/2026 para economizar a cota do Actions ([documento 17](arquitetura/17-ci-testes.md), linhas 7 a 10), mas o consumo do deploy e o armazenamento do GHCR não foram medidos.
- **Carga real:** a aplicação sob tráfego HTTP e o Postgres com o teto de 512M e conexões de verdade ([documento 9](arquitetura/09-fila-e-worker.md), decisão 4).
- **Integrações no ambiente publicado:** o evento chegando ao Sentry, a foto clínica no R2 e o e-mail saindo pelo Resend.
- **WebSocket:** o Reverb foi publicado no release de 27/10, mas falta o handshake `wss://api.luxclin.app.br/app/<chave>` a partir do `web.luxclin.app.br` e o aviso de fim da exportação chegando à tela.

### 14.13 Checklist manual

O que depende de conta, painel ou decisão, e não de código. Conferido em 04/11/2026, com a mesma evidência da seção 14.12; o que não tem registro continua aberto, na [LUX-99](https://gabhenkar.atlassian.net/browse/LUX-99).

1. **Feito (19/10/2026).** VPS contratada: é a `187.127.63.25`, onde o release #105 publicou. Plano e sistema (Hostinger KVM 2, Ubuntu 24.04) não têm registro no repositório além deste guia.
2. **Feito.** DNS: `web.luxclin.app.br` e `api.luxclin.app.br` resolvem para `187.127.63.25`, o IP da VPS, e não para a Cloudflare (DNS only).
3. **Aberto.** Bucket R2 clínico privado, com o próprio token: sem registro de foto clínica gravada no R2 publicado (seção 14.12).
4. **Em parte.** Resend: os registros do domínio estão publicados (SPF e DKIM do Resend e `_dmarc` com `p=none`). Aberto: a chave de API e o webhook para `https://api.luxclin.app.br/api/webhooks/resend`, sem registro de e-mail saindo pelo Resend.
5. **Em parte (20/10/2026).** Sentry do backend: o projeto `luxclin-backend` e o monitor de uptime no health público foram configurados pela LUX-242 ([documento 15](arquitetura/15-observabilidade.md)). Aberto: o DSN no `BACKEND_ENV` com evento chegando, e o "Prevent Storing of IP Addresses" ligado, sem registro.
6. **Aberto.** Sentry do frontend, no repositório `luxclin-frontend` do GitHub (no repositório ou no environment `production`): o secret `SENTRY_AUTH_TOKEN` (Organization Auth Token da org `luxclin`) e as variáveis `NEXT_PUBLIC_SENTRY_DSN` (o mesmo DSN do `SENTRY_DSN` do `WEB_ENV`), `SENTRY_ORG=luxclin` e `SENTRY_PROJECT=luxclin-frontend`. No projeto `luxclin-frontend` do Sentry, ligar "Prevent Storing of IP Addresses". Não rodar o `@sentry/wizard`. Sem registro neste repositório.
7. **Feito (13/11/2026).** AbacatePay: chave de produção com as permissões da seção 10. Na VPS, `services.abacatepay.dev_mode` resolve `false`, o `GET /products/get` devolve `data.devMode=false`, o `HttpAbacatePayClient::findProduct` passou e 18 de 18 `billing_prices` têm `gateway_product_id`: os 10 ativos, que o `billing:catalog-sync` do deploy vincula e que são os que o checkout usa, e os 8 `-v1` inativos, vinculados antes por um sync sem registro (seção 14.12). Desde então a trava (seção 14.2) recusa subir com `ABACATEPAY_DEV_MODE=true`. Continua aberto: o webhook de produção, com um evento real chegando ao backend.
8. **Feito (19/10/2026).** `GHCR_TOKEN` aceito pelo GHCR: o #105 diz que as três pendências do bootstrap eram as chaves `BACKUP_*`, e o `deploy/bootstrap.sh` do release (`24ad843`) tem exatamente três pendências de backup; então a credencial de pull do GHCR não ficou pendente, e o login com ela não foi recusado (o bootstrap pararia com código 4). Não dá para verificar daqui que é um token clássico só com `read:packages`. A publicação não usa este token: o `deploy.yml` passa o `GITHUB_TOKEN` do workflow para um `DOCKER_CONFIG` descartável.
9. **Feito (19/10/2026).** Par SSH de deploy e secrets e variáveis do backend no environment `production`, listados no #105; o front e o ML publicaram pelo próprio `deploy.yml` (19/10 e 20/10). `APP_KEY`, `TRIAL_FINGERPRINT_KEY` e o par do Passport vão no `BACKEND_ENV`, gerados uma vez; o #105 não os detalha.
10. **Feito.** Bootstrap em duas rodadas e primeiros deploys: backend e front em 19/10/2026, ML em 20/10/2026 (seção 14.9). Os passos 11 e 12 continuam sem registro (seção 14.12).
11. **Não foi preciso.** A limpeza do GHCR passou em todas as publicações do backend, sem `403`. Se der `403` num pacote: "Manage Actions access" com o repositório como Admin.
12. **Aberto.** Ligar o backup quando houver destino (seção 14.11), de preferência com trava de objeto no bucket: adiado no bootstrap do #105.
13. Fora deste guia: tornar os repositórios públicos, que depende da conversa com a professora.

---

## Referências

- Setup detalhado para desenvolvimento: [`../SETUP.md`](../SETUP.md)
- Arquitetura em camadas: [`arquitetura/01-camadas.md`](./arquitetura/01-camadas.md)
- Autenticação Passport: [`arquitetura/03-autenticacao-passport.md`](./arquitetura/03-autenticacao-passport.md)
- Diagramas C4 e topologia de produção: [`arquitetura/10-c4-contexto.md`](arquitetura/10-c4-contexto.md) e [`arquitetura/11-c4-container.md`](arquitetura/11-c4-container.md)
- Fila, worker e orçamento de memória: [`arquitetura/09-fila-e-worker.md`](arquitetura/09-fila-e-worker.md)
- Tempo real (Reverb e WebSocket): [`arquitetura/20-tempo-real-websocket.md`](arquitetura/20-tempo-real-websocket.md)
- Variáveis de produção: [`../.env.production.example`](../.env.production.example)
