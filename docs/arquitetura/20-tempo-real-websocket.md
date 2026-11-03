# 20. Tempo real: Reverb e o WebSocket

Este documento descreve **como o backend avisa o navegador de um acontecimento sem que a tela
precise perguntar de novo**: o servidor de WebSocket (Laravel Reverb), por onde ele entra em
produção e em desenvolvimento, quem pode assinar qual canal e o que muda na regra de exposição do
host da API.

Hoje o único aviso é o fim da exportação de pacientes. O aviso é um atalho: a fonte de verdade
continua sendo a consulta HTTP (`GET /api/v1/clients/exports/{id}` e `.../latest`), e quem perde o
evento, por estar desconectado na hora, encontra o resultado na próxima consulta.

## Topologia

```mermaid
flowchart LR
    browser(["Navegador"])
    subgraph vps["Rede interna"]
        nginx["nginx<br/>443 · host da API"]
        reverb["reverb<br/>reverb:start :8080"]
        web["web<br/>Next.js (BFF)"]
        app["app<br/>php-fpm"]
        worker["worker<br/>queue:work"]
    end

    browser -->|"wss api.luxclin.app.br/app/{key}"| nginx
    nginx -->|"proxy com Upgrade"| reverb
    browser -->|"assina o canal pelo BFF"| web
    web -->|"POST /api/v1/broadcasting/auth<br/>via nginx:8080"| app
    worker -->|"publica: HTTP /apps/{id}/events"| reverb
    app -->|"publica"| reverb
```

- **O navegador abre o WebSocket direto no host da API**, em `wss://<API_DOMAIN>/app/<REVERB_APP_KEY>`,
  porta 443. O nginx encaminha só o caminho `/app/` para `reverb:8080`, com `Upgrade`/`Connection`
  e `proxy_read_timeout` de 120 s, acima do `ping_interval` de 60 s do Reverb.
- **A assinatura do canal privado passa pelo BFF.** O Echo do frontend pede a autorização ao Next,
  que repassa a `POST /api/v1/broadcasting/auth` com o token do usuário, pela API interna. A API
  devolve a assinatura HMAC feita com o `REVERB_APP_SECRET`, que nunca sai do backend.
- **app e worker publicam pela rede interna**, na API HTTP do Reverb (`/apps/{app_id}/events` em
  `reverb:8080`, sem TLS). Esse caminho **não** é exposto no host público: lá, `/apps/` cai no
  `location /` e responde 404.
- A porta 8080 aparece duas vezes e não colide: uma é o listener interno do próprio nginx (a API
  inteira para o Next e o ML), a outra é a do container `reverb`.

## O que muda na regra do host da API

Até aqui, o host público da API só aceitava webhooks e o health, e a regra era "o navegador nunca
fala com a API". Ela passa a ser: **o navegador não chama a API HTTP; dele só chega o handshake do
WebSocket em `/app/`**. O que limita essa exposição:

| Camada | Limite |
|---|---|
| nginx | Só `^~ /app/` vai para o Reverb. `/apps/` (publicação), a API HTTP e o resto do host continuam 404 |
| Origem | O Reverb só aceita conexão com `Origin` no host do `APP_FRONTEND_URL` (`allowed_origins` em `config/reverb.php`); outra origem recebe `pusher:error` 4009 e a conexão cai |
| Chave | A `REVERB_APP_KEY` é pública (o frontend a recebe) e só identifica a aplicação; chave desconhecida recebe `pusher:error` 4001 |
| Canal | Só canal privado. Entrar nele exige a assinatura que a API faz para o próprio usuário (`routes/channels.php`: `users.{id}` só para `$user->id === $id`); assinatura inválida recebe 4009 |
| Autorização | `POST /api/v1/broadcasting/auth` exige `auth:api` (401 sem token) e aceita só `channel_name` com prefixo `private-`: `private-encrypted-`, `presence-` e canal público dão 422; canal de outro usuário, 403 |

A rota de autorização fica fora dos portões de acesso da clínica (`clinic.readable`,
`clinic.writable`), para o aviso chegar também à clínica bloqueada. Ela decide por identidade, não
por permissão, como as rotas de conta.

## Canal e evento

| Canal (Echo) | Evento (Echo) | Payload | Quem emite |
|---|---|---|---|
| `.private('users.' + id)` | `.listen('.clients.export.finished')` | `{"id": "<uuid>", "status": "ready" \| "failed"}` | `ClientExportService`, ao fim do job `GenerateClientExport` |
| `.private('users.' + id)` | `.listen('.clients.import.updated')` | `{"id": "<uuid>", "status": "<status da importação>", "processed": 500, "total": 2000}` | `ClientImportProgress`, a cada lote da análise e da importação e em cada mudança de status, inclusive a expiração ([documento 22](22-importacao-de-pacientes.md)) |

Os eventos são `ShouldBroadcastNow`: eles já rodam dentro do job, e mandá-los para a fila de novo só
atrasaria o aviso. A publicação vai dentro de `rescue()`: com o Reverb fora do ar, o erro é
reportado (log e Sentry) e a exportação ou a importação seguem do mesmo jeito.

## Variáveis

| Variável | Desenvolvimento (`.env.example`) | Produção (`.env.production.example`) |
|---|---|---|
| `BROADCAST_CONNECTION` | `reverb` | `reverb`; nos testes, `null` (`phpunit*.xml`) |
| `REVERB_APP_ID` | `luxclin` | `luxclin` |
| `REVERB_APP_KEY`, `REVERB_APP_SECRET` | valores locais fixos | gerados (`openssl rand -hex 16`); a trava `deploy:check-config` recusa subir com qualquer uma vazia quando a conexão é `reverb` |
| `REVERB_HOST`, `REVERB_PORT`, `REVERB_SCHEME` | `reverb`, `8080`, `http`: onde app e worker publicam | os mesmos |
| `REVERB_SERVER_HOST`, `REVERB_SERVER_PORT` | `0.0.0.0`, `8080` | não entram: o entrypoint fixa `--host=0.0.0.0 --port=8080` |
| `FORWARD_REVERB_PORT` | `8080`: porta do host para o WebSocket | não entra: só o nginx publica porta |
| `APP_FRONTEND_URL` | `http://localhost:3000` | `https://web.luxclin.app.br`; o host dela é a origem aceita |

O frontend precisa da mesma `REVERB_APP_KEY`. Trocar a chave exige publicar o frontend junto; o
segredo troca só no backend.

## Desenvolvimento

O serviço `reverb` do `docker-compose.yml` sobe com `sail up -d`, na imagem do Sail, com
`php artisan reverb:start --host=0.0.0.0 --port=8080` e a porta `FORWARD_REVERB_PORT` (padrão 8080)
publicada no host. O Echo do frontend local usa `ws://localhost:<FORWARD_REVERB_PORT>`. Em uma
worktree, escolha uma porta livre (a 8080 costuma estar com o clone principal) e use a mesma no
frontend.

Mudança em `config/reverb.php` ou nas `REVERB_*` do `.env` só vale para o servidor depois de
`sail restart reverb`: ele lê a configuração na subida. Os canais (`routes/channels.php`) são da
API, não do servidor, e valem na hora.

## Produção

- **Serviço `reverb`** no `docker-compose.prod.yml`: a mesma imagem do `app`, papel `reverb` do
  entrypoint, `env_file: .env`, rede `internal`, sem porta publicada e limite de 128M. As travas
  de configuração do entrypoint (`config:cache`, `deploy:check-config`) rodam antes dele também.
- **Publicação:** o `deploy.sh backend` recria `app`, `worker` e `reverb` juntos. Recriar derruba as
  conexões abertas; o cliente reconecta, e o que se perdeu no intervalo a consulta HTTP devolve.
- **Memória:** o processo ocioso ocupou cerca de 56 MiB na imagem do Sail, que é mais pesada que a
  de produção. O orçamento da pilha está em [`09-fila-e-worker.md`](./09-fila-e-worker.md),
  decisão 4.
- **Um servidor só**, sem `scaling` (o Reverb não usa o Redis): uma segunda instância não veria as
  conexões da primeira.
- **O que só se confere depois do deploy:** o handshake por `wss` no host real, com o certificado e
  o DNS de produção.

A operação (variáveis, nginx, publicação e rotação da chave) está em [`../deploy.md`](../deploy.md),
seção 14.
