# C4 Nível 2 — Diagrama de Container

> **Destino:** `luxclin-backend/docs/architecture/c4-container.md` (CA 02 da [LUX-112](https://gabhenkar.atlassian.net/browse/LUX-112)).
> Notação C4 em Mermaid, renderizada nativamente pelo GitHub. Nível 1 em [`c4-context.md`](./c4-context.md).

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
        ContainerDb(db, "Banco de dados", "PostgreSQL 17", "Dados, cache, filas e sessões")
    }

    System_Ext(objectstore, "Object storage", "Cloudflare R2, bucket privado")
    System_Ext(smtp, "Servidor de e-mail", "SMTP")

    Rel(staff, web, "Usa")
    Rel(client, web, "Usa o portal")
    Rel(web, bff, "api()")
    Rel(bff, api, "Bearer /api/v1")
    Rel(api, db, "Lê e escreve")
    Rel(api, objectstore, "Grava e assina")
    Rel(web, objectstore, "URL assinada")
    Rel(api, smtp, "Convite")
```

## Containers

| Container | Tecnologia | Responsabilidade |
|---|---|---|
| Aplicação Web | Next.js 15 App Router, React 19, TypeScript strict, Tailwind v4, shadcn/ui | Interface da clínica (`(private)`), páginas públicas (`(public)`) e portal do cliente (`(client)`). Organizada em Feature-Sliced Design: `app` → `features` → `shared`, import só para baixo |
| BFF Proxy | Route handlers do próprio Next.js (`/api/proxy/[...path]`, `/api/auth/refresh-token`) | Fronteira de segurança da sessão. Os tokens ficam em cookies `httpOnly` e nunca chegam ao JavaScript do browser; o handler injeta o `Authorization` server-side e renova o token no 401 |
| API REST | Laravel 12, PHP 8.3 | Todo o domínio: agenda, prontuário, recursos físicos, comissões, LGPD, autenticação. Respostas JSON padronizadas (`{"data": ...}` no sucesso, `{"error", "code", "message", "details"}` no erro) |
| Banco de dados | PostgreSQL 17 | Persistência, mais cache, filas e sessões pelos drivers `database` — decisão de custo: o projeto não usa Redis |

O BFF Proxy é modelado como container próprio por ser uma fronteira de confiança distinta, ainda que seja implantado junto da Aplicação Web no mesmo processo Next.js.

## Decisões de arquitetura visíveis neste nível

**O browser nunca alcança o Laravel.** Toda chamada autenticada passa pelo proxy. O `client_id` e o `client_secret` do Password Grant do Passport ficam apenas no backend (`PASSPORT_PROXY_*`) e nunca são expostos ao frontend.

**O Passport é chamado sem HTTP interno.** O `AuthService` invoca o `AccessTokenController` do Passport diretamente via PSR-7, em vez de fazer uma requisição HTTP para si mesmo — decisão tomada para não depender de resolução de hostname dentro do Docker/Sail. Tokens de acesso expiram em 1 hora; refresh tokens em 7 dias.

**O isolamento entre clínicas é responsabilidade do model, não do controller.** A trait `HasTenantScope` aplica `WHERE clinic_id = ?` em toda query e preenche o `clinic_id` na criação; o middleware `SetPermissionTeamId` define o team do Spatie a cada requisição. Model de negócio sem a trait vaza dados entre tenants.

**A integridade da agenda é garantida pelo banco.** A verificação de conflito em PHP existe para produzir mensagem boa e sugerir horários alternativos; quem impede o overbooking sob concorrência é a exclusion constraint GiST, porque o `FOR UPDATE` da verificação não trava nada quando o horário está livre — não há linha para travar.

**Fotos clínicas nunca são servidas pela API.** Ficam em bucket privado e são entregues por URL assinada com TTL curto, lida direto pelo browser. É dado sensível de saúde sob a LGPD.

## Delimitação

Este diagrama reflete o estado da branch `develop` em 2026-08-05 e cobre os níveis 1 e 2 do C4, como pede o CA 02 da LUX-112. O nível 3 (componente) não está incluído: a decomposição interna da API em Controllers, Services, Repositories e Enums está descrita em prosa em `docs/arquitetura/01-camadas.md` e diagramada em `architecture.md`.

O renderizador C4 do Mermaid não roteia bem as arestas: alguns rótulos de relacionamento passam por cima das caixas. Optou-se por Mermaid porque o GitHub renderiza nativamente e o CA 02 aceita "PlantUML ou Mermaid" — se em algum momento a legibilidade pesar mais que isso, o mesmo modelo em C4-PlantUML produz um layout melhor, ao custo de precisar de um renderizador externo.

Não há container de infraestrutura de execução em cloud porque **o sistema não está em produção** — o deploy é a [LUX-99](https://gabhenkar.atlassian.net/browse/LUX-99), pendente. Hoje tudo roda via Laravel Sail (Docker) na máquina de desenvolvimento.
