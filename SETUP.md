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
APP_KEY=          # gerado no passo 3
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

## 3. Gerar chave da aplicação

```bash
sail artisan key:generate
```

---

## 4. Subir os containers

```bash
export WWWUSER=$(id -u) WWWGROUP=$(id -g)
sail up -d
```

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
| `admin@luxclin.dev` | `password` | admin |
| `profissional@luxclin.dev` | `password` | professional |

---

## 8. Corrigir permissões de storage (se necessário)

Caso o Laravel não consiga escrever logs:

```bash
sudo chown -R $USER:$USER storage bootstrap/cache
chmod -R 775 storage bootstrap/cache
```

---

## Comandos úteis

```bash
sail up -d           # sobe os containers em background
sail down            # derruba os containers
sail artisan migrate:fresh --seed   # recria o banco com dados de teste
sail artisan config:clear           # limpa cache de configuração
sail test                           # roda a suite de testes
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
