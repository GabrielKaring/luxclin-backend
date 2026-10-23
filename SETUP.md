# Luxclin Backend — Guia de Setup

Ambiente de **desenvolvimento**, com o Laravel Sail. O Sail não vai para produção: a pilha da VPS,
a publicação pelo GitHub Actions e a operação estão em [docs/deploy.md](docs/deploy.md), seção 14.

## Requisitos

- Docker + Docker Compose
- Laravel Sail (já incluso via `composer`), com PHP 8.4 na imagem `sail-8.4/app`

O Sail só suporta macOS, Linux e Windows **via WSL2** — em Git Bash ou PowerShell ele aborta com
`Unsupported operating system [MINGW64_NT-...]`. Em Windows, portanto, escolha antes de começar:
abrir o projeto dentro do WSL2 e seguir este guia como está, ou rodar do Windows e trocar cada
`sail` por `docker compose` — ver [Windows sem WSL2](#windows-sem-wsl2), que reescreve os passos 2
a 7.

---

## 1. Variáveis de ambiente

Copie o arquivo de exemplo e ajuste os valores:

```bash
cp .env.example .env
```

O `.env.example` já traz valores que funcionam em desenvolvimento, inclusive `DB_PASSWORD=password`.
Não mude a senha do banco depois da primeira subida: o Postgres a grava no volume, e trocá-la exige
`sail down -v`, que descarta o banco.

Preencha agora as duas linhas do client de Password Grant, que vêm vazias:

```bash
uuidgen               # → PASSPORT_PROXY_CLIENT_ID
openssl rand -hex 32  # → PASSPORT_PROXY_CLIENT_SECRET
```

A `APP_KEY` é gerada no passo 4. O client é criado no banco pelo `PassportSeeder`, no passo 7, a
partir desses dois valores.

---

## 2. Instalar dependências

```bash
docker run --rm -u "$(id -u):$(id -g)" \
  -v "$(pwd):/var/www/html" -w /var/www/html \
  laravelsail/php84-composer:latest \
  composer install --ignore-platform-reqs
```

---

## 3. Subir os containers

```bash
export WWWUSER=$(id -u) WWWGROUP=$(id -g)
sail up -d
```

Sobem seis serviços: `laravel.test`, `pgsql`, `redis`, `worker`, `reverb` e `mailpit`. Use sempre
`sail`, e não `docker compose` cru: sem `WWWUSER` no ambiente, o `gosu` do entrypoint toma o `php` do
`command:` como nome de usuário, e o `worker` e o `reverb` entram em ciclo de reinício com
`unable to find user php`.

O `reverb` é o servidor de WebSocket e publica no host a porta `FORWARD_REVERB_PORT` (padrão 8080).
Um `.env` copiado antes dele precisa receber o bloco `REVERB_*` atual do `.env.example`: com
`REVERB_HOST=localhost` a aplicação não alcança o serviço, e com a chave vazia ele recusa toda
conexão. Ver [docs/arquitetura/20-tempo-real-websocket.md](docs/arquitetura/20-tempo-real-websocket.md).

---

## 4. Gerar chave da aplicação

```bash
sail artisan key:generate
```

Os containers precisam estar de pé antes deste passo: todo comando `sail` roda dentro do
`laravel.test`, e com nenhum container no ar o Sail responde `Sail is not running.` e aborta.

---

## 5. Rodar as migrations

```bash
sail artisan migrate
```

---

## 6. Configurar o Laravel Passport

Gerar as chaves RSA (usadas para assinar os tokens JWT):

```bash
sail artisan passport:keys --force
```

O client de Password Grant não é criado aqui: o `PassportSeeder` (passo 7) faz `upsert` em
`oauth_clients` com o `PASSPORT_PROXY_CLIENT_ID` e o `PASSPORT_PROXY_CLIENT_SECRET` do `.env`, com os
grants `password`, `refresh_token` e `clinic_onboarding`. O `client_secret` fica em texto puro só no
`.env`; o banco guarda o hash.

---

## 7. Rodar os seeders

Cria o client do Passport, as roles e permissões, os preços da assinatura e as contas de teste:

```bash
sail artisan db:seed
```

Contas criadas:

| E-mail | Senha | Papel |
|---|---|---|
| `owner@luxclin.app.br` | `password` | owner |
| `admin@luxclin.app.br` | `password` | admin |
| `profissional@luxclin.app.br` | `password` | professional |

---

## 8. Corrigir permissões de storage (se necessário)

Caso o Laravel não consiga escrever logs:

```bash
sudo chown -R $USER:$USER storage bootstrap/cache
chmod -R 775 storage bootstrap/cache
```

---

## Windows sem WSL2

Rodando do Windows (Git Bash ou PowerShell), o wrapper `sail` está fora de jogo e todo comando vira
`docker compose`. Isso tem duas consequências que não são óbvias.

**O `exec` cru entra como `root`.** O `sail artisan` sempre faz `exec -u sail`; o `docker compose
exec` sem `-u` roda como `root` e deixa como `root` todo arquivo que o comando gerar. Quem paga é o
passo 6: as chaves do Passport nascem `root:root` em modo 600/640, o PHP-FPM roda como `sail` e não
as lê, e **toda** requisição morre em 500 com `Key path ".../storage/oauth-public.key" does not
exist or is not readable` — inclusive `/api/health`, que não tem nada de OAuth, porque o
`PassportServiceProvider` monta o resource server no boot. Corrigir a permissão depois funciona,
mas o certo é nunca criar o arquivo errado: **passe `-u sail` em todo `exec`**.

**O Git Bash reescreve caminho absoluto.** O MSYS converte `/var/www/html` em
`C:/Program Files/Git/var/www/html` antes de o argumento chegar ao Docker, então todo comando que
menciona caminho de container precisa de `MSYS_NO_PATHCONV=1` na frente. No PowerShell esse prefixo
não existe nem é necessário.

Com isso, o equivalente dos passos 2 a 7 (Git Bash; no PowerShell, tire o `MSYS_NO_PATHCONV=1` e
troque `$(pwd -W)` por `${PWD}`):

```bash
# 2. Dependências — `pwd -W` dá o caminho em formato Windows, que é o que o Docker monta.
#    Sem `-u`: o vendor/ nasce do usuário do host, que é o que o Windows quer.
MSYS_NO_PATHCONV=1 docker run --rm -v "$(pwd -W):/var/www/html" -w /var/www/html \
  laravelsail/php84-composer:latest composer install --ignore-platform-reqs

# 3. Containers — WWWUSER/WWWGROUP não têm `id -u` aqui; 1000 é o par padrão da imagem e serve,
#    porque no bind mount do Docker Desktop a posse do arquivo é sintetizada de todo jeito.
export WWWUSER=1000 WWWGROUP=1000
docker compose up -d --build

# 4 a 7 — sempre com -u sail
MSYS_NO_PATHCONV=1 docker compose exec -u sail laravel.test php artisan key:generate
MSYS_NO_PATHCONV=1 docker compose exec -u sail laravel.test php artisan migrate
MSYS_NO_PATHCONV=1 docker compose exec -u sail laravel.test php artisan passport:keys --force
MSYS_NO_PATHCONV=1 docker compose exec -u sail laravel.test php artisan db:seed
```

Se as chaves já nasceram como `root`, não precisa refazer o setup inteiro — apagá-las e regerar como
`sail` basta, e é mais barato que acertar permissão na mão:

```bash
rm -f storage/oauth-private.key storage/oauth-public.key
MSYS_NO_PATHCONV=1 docker compose exec -u sail laravel.test php artisan passport:keys --force
```

As chaves assinam os tokens, então regerar invalida todo access token em circulação; em
desenvolvimento, é só refazer o login.

O `docker compose` também avisa `The "WWWUSER" variable is not set` em cada comando. No `exec` é
inofensivo — a variável só é lida na criação do container —, mas no `up` não: é exatamente o cenário
que o passo 3 descreve, com o `worker` em ciclo de reinício. Exporte o par antes de qualquer `up`.

---

## Fila e worker

A fila roda em Redis (`QUEUE_CONNECTION=redis`), numa conexão dedicada apontando para o banco 2, e
quem consome é o serviço `worker` do Compose — as notificações transacionais (convites, senha,
travamento de login e os avisos do teste gratuito e da assinatura) dependem dele para sair. Sem o worker
de pé, a requisição HTTP responde com sucesso e o e-mail simplesmente não chega.

```bash
sail artisan queue:heartbeat-check   # 0 = worker batendo, 1 = parado ou ilegível
sail logs -f worker                  # o que o worker está consumindo
curl -s localhost/api/health         # campo `queue`: worker, workers_alive, last_heartbeat_at
                                     # (use a porta de APP_PORT se você a definiu no .env)
```

Se o `queue:heartbeat-check` falhar com "Heartbeat ilegível" logo depois de você atualizar a
branch, o suspeito é o **`.env` antigo**: as variáveis da fila nasceram nesta versão e não chegam
sozinhas a quem já tinha o arquivo. Compare o seu com o `.env.example` e traga o `QUEUE_CONNECTION`
e o bloco `REDIS_QUEUE_*` — sem eles, o `REDIS_QUEUE_HOST` cai no default `127.0.0.1`, onde não há
Redis dentro do container. O worker **não** morre nesse caso: ele segue de pé, sem consumir a fila
e sem bater o heartbeat, registrando erro de conexão a cada segundo em `storage/logs/laravel.log`
— e não no `sail logs`, porque no ambiente local o canal de log é o de arquivo.

O worker carrega o código uma vez e o mantém em memória, então alterar um job ou uma notificação
não chega nele sozinho: reinicie o processo com `sail restart worker`. (No servidor a imagem é
assada, e aí a publicação **recria** o container — ver o doc abaixo.) `QUEUE_CONNECTION=sync` no
`.env` faz os jobs rodarem dentro da requisição e o worker girar em vazio, sem erro nenhum.

O caminho de publicação em servidor, a supervisão e os limites de recurso estão em
[docs/arquitetura/09-fila-e-worker.md](docs/arquitetura/09-fila-e-worker.md).

---

## Comandos úteis

```bash
sail up -d           # sobe os containers em background
sail down            # derruba os containers
sail artisan migrate:fresh --seed   # recria o banco com dados de teste
sail artisan config:clear           # limpa cache de configuração
sail test                           # roda a suite de testes
sail artisan queue:heartbeat-check  # o worker da fila está vivo?
```

Em Windows sem WSL2, `sail <algo>` lê-se
`MSYS_NO_PATHCONV=1 docker compose exec -u sail laravel.test <algo>` — exceto `up` e `down`, que são
`docker compose up -d` / `docker compose down` com `WWWUSER`/`WWWGROUP` exportados. Ver
[Windows sem WSL2](#windows-sem-wsl2).

---

## Estrutura relevante

```
app/
  Http/Controllers/Api/V1/   # controllers REST
  Services/                  # regras de negócio (sem chamadas diretas ao banco)
  Models/                    # Eloquent models
database/
  migrations/                # estrutura do banco
  seeders/                   # dados iniciais e de teste
routes/
  api.php                    # todas as rotas da API
```
