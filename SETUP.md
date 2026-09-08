# Luxclin Backend — Guia de Setup

## Requisitos

- Docker + Docker Compose
- Laravel Sail (já incluso via `composer`)

---

## 1. Variáveis de ambiente

Copie o arquivo de exemplo e ajuste os valores:

```bash
cp .env.example .env
```

Valores obrigatórios para desenvolvimento local:

```env
APP_KEY=          # gerado no passo 4
DB_PASSWORD=secret

PASSPORT_PROXY_CLIENT_ID=      # gerado no passo 6
PASSPORT_PROXY_CLIENT_SECRET=  # gerado no passo 6
```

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

Sobem cinco serviços: `laravel.test`, `pgsql`, `redis`, `worker` e `mailpit`. Use sempre `sail`, e
não `docker compose` cru: sem `WWWUSER` no ambiente, o `gosu` do entrypoint toma o `php` do
`command:` como nome de usuário, e o `worker` entra em ciclo de reinício com
`unable to find user php`.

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

Criar o client de Password Grant (proxy do backend):

```bash
sail artisan passport:client --password --name="Luxclin Password Grant" --provider=users
```

O comando retorna um `client_id` e `client_secret`. Adicione ao `.env`:

```env
PASSPORT_PROXY_CLIENT_ID=<client_id retornado>
PASSPORT_PROXY_CLIENT_SECRET=<client_secret retornado>
```

> **Importante:** o `client_secret` exibido no terminal é a versão em texto puro.
> O banco armazena apenas o hash bcrypt — guarde o valor original no `.env`.

---

## 7. Rodar os seeders

Cria as roles/permissões e as contas de teste:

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

## Fila e worker

A fila roda em Redis (`QUEUE_CONNECTION=redis`), numa conexão dedicada apontando para o banco 2, e
quem consome é o serviço `worker` do Compose — as notificações transacionais (convite, onboarding,
redefinição de senha, senha alterada e travamento de login) dependem dele para sair. Sem o worker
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
