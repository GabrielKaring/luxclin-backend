# C4 Nível 2 — Diagrama de Container

> **Destino:** `luxclin-backend/docs/arquitetura/11-c4-container.md` (CA 02 da [LUX-112](https://gabhenkar.atlassian.net/browse/LUX-112)).
> Notação C4 em Mermaid, renderizada nativamente pelo GitHub. Nível 1 em [`10-c4-contexto.md`](./10-c4-contexto.md).

Este nível abre a caixa "Luxclin" do diagrama de contexto e mostra as unidades executáveis, a tecnologia de cada uma e como conversam entre si.

```mermaid
C4Container
    title Container — Luxclin
    UpdateLayoutConfig($c4ShapeInRow="4", $c4BoundaryInRow="1")

    Person(staff, "Equipe da clínica", "owner · admin · receptionist · professional")
    Person_Ext(client, "Cliente / Paciente", "Papel client")

    System_Boundary(luxclin, "Luxclin") {
        Container(web, "Aplicação Web", "Next.js 15 · React 19", "UI da clínica e portal do cliente")
        Container(bff, "BFF Proxy", "Next.js Route Handlers", "Injeta o token server-side")
        Container(api, "API REST", "Laravel 12 · PHP 8.3", "Domínio, OAuth2 e multi-tenancy")
        Container(worker, "Worker de fila", "Laravel queue:work · Supervisor", "Consome jobs: e-mails e chamadas ao gateway depois do commit")
        ContainerDb(db, "Banco de dados", "PostgreSQL 17", "Dados, cache e sessões")
        ContainerDb(redis, "Broker de fila", "Redis 7", "Fila de jobs e heartbeat do worker")
    }

    System_Ext(objectstore, "Object storage", "Cloudflare R2, bucket privado")
    System_Ext(mail, "Provedor de e-mail", "Resend: envio por API e webhook de devolução")
    System_Ext(gateway, "Gateway de pagamento", "AbacatePay: checkout e assinatura")

    Rel(staff, web, "Usa")
    Rel(client, web, "Usa o portal")
    Rel(web, bff, "api()")
    Rel(bff, api, "Bearer /api/v1")
    Rel(api, db, "Lê e escreve")
    Rel(api, redis, "Enfileira job")
    Rel(redis, worker, "Entrega job")
    Rel(worker, db, "Lê e escreve")
    Rel(worker, mail, "Envia e-mail transacional")
    Rel(mail, api, "Webhook de devolução e reclamação", "HTTPS assinado")
    Rel(api, objectstore, "Grava e assina")
    Rel(web, objectstore, "URL assinada")
    Rel(api, gateway, "Catálogo, checkout, assinaturas, change-plan, delete", "HTTPS")
    Rel(worker, gateway, "Cancela assinatura substituída ou inesperada, pede change-plan", "HTTPS")
    Rel(gateway, api, "Webhook de pagamento e assinatura", "HTTPS, segredo + HMAC")
```

## Containers

| Container | Tecnologia | Responsabilidade |
|---|---|---|
| Aplicação Web | Next.js 15 App Router, React 19, TypeScript strict, Tailwind v4, shadcn/ui | Interface da clínica (`(private)`), páginas públicas (`(public)`) e portal do cliente (`(client)`). Organizada em Feature-Sliced Design: `app` → `features` → `shared`, import só para baixo |
| BFF Proxy | Route handlers do próprio Next.js (`/api/proxy/[...path]`, `/api/auth/refresh-token`) | Fronteira de segurança da sessão. Os tokens ficam em cookies `httpOnly` e nunca chegam ao JavaScript do browser; o handler injeta o `Authorization` server-side e renova o token no 401 |
| API REST | Laravel 12, PHP 8.3 | Todo o domínio: agenda, prontuário, recursos físicos, comissões, LGPD, autenticação, assinatura e cobrança (planos, módulos pagos, régua de acesso, checkout e webhook do gateway). Respostas JSON padronizadas (`{"data": ...}` no sucesso, `{"error", "code", "message", "details"}` no erro) |
| Worker de fila | `php artisan queue:work` sob Supervisor | Consome os jobs enfileirados pela API e pelas rotinas: os e-mails (com o recibo em PDF da assinatura) e as chamadas ao gateway de pagamento que saem depois do commit. Sem worker rodando, nenhum e-mail sai. O `queue:heartbeat-check` (`QueueHeartbeatCheckCommand`) é quem verifica que o consumidor continua vivo |
| Broker de fila | Redis 7 (`redis:7-alpine`) | Fila de jobs e heartbeat do worker. `QUEUE_CONNECTION` tem default `redis` em `config/queue.php`; foi introduzido pela [LUX-194](https://gabhenkar.atlassian.net/browse/LUX-194) |
| Banco de dados | PostgreSQL 17 | Persistência do domínio, mais **cache e sessões** pelos drivers `database` (`CACHE_STORE` e `SESSION_DRIVER`). A fila **não** usa mais o driver `database`: migrou para Redis na LUX-194 |

O BFF Proxy é modelado como container próprio por ser uma fronteira de confiança distinta, ainda que seja implantado junto da Aplicação Web no mesmo processo Next.js. O Worker de fila também é container próprio: é um processo separado, com ciclo de vida próprio, e a diferença entre ele estar de pé ou não é visível para quem espera um convite.

## Decisões de arquitetura visíveis neste nível

**O browser nunca alcança o Laravel.** Toda chamada autenticada passa pelo proxy. O `client_id` e o `client_secret` do Password Grant do Passport ficam apenas no backend (`PASSPORT_PROXY_*`) e nunca são expostos ao frontend.

**O Passport é chamado sem HTTP interno.** O `AuthService` invoca o `AccessTokenController` do Passport diretamente via PSR-7, em vez de fazer uma requisição HTTP para si mesmo — decisão tomada para não depender de resolução de hostname dentro do Docker/Sail. Tokens de acesso expiram em 1 hora; refresh tokens em 7 dias.

**O isolamento entre clínicas é responsabilidade do model, não do controller.** A trait `HasTenantScope` aplica `WHERE clinic_id = ?` em toda query e preenche o `clinic_id` na criação; o middleware `SetPermissionTeamId` define o team do Spatie a cada requisição. Model de negócio sem a trait vaza dados entre tenants.

**A integridade da agenda é garantida pelo banco.** A verificação de conflito em PHP existe para produzir mensagem boa e sugerir horários alternativos; quem impede o overbooking sob concorrência é a exclusion constraint GiST, porque o `FOR UPDATE` da verificação não trava nada quando o horário está livre — não há linha para travar. Antes de chegar à constraint, a gravação é serializada por travas de linha no profissional, na sala e no equipamento, tomadas sempre nessa ordem e também por ausência, manutenção e edição de equipamento. Detalhes em [`06-concorrencia-lock.md`](./06-concorrencia-lock.md).

**O que sai por e-mail sai por fila, não na requisição.** Todos os e-mails transacionais, os disparados por ação de alguém e os das rotinas do teste gratuito e da cobrança, são enfileirados no Redis e entregues por um worker supervisionado, então quem faz o request não espera o provedor. O preço é que **um worker parado é uma falha silenciosa**: nada quebra na tela, o e-mail simplesmente não chega. Por isso existe o `queue:heartbeat-check`. Detalhes em [`09-fila-e-worker.md`](./09-fila-e-worker.md).

**O provedor de e-mail também chama de volta.** A devolução e a reclamação de spam chegam por webhook assinado direto na API, fora do `/v1`, e viram bloqueio de endereço: a partir daí o sistema para de despachar para aquela caixa. Detalhes em [`12-email-transacional.md`](./12-email-transacional.md).

**O gateway de pagamento também chama de volta, e não é acreditado.** A AbacatePay entrega os eventos de pagamento e de assinatura em `POST /api/webhooks/abacatepay`, fora do `/v1`. O segredo na query prova a origem e o HMAC do corpo, a integridade, mas nenhum evento tem efeito sozinho: a API consulta o gateway antes de qualquer efeito (o pagamento, o cancelamento ou, na falha de cobrança, a assinatura). Na outra direção, a API chama o gateway na requisição do owner (checkout, troca, cancelamento) e nas rotinas diárias, e o worker roda os cancelamentos e trocas que saem depois do commit. Detalhes em [`19-assinatura-e-cobranca.md`](./19-assinatura-e-cobranca.md).

**Fotos clínicas nunca são servidas pela API.** Ficam em bucket privado e são entregues por URL assinada com TTL curto, lida direto pelo browser. É dado sensível de saúde sob a LGPD.

## Delimitação

Este diagrama reflete o estado da branch `develop` em **2026-09-03** e cobre os níveis 1 e 2 do C4, como pede o CA 02 da LUX-112. O nível 3 (componente) não está incluído: a decomposição interna da API em Controllers, Services, Repositories e Enums está descrita em prosa em [`01-camadas.md`](./01-camadas.md) e diagramada em [`00-diagramas.md`](./00-diagramas.md).

O renderizador C4 do Mermaid não roteia bem as arestas: alguns rótulos de relacionamento passam por cima das caixas. Optou-se por Mermaid porque o GitHub renderiza nativamente e o CA 02 aceita "PlantUML ou Mermaid" — se em algum momento a legibilidade pesar mais que isso, o mesmo modelo em C4-PlantUML produz um layout melhor, ao custo de precisar de um renderizador externo.

Não há container de infraestrutura de execução em cloud porque **o sistema não está em produção** — o deploy é a [LUX-99](https://gabhenkar.atlassian.net/browse/LUX-99), pendente. Hoje tudo roda via Laravel Sail (Docker) na máquina de desenvolvimento, worker de fila incluído.
