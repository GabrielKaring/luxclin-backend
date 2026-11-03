# Arquitetura e Fluxos — Luxclin

Diagramas em [Mermaid](https://mermaid.js.org/), renderizam nativamente no GitHub/GitLab e no VS Code (extensão *Markdown Preview Mermaid Support*).

**Escopo deste documento:** apenas o que já está implementado e coberto por testes em `luxclin-backend` e `luxclin-frontend`. Nada de "planejado" ou "em construção" nos diagramas — o que existe pela metade no código está listado em [Pendências conhecidas](#pendências-conhecidas), no fim do arquivo, cada item com a task do Jira que já tem dono.

**Relação com a documentação existente:** `luxclin-backend/docs/arquitetura/` e `luxclin-frontend/docs/arquitetura/` descrevem as mesmas decisões em prosa. Este arquivo é a camada visual — não substitui aqueles textos, e quando divergir deles, o código na `develop` é a verdade. As views C4 formais que o CA 02 da LUX-112 exige estão em [`10-c4-contexto.md`](./10-c4-contexto.md) e [`11-c4-container.md`](./11-c4-container.md); este documento é o material complementar (nível 3, fluxos de negócio e processo).

**Índice**

- [Parte 1 — Arquitetura](#parte-1--arquitetura) · estrutura: como o sistema é montado
- [Parte 2 — Fluxos de negócio](#parte-2--fluxos-de-negócio) · comportamento: o que o sistema faz
- [Parte 3 — Fluxo de desenvolvimento](#parte-3--fluxo-de-desenvolvimento) · processo: como o sistema é construído
- [Pendências conhecidas](#pendências-conhecidas)

---

# Parte 1 — Arquitetura

## 1.1 Visão geral

```mermaid
graph TB
    subgraph atores["Atores"]
        staff["Equipe da clínica<br/>admin · owner · professional · receptionist"]
        client["Cliente/Paciente<br/>portal"]
    end

    subgraph front["luxclin-frontend — Next.js 15 (:3000)"]
        pages["App Router<br/>(private) · (public) · (client)"]
        bff["BFF Proxy<br/>/api/proxy/[...path]"]
        refresh["/api/auth/refresh-token"]
    end

    subgraph back["luxclin-backend — Laravel 12 / PHP 8.4 (:8000)"]
        api["API REST /api/v1<br/>Passport OAuth2"]
    end

    db[("PostgreSQL 17")]
    storage[("Storage<br/>fotos clínicas")]

    staff --> pages
    client --> pages
    pages -->|"cliente api()"| bff
    pages -.->|"401 → refresh"| refresh
    bff -->|"Bearer injetado<br/>server-side"| api
    refresh --> api
    api --> db
    api --> storage

    classDef fe fill:#dbeafe,stroke:#2563eb,color:#1e3a5f
    classDef be fill:#dcfce7,stroke:#16a34a,color:#14532d
    classDef data fill:#fef3c7,stroke:#d97706,color:#78350f
    class pages,bff,refresh fe
    class api be
    class db,storage data
```

- O browser **nunca** fala direto com o Laravel. Tudo passa pelo proxy BFF, que lê o cookie `httpOnly` e injeta o `Authorization: Bearer`.
- `client_id`/`client_secret` do Password Grant vivem só no backend (`PASSPORT_PROXY_*`).
- Cache e session usam driver `database`; a **fila usa Redis** desde a [LUX-194](https://gabhenkar.atlassian.net/browse/LUX-194), consumida por um worker supervisionado (`queue:work` + `queue:heartbeat-check`). Ver [`09-fila-e-worker.md`](./09-fila-e-worker.md).
- Esta visão é a lógica, com as portas de desenvolvimento. A topologia de produção (nginx na frente, rede interna, GHCR, Actions, R2, backup e Sentry) está em [`11-c4-container.md`](./11-c4-container.md#topologia-de-produção).

## 1.2 Autenticação (Passport Proxy)

```mermaid
sequenceDiagram
    autonumber
    participant B as Browser
    participant N as Next.js (route handler)
    participant L as Laravel /api/v1/auth
    participant P as Passport AccessTokenController
    participant DB as PostgreSQL

    B->>N: POST login (email, senha)
    N->>L: POST /api/v1/auth/login
    L->>L: AuthService monta requisição PSR-7
    L->>P: chamada direta (sem HTTP interno)
    P->>DB: valida credenciais
    P-->>L: access_token (1h) + refresh_token (7d)
    L-->>N: { data: { tokens, user } }
    N-->>B: Set-Cookie httpOnly<br/>access_token · refresh_token

    Note over B,L: Requisição autenticada

    B->>N: GET /api/proxy/api/v1/appointments
    N->>L: + Authorization: Bearer
    L->>L: auth:api → SetPermissionTeamId(clinic_id)
    L->>DB: query já com WHERE clinic_id = ?
    L-->>N: { data: [...] }
    N-->>B: 200

    Note over B,L: Token expirado

    B->>N: GET /api/proxy/...
    N->>L: Bearer expirado
    L-->>N: 401
    N-->>B: 401
    B->>N: POST /api/auth/refresh-token
    N->>L: POST /api/v1/auth/refresh
    L-->>N: novos tokens
    N-->>B: cookies atualizados + retry transparente
```

> O `AuthService` chama o `AccessTokenController` **via PSR-7, sem requisição HTTP interna** — decisão tomada para não depender de resolução de hostname dentro do Docker/Sail.

## 1.3 Backend — camadas e fluxo de request

```mermaid
graph LR
    req(["HTTP /api/v1/..."]) --> mw

    subgraph mw["Middleware"]
        direction TB
        fj["ForceJsonResponse"]
        auth["auth:api (Passport)"]
        team["SetPermissionTeamId<br/>clinic_id = team"]
        role["role: / permission:"]
        fj --> auth --> team --> role
    end

    mw --> ctrl

    subgraph camadas["Camadas da aplicação"]
        direction TB
        ctrl["Controller<br/><i>fino: valida, delega, responde</i>"]
        fr["FormRequest + Rules"]
        pol["Policy"]
        svc["Service<br/><b>toda regra de negócio</b>"]
        enum["Enums<br/>estados de domínio"]
        iface["Repository Interface<br/>Contracts"]
        repo["Repository Eloquent<br/><b>único acesso ao banco</b>"]
        model["Model + HasTenantScope"]
        res["JsonResource / DTO"]

        ctrl -->|valida| fr
        ctrl -->|autoriza| pol
        ctrl --> svc
        svc <--> enum
        svc -->|"injetada via<br/>AppServiceProvider"| iface
        iface -.->|binding| repo
        repo --> model
        ctrl --> res
    end

    model --> db[("PostgreSQL")]
    res --> out(["{ data: ... }"])
    ctrl -.->|exceção| err(["{ error, code, message, details }"])

    classDef strict fill:#fee2e2,stroke:#dc2626,color:#7f1d1d
    class svc,repo strict
```

**Invariantes arquiteturais (quebrar = bug)**

| Regra | Onde vive |
|---|---|
| Controller não tem regra de negócio | `app/Http/Controllers/Api/V1/` |
| Service nunca chama Eloquent | `app/Services/` |
| Só Repository acessa o banco | `app/Repositories/Eloquent/` |
| Todo model de negócio usa `HasTenantScope` | `app/Models/Concerns/` |
| Estado fechado é backed enum, não const string | `app/Enums/` |
| Request/Resource sem regra — extrair `Rule` | `app/Rules/` |

## 1.4 Backend — módulos implementados

```mermaid
graph TB
    subgraph rotas["routes/api/*.php"]
        r_auth["auth.php<br/>login · refresh · logout<br/>set-password · change-password<br/>forgot/reset-password"]
        r_onb["onboarding.php<br/>session · resend<br/>password · profile<br/>clinic · preferences"]
        r_dash["dashboard.php<br/>dashboard · dashboard/activity<br/>dashboard/professional"]
        r_prof["professionals.php<br/>lookup da equipe"]
        r_portal["portal.php<br/>register · register/confirm<br/>appointments · cancel"]
        r_appt["appointments.php<br/>index · store · update<br/>confirm · cancel · check-in<br/>availability · lookups"]
        r_clients["clients.php<br/>CRUD + appointments"]
        r_clinical["clinical.php<br/>records · photos · finalize<br/>addenda · timeline · compare"]
        r_clinic["clinic.php<br/>settings show/update"]
        r_res["resources.php<br/>rooms · equipment · procedures"]
        r_fin["financial.php<br/>commissions · summary · close"]
        r_priv["privacy.php<br/>requests · export · anonymize"]
    end

    subgraph services["app/Services/"]
        s_auth["Auth/<br/>AuthService · PortalRegistrationService<br/>LoginLock · LoginThrottle · LoginAudit<br/>PasswordReset · PasswordChange<br/>OAuthCleanupSignal"]
        s_onb["Clinic/<br/>ClinicProvisioningService<br/>ClinicOnboardingService<br/>OnboardingInvitationIssuer"]
        s_dash["Dashboard/<br/>DashboardService<br/>DashboardActivityService<br/>ProfessionalDashboardService"]
        s_queue["Queue/<br/>WorkerHeartbeatService"]
        s_user["User/UserService"]
        s_appt["Appointment/<br/>AppointmentService<br/>SchedulingService<br/>TimeRules · Plan · ReviewFlagging<br/>OnlineBookingRules<br/>ProcedureRoomCompatibility<br/>LookupService"]
        s_client["Client/ClientService"]
        s_clinical["Clinical/<br/>ClinicalRecordService<br/>PhotoStorageService"]
        s_clinic["Clinic/ClinicSettingsService"]
        s_res["Resource/<br/>RoomService<br/>EquipmentService<br/>ProcedureService"]
        s_fin["Financial/<br/>CommissionService<br/>FinancialReportService<br/>FinancialExportService"]
        s_priv["Privacy/DataSubjectRequestService"]
    end

    repos["app/Repositories/<br/>Contract → Eloquent<br/><br/>User · Client · Clinic<br/>ClinicBusinessHour · Appointment<br/>ClinicalRecord · Room · Equipment<br/>Procedure · Commission<br/>DataSubjectRequest"]

    r_auth --> s_auth
    r_auth --> s_user
    r_onb --> s_onb
    r_dash --> s_dash
    r_prof --> s_appt
    r_portal --> s_auth
    r_portal --> s_appt
    r_appt --> s_appt
    r_clients --> s_client
    r_clinical --> s_clinical
    r_clinic --> s_clinic
    r_res --> s_res
    r_fin --> s_fin
    r_priv --> s_priv

    s_auth --> repos
    s_onb --> repos
    s_dash --> repos
    s_user --> repos
    s_appt --> repos
    s_client --> repos
    s_clinical --> repos
    s_clinic --> repos
    s_res --> repos
    s_fin --> repos
    s_priv --> repos

    repos --> db[("PostgreSQL 17")]
```

## 1.5 Frontend — Feature-Sliced Design

```mermaid
graph TB
    subgraph L1["app/ — camada superior"]
        priv["(private)/<br/>dashboard · appointments<br/>patients · patients/[id]<br/>patients/[id]/records<br/>professionals · procedures<br/>rooms · equipment<br/>financial · settings"]
        pub["(public)/<br/>landing · login<br/>register · set-password"]
        cli["(client)/<br/>portal · portal/privacy"]
        apiroutes["api/<br/>proxy/[...path]<br/>auth/refresh-token"]
    end

    subgraph L2["features/ — um slice por domínio (❌ sem import cross-feature)"]
        f["appointments · auth · patients<br/>professionals · procedures · rooms<br/>equipment · financial · dashboard<br/>medical-records · clinic-settings<br/>client-privacy · users · landing"]
        fint["estrutura de cada slice:<br/>components/ · hooks/ (TanStack Query)<br/>schemas/ (Zod) · actions/ · lib/"]
        f --- fint
    end

    subgraph L3["shared/ — camada inferior (❌ nunca importa features ou app)"]
        sapi["api/<br/>client.ts (api()) · server.ts<br/>parseApiError · parseFieldErrors · lookups"]
        sui["ui/<br/>primitives (shadcn) · components · layout"]
        slib["lib/ (session, cn)"]
        sstore["stores/ (Zustand)"]
        sprov["providers/"]
        stypes["types/"]
    end

    L1 ==>|pode importar| L2
    L2 ==>|pode importar| L3
    L1 ==>|pode importar| L3

    classDef top fill:#ede9fe,stroke:#7c3aed,color:#2e1065
    classDef mid fill:#dbeafe,stroke:#2563eb,color:#1e3a5f
    classDef bot fill:#dcfce7,stroke:#16a34a,color:#14532d
    class priv,pub,cli,apiroutes top
    class f,fint mid
    class sapi,sui,slib,sstore,sprov,stypes bot
```

**Regras obrigatórias**

- `app` → pode importar `features` e `shared`.
- `features/<slice>` → **somente** `shared`. Nunca outro slice.
- `shared` → não importa nada acima.
- Lógica compartilhada entre features sobe para `shared/`.
- Componente de feature: máximo 220 linhas.
- Nunca `fetch` direto — sempre o cliente `api()`.

## 1.6 Frontend — fluxo de dados de uma tela

```mermaid
graph LR
    page["app/(private)/appointments/page.tsx"] --> view["AgendaView<br/>AgendaToolbar · AgendaGrid"]
    view --> hook["hooks/useAppointments.ts<br/>TanStack Query v5"]
    view --> drawer["NewAppointmentDrawer<br/>EditAppointmentDrawer"]
    drawer --> rhf["React Hook Form"]
    rhf --> zod["schemas/index.ts (Zod)"]
    drawer --> hook
    hook --> apic["shared/api → api()"]
    apic --> proxy["/api/proxy/api/v1/appointments"]
    proxy --> laravel["Laravel API"]

    hook -.->|"invalidateQueries<br/>após mutation"| hook
    apic -.->|"401 → refresh + retry"| refresh["/api/auth/refresh-token"]
    apic --> err["lib/errors.ts<br/>parseFieldErrors"]
    err --> rhf

    classDef fe fill:#dbeafe,stroke:#2563eb,color:#1e3a5f
    class page,view,hook,drawer,rhf,zod,apic fe
```

## 1.7 Modelo de dados

```mermaid
erDiagram
    CLINIC ||--o{ USER : "tem"
    CLINIC ||--o{ CLINIC_BUSINESS_HOUR : "grade semanal"
    CLINIC ||--o{ PROCEDURE : "oferece"
    CLINIC ||--o{ APPOINTMENT : "agenda"
    CLINIC ||--o{ COMMISSION : "apura"

    USER ||--o{ APPOINTMENT : "client_id"
    USER ||--o{ APPOINTMENT : "professional_id"
    USER }o--o{ PROCEDURE : "procedure_professional"
    USER ||--o{ CLINICAL_RECORD : "client_id / professional_id"
    USER ||--o{ COMMISSION : "professional_id"
    USER ||--o{ DATA_SUBJECT_REQUEST : "client_id / executed_by"

    PROCEDURE }o--o{ EQUIPMENT : "procedure_equipment"
    PROCEDURE ||--o{ APPOINTMENT : "procedimento agendado"
    PROCEDURE ||--o{ COMMISSION : "base de cálculo"

    ROOM ||--o{ EQUIPMENT : "aloja"
    ROOM ||--o{ APPOINTMENT : "reserva de sala"
    APPOINTMENT ||--o{ APPOINTMENT_EQUIPMENT : "equipamentos reservados"
    EQUIPMENT ||--o{ APPOINTMENT_EQUIPMENT : "reserva de equipamento"

    APPOINTMENT ||--o| COMMISSION : "gera"
    APPOINTMENT ||--o| CLINICAL_RECORD : "atendimento"
    CLINICAL_RECORD ||--o{ CLINICAL_RECORD_PHOTO : "fotos before/after"
    CLINICAL_RECORD ||--o{ CLINICAL_RECORD_ADDENDUM : "adendos"

    CLINIC {
        uuid id PK
        string name
        string phone
        string timezone
    }
    CLINIC_BUSINESS_HOUR {
        uuid id PK
        uuid clinic_id FK
        tinyint weekday "único por clínica"
        bool is_open
        time opening_time
        time closing_time
    }
    USER {
        uuid id PK
        uuid clinic_id FK
        string name
        string email
        string cpf
        string phone
        bool is_active
        timestamp email_verified_at
        timestamp anonymized_at
    }
    PROCEDURE {
        uuid id PK
        uuid clinic_id FK
        string name
        int duration_minutes
        decimal price
        string commission_type
        decimal commission_value
        bool room_required
        bool is_active
    }
    APPOINTMENT {
        uuid id PK
        uuid clinic_id FK
        uuid client_id FK
        uuid professional_id FK
        uuid procedure_id FK
        uuid room_id FK
        enum status
        timestamp starts_at
        timestamp ends_at
        decimal price
        timestamp cancelled_at
        string cancellation_reason
        bool late_cancellation
    }
    APPOINTMENT_EQUIPMENT {
        uuid appointment_id PK, FK
        uuid equipment_id PK, FK
        timestamp starts_at "copiado do agendamento"
        timestamp ends_at "copiado do agendamento"
        bool occupies_agenda "status e exclusão do agendamento"
    }
    CLINICAL_RECORD {
        uuid id PK
        uuid appointment_id FK "único por atendimento"
        uuid client_id FK
        uuid professional_id FK
        text notes
        jsonb skin_observations
        jsonb applied_products
        string status "draft | finalized"
        timestamp finalized_at
    }
    CLINICAL_RECORD_PHOTO {
        uuid id PK
        uuid clinical_record_id FK
        string type "before | after"
        string disk
        string path
        string thumbnail_path
    }
    CLINICAL_RECORD_ADDENDUM {
        uuid id PK
        uuid clinical_record_id FK
        uuid author_id FK
        text notes
    }
    COMMISSION {
        uuid id PK
        uuid appointment_id FK
        uuid professional_id FK
        uuid procedure_id FK
        string commission_type
        decimal commission_value
        decimal price
        decimal amount
        string period "YYYY-MM"
        string status "open | closed"
    }
    DATA_SUBJECT_REQUEST {
        uuid id PK
        uuid client_id FK
        uuid executed_by FK
        string type "export | deletion"
        string status "pending | completed"
    }
```

**Defesas no próprio banco**

- `appointments` tem **exclusion constraint** de sobreposição de profissional e de sala, e `appointment_equipment` tem a de cada equipamento reservado (`appointment_equipment_no_overlap`): nenhum dos três pode ser reservado em horários que se cruzam. A regra também existe em PHP (`AppointmentSchedulingService`), mas o banco é quem garante sob concorrência. Como a EXCLUDE não aceita subquery, `appointment_equipment` replica o período e a ocupação do agendamento (`occupies_agenda`, falso para cancelado, falta ou excluído), e o `AppointmentRepository` mantém a cópia em toda escrita de horário ou status.
- `clinical_records` tem índice único por `appointment_id` — um prontuário por atendimento.
- `clinic_business_hours` tem único por `(clinic_id, weekday)`.

## 1.8 Ciclo de vida do agendamento

```mermaid
stateDiagram-v2
    [*] --> pending : criado

    pending --> confirmed : PATCH /confirm
    pending --> in_progress : PATCH /check-in
    pending --> cancelled : PATCH /cancel

    confirmed --> in_progress : PATCH /check-in
    confirmed --> cancelled : PATCH /cancel

    in_progress --> completed : prontuário finalizado

    completed --> [*]
    cancelled --> [*]

    note right of pending
        isOpen() = true → aceita edição
        occupiesAgenda() = true
    end note

    note right of in_progress
        allowsClinicalRecord() = true
        prontuário só abre daqui em diante
    end note

    note right of cancelled
        occupiesAgenda() = false
        libera o horário na agenda
    end note
```

| Transição | Gatilho | Guarda do enum |
|---|---|---|
| `pending → confirmed` | `PATCH /appointments/{id}/confirm` | `isConfirmable()` |
| `pending·confirmed → in_progress` | `PATCH /appointments/{id}/check-in` | `isCheckInable()` |
| `pending·confirmed → cancelled` | `PATCH /appointments/{id}/cancel` | `isCancellable()` |
| `in_progress → completed` | `POST /records/{record}/finalize` (`ClinicalRecordService`) | `allowsClinicalRecord()` |

Regras derivadas do estado vivem como métodos do enum `App\Enums\AppointmentStatus` — `isOpen`, `isConfirmable`, `isCancellable`, `isCheckInable`, `allowsClinicalRecord`, `occupiesAgenda`. Os `match` não têm braço `default`, então adicionar um case novo quebra em todo ponto que precisa decidir.

Reagendar (`PUT`) um agendamento para outro horário **volta o status para `pending`** — a confirmação anterior valia para o horário antigo.

**Vocabulário divergente entre back e front:** o `mapStatus()` de `features/appointments/lib/normalize.ts` traduz `pending` da API para **`scheduled`** no modelo de UI; os outros cinco valores passam intactos. Portanto `scheduled` na grade, na legenda e no `LuxStatusBadge` é o `pending` do backend. Ao ler o código de tela, esse é o mapeamento a ter em mente.

## 1.9 Multi-tenancy

```mermaid
graph TB
    req(["Request autenticada"]) --> guard["Guard api (Passport) → usuário"]
    guard --> mw["SetPermissionTeamId<br/>setPermissionsTeamId(user.clinic_id)"]

    mw --> perm["Spatie Permission<br/>roles e permissions vinculados<br/>ao team = clinic_id"]
    mw --> scope["HasTenantScope<br/>global scope no model"]

    perm --> gate{"permission:* do catálogo<br/>role:client no portal e no titular, role:owner no onboarding"}
    scope --> q["toda query: WHERE clinic_id = ?<br/>toda criação: clinic_id preenchido"]

    q --> db[("PostgreSQL")]

    roles["Papéis de equipe por clínica: owner · admin<br/>professional · receptionist<br/>client global · catálogo PermissionName"] -.-> perm

    classDef risk fill:#fee2e2,stroke:#dc2626,color:#7f1d1d
    class scope,q risk
```

Model de negócio sem `HasTenantScope` vaza dados entre clínicas. Em teste é obrigatório chamar `app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id)` antes de atribuir roles.

---

# Parte 2 — Fluxos de negócio

Um fluxograma por módulo já finalizado. Todos refletem o comportamento real do código, incluindo as validações e os caminhos de erro.

## 2.1 Convite e primeiro acesso da equipe

```mermaid
flowchart TD
    A(["Quem tem users.manage"]) --> B["POST /api/v1/users<br/>nome · e-mail · papel"]
    B --> C{"E-mail já existe<br/>na base, mesmo<br/>soft-deleted?"}
    C -->|Sim| D["422 VALIDATION_ERROR<br/>'E-mail já está em uso.'"]
    C -->|Não| E["Transação:<br/>cria usuário com senha aleatória<br/>email_verified_at = null<br/>clinic_id do ator"]
    E --> F["assignRole no team da clínica"]
    F --> G["Password broker 'invites'<br/>gera token"]
    G --> H["InviteUserNotification<br/>e-mail com link"]
    H --> I(["Convidado abre<br/>/set-password?token&email"])
    I --> J["POST /api/v1/auth/set-password<br/>senha confirmada, mínimo 8"]
    J --> K{"Token válido<br/>e não expirado?"}
    K -->|Não| L["422 'Link inválido ou expirado.<br/>Solicite um novo convite.'"]
    K -->|Sim| M["Grava hash da senha<br/>email_verified_at = now()"]
    M --> N(["Login liberado"])

    classDef ok fill:#dcfce7,stroke:#16a34a,color:#14532d
    classDef bad fill:#fee2e2,stroke:#dc2626,color:#7f1d1d
    class N,M ok
    class D,L bad
```

## 2.2 Pré-requisitos do agendamento (cadastros)

A agenda só funciona depois desta cadeia. Cada passo é um CRUD em `/rooms`, `/equipment` e `/procedures`, restritos a `resources.manage` (salas e equipamentos) e `settings.manage-services` (procedimentos).

```mermaid
flowchart LR
    A["Configurar clínica<br/>PUT /clinic/settings<br/>timezone + grade semanal"] --> B["Cadastrar salas<br/>POST /rooms"]
    B --> C["Cadastrar equipamentos<br/>POST /equipment<br/>vinculados a uma sala"]
    C --> D["Cadastrar procedimento<br/>POST /procedures<br/>duração · preço<br/>tipo e valor de comissão"]
    D --> E["Vincular equipamento<br/>que o procedimento exige"]
    D --> F["Vincular profissionais<br/>habilitados<br/>procedure_professional"]
    E --> G(["Procedimento agendável"])
    F --> G

    H["Cadastrar pacientes<br/>POST /clients"] --> G

    classDef ok fill:#dcfce7,stroke:#16a34a,color:#14532d
    class G ok
```

Nome de sala, equipamento e procedimento é **único por clínica** (`UniqueNameInClinic`). Todo id referenciado é validado como pertencente à clínica ativa (`BelongsToClinic`, `ExistsInClinic`).

Sala e equipamento têm cada um a sua leitura de ocupação do dia, `GET /rooms/occupancy` e `GET /equipment/occupancy`, sob `resources.manage` e sem `plan.module` (são do Essencial). As duas usam a mesma conta do `OccupancyService`: minuto reservado por agendamento que ocupa a agenda, recortado na janela de funcionamento do dia, sobre a janela × recursos **ativos**; a taxa vem nula em dia fechado. A sala inativa não aparece; o equipamento inativo aparece com `status: inactive`, sem taxa e fora do denominador. O `status` do equipamento (`EquipmentOccupancyStatus`) segue a precedência `inactive` › `maintenance` › `in_use` › `free`, e o `maintenance_upcoming` dele conta só as janelas de manutenção de equipamento, enquanto o das salas conta as de sala e de equipamento.

## 2.3 Agendar pela recepção

O fluxo central do sistema. A ordem das validações em `AppointmentSchedulingService::plan()` é intencional: é ela que define qual campo recebe o erro quando o payload tem mais de um problema.

```mermaid
flowchart TD
    A(["Recepção abre a agenda"]) --> B["Escolhe procedimento"]
    B --> C["GET /procedures/{id}/professionals<br/>só habilitados"]
    B --> D["GET /procedures/{id}/rooms<br/>salas que atendem a todos<br/>os equipamentos"]
    C --> E["Escolhe profissional e sala"]
    D --> E
    E --> F["GET /appointments/availability<br/>slots de 30 min do dia"]
    F --> G["Escolhe horário"]
    G --> H["POST /appointments"]

    H --> V1{"Procedimento existe<br/>e está ativo?"}
    V1 -->|Não| E1["422 procedure_id"]
    V1 -->|Sim| V2{"Sala existe<br/>e está ativa?"}
    V2 -->|Não| E2["422 room_id"]
    V2 -->|Sim| V3{"Antecedência<br/>mínima respeitada?"}
    V3 -->|Não| E3["422 starts_at"]
    V3 -->|Sim| V4{"Início e fim dentro<br/>da janela do dia<br/>na grade semanal?"}
    V4 -->|Não| E4["422 starts_at<br/>fim calculado pela<br/>duração do procedimento"]
    V4 -->|Sim| V5{"Profissional habilitado<br/>no procedimento?"}
    V5 -->|Não| E5["422 professional_id"]
    V5 -->|Sim| V5b{"Sala atende a todos<br/>os equipamentos?"}
    V5b -->|Não| E6["422 room_id<br/>nomeia o equipamento"]

    V5b -->|Sim| T["Transação:<br/>verifica profissional, sala<br/>e equipamentos no intervalo"]
    T --> V6{"Algum recurso<br/>ocupado?"}
    V6 -->|Sim| S["409 RESOURCE_CONFLICT<br/>diz qual recurso, o nome<br/>e o horário de quem o ocupa<br/>+ até 3 horários alternativos<br/>na mesma sala"]
    S --> G
    V6 -->|Não| P["INSERT status = pending"]
    P --> V7{"Exclusion constraint<br/>do Postgres violada<br/>por concorrência?"}
    V7 -->|Sim| S
    V7 -->|Não| OK(["201 agendamento criado<br/>status = pending"])

    classDef ok fill:#dcfce7,stroke:#16a34a,color:#14532d
    classDef bad fill:#fee2e2,stroke:#dc2626,color:#7f1d1d
    classDef warn fill:#fef3c7,stroke:#d97706,color:#78350f
    class OK,P ok
    class E1,E2,E3,E4,E5,E6 bad
    class S,T warn
```

> A verificação prévia em PHP existe para dar **mensagem boa e sugestões**. Quem garante a integridade sob concorrência é a exclusion constraint do Postgres — o `FOR UPDATE` da verificação não trava nada quando o horário está livre, porque não existe linha para travar. Antes disso, a gravação trava as linhas do profissional, da sala e dos equipamentos (por id crescente), sempre nessa ordem, e ausência, manutenção e edição de equipamento travam as mesmas linhas: quem chega depois espera e lê o que o primeiro gravou, e a constraint fica como rede. Ver [Concorrência e lock pessimista](./06-concorrencia-lock.md).

## 2.4 Reagendar e editar

```mermaid
flowchart TD
    A(["PUT /appointments/{id}"]) --> B{"Status ainda<br/>em aberto?<br/>isOpen()"}
    B -->|Não| C["422 com o motivo exato:<br/>em atendimento · concluído · cancelado"]
    B -->|Sim| D{"Horário atual<br/>já passou?"}
    D -->|Sim| E["422 'Agendamento que já<br/>ocorreu não pode ser editado.'"]
    D -->|Não| F{"starts_at foi<br/>alterado?"}
    F -->|Não| G["Dispensa a antecedência mínima<br/>corrigir observação na última hora<br/>não deve ser recusado"]
    F -->|Sim| H["Exige antecedência mínima"]
    G --> I["Revalida janela do dia<br/>procedimento mais longo pode<br/>estourar o fechamento"]
    H --> I
    I --> J["Verifica os três recursos<br/>ignorando o próprio agendamento"]
    J --> K{"Conflito?"}
    K -->|Sim| L["409 + sugestões"]
    K -->|Não| M{"Foi reagendado?"}
    M -->|Sim| N(["Atualiza e volta<br/>status para pending"])
    M -->|Não| O(["Atualiza preservando<br/>o status atual"])

    classDef ok fill:#dcfce7,stroke:#16a34a,color:#14532d
    classDef bad fill:#fee2e2,stroke:#dc2626,color:#7f1d1d
    class N,O ok
    class C,E,L bad
```

## 2.5 Confirmar, cancelar e iniciar atendimento

```mermaid
flowchart LR
    subgraph confirm["PATCH /confirm — appointments.edit"]
        C1(["pending"]) --> C2{"isConfirmable()"}
        C2 -->|Não| C3["422 'Apenas agendamentos<br/>pendentes podem<br/>ser confirmados.'"]
        C2 -->|Sim| C4(["confirmed"])
    end

    subgraph cancel["PATCH /cancel — appointments.edit"]
        D1(["pending ou confirmed<br/>+ motivo obrigatório"]) --> D2{"isCancellable()"}
        D2 -->|Não| D3["422"]
        D2 -->|Sim| D4["cancelled_at = now()<br/>cancellation_reason<br/>late_cancellation = faltam<br/>menos de 2 h"]
        D4 --> D5(["cancelled<br/>libera o horário"])
    end

    subgraph checkin["PATCH /check-in — appointments.check-in"]
        E1(["pending ou confirmed"]) --> E5{"tem appointments.view-all<br/>ou é o profissional<br/>do agendamento?"}
        E5 -->|Não| E6["404 NOT_FOUND"]
        E5 -->|Sim| E2{"isCheckInable()"}
        E2 -->|Não| E3["422"]
        E2 -->|Sim| E4(["in_progress<br/>habilita o prontuário"])
    end

    classDef ok fill:#dcfce7,stroke:#16a34a,color:#14532d
    classDef bad fill:#fee2e2,stroke:#dc2626,color:#7f1d1d
    class C4,D5,E4 ok
    class C3,D3,E3,E6 bad
```

**Quanto disso chega à tela:** o `AppointmentDetailsDrawer` expõe **cancelar** (com motivo obrigatório) e **check-in**. O `PATCH /confirm` existe na API e tem teste, mas **não tem botão na agenda** — é a LUX-166, ainda pendente, que entrega confirmar e marcar falta na mesma tela.

## 2.6 Atendimento e prontuário

```mermaid
flowchart TD
    A(["Agendamento em in_progress"]) --> B["POST /appointments/{id}/records<br/>permission: medical-records.create"]
    B --> V1{"Ator tem medical-records.full-access<br/>ou é o profissional<br/>do atendimento?"}
    V1 -->|Não| E1["404 'Recurso não encontrado.'<br/>não revela existência"]
    V1 -->|Sim| V2{"allowsClinicalRecord()<br/>in_progress ou completed?"}
    V2 -->|Não| E2["422 'O prontuário só pode ser<br/>criado com o atendimento em<br/>andamento ou concluído.'"]
    V2 -->|Sim| V3{"Atendimento já<br/>tem prontuário?"}
    V3 -->|"Sim, rascunho"| E3["409 'edite o registro existente'"]
    V3 -->|"Sim, finalizado"| E4["409 'adicione um adendo'"]
    V3 -->|Não| C(["Prontuário status = draft<br/>evolução pode ficar em branco"])

    C --> D["PUT /records/{id}<br/>notas · observações de pele<br/>produtos aplicados"]
    C --> F["POST .../photos<br/>lote before/after"]
    F --> F1{"Algum arquivo<br/>falhou?"}
    F1 -->|Sim| F2["Reverte o banco e apaga<br/>do storage o que já subiu<br/>lote é atômico"]
    F1 -->|Não| F3["Fotos + thumbnails gravadas"]

    D --> G["POST /records/{id}/finalize"]
    F3 --> G
    G --> V4{"Evolução<br/>registrada?"}
    V4 -->|Não| E5["422 'Registre a evolução<br/>da sessão antes de finalizar.'"]
    V4 -->|Sim| H["Transação:<br/>status = finalized<br/>finalized_at = now()"]
    H --> I(["Agendamento → completed"])
    I --> J["Prontuário imutável"]
    J --> K["POST /records/{id}/addenda<br/>única forma de complementar"]

    D -.->|"em finalized"| L["409 'Prontuário finalizado<br/>é imutável; adicione um adendo.'"]
    F -.->|"em finalized"| L
    K -.->|"em draft"| M["422 'Adendos só podem ser<br/>adicionados a prontuários<br/>finalizados.'"]

    classDef ok fill:#dcfce7,stroke:#16a34a,color:#14532d
    classDef bad fill:#fee2e2,stroke:#dc2626,color:#7f1d1d
    classDef warn fill:#fef3c7,stroke:#d97706,color:#78350f
    class C,F3,I,J ok
    class E1,E2,E3,E4,E5,L,M bad
    class F2,H warn
```

## 2.7 Histórico clínico e comparação de sessões

```mermaid
flowchart TD
    A(["Profissional abre<br/>/patients/{id}/records"]) --> B{"Cliente é da mesma clínica<br/>e tem papel client?"}
    B -->|Não| C["404 'Recurso não encontrado.'"]
    B -->|Sim| D{"Ator tem<br/>medical-records.full-access?"}
    D -->|Sim| F["Acesso irrestrito"]
    D -->|Não| E{"Profissional já<br/>atendeu este cliente?"}
    E -->|Não| C
    E -->|Sim| F

    F --> G["GET /clients/{id}/timeline<br/>paginado, 15 por página"]
    G --> H["Histórico completo,<br/>inclusive de colegas:<br/>quem atende hoje precisa da<br/>sessão anterior para não repetir<br/>ativo nem ignorar reação"]
    H --> I["Seleciona duas sessões"]
    I --> J["GET /clients/{id}/compare"]
    J --> K{"As duas sessões<br/>pertencem a este cliente?"}
    K -->|Não| L["404 — sessão de outro cliente é<br/>indistinguível de inexistente"]
    K -->|Sim| M(["Modal lado a lado<br/>fotos separadas em<br/>before e after"])

    N["Escrita continua restrita ao autor<br/>leitura é compartilhada"] -.- H

    classDef ok fill:#dcfce7,stroke:#16a34a,color:#14532d
    classDef bad fill:#fee2e2,stroke:#dc2626,color:#7f1d1d
    class M,F ok
    class C,L bad
```

## 2.8 Portal do cliente

```mermaid
flowchart TD
    A(["Cliente acessa /register/patient?clinic=uuid"]) --> B["POST /api/v1/portal/register<br/>público, sem senha<br/>nome · cpf · e-mail · telefone · clinic_id"]
    B --> B1["202 igual para todo endereço<br/>job ProcessPortalRegistration"]
    B1 --> B2{"E-mail já tem conta?<br/>inclui removida"}
    B2 -->|Sim| B3(["E-mail: entre pelo login<br/>ou recupere a senha"])
    B2 -->|Não| B4["Intenção por clínica e e-mail<br/>48h · e-mail com link<br/>/register/patient/confirm"]
    B4 --> B5["POST /api/v1/portal/register/confirm<br/>token · senha"]
    B5 --> B6{"Intenção no prazo, e-mail ainda sem conta<br/>e clínica aceitando cadastro?"}
    B6 -->|Não| R(["422 em token<br/>recusa única"])
    B6 -->|Sim| C{"CPF já existe<br/>nesta clínica?"}
    C -->|Sim, sem acesso| D["Atualiza e-mail, senha e telefone<br/>paciente já cadastrado<br/>pela recepção assume a conta"]
    C -->|Sim, com acesso| R
    C -->|Não| E["Cria usuário"]
    D --> F["assignRole('client')<br/>se ainda não tem"]
    E --> F
    F --> G["Login automático<br/>via AuthService"]
    G --> H(["Portal /portal<br/>role: client"])

    H --> I["GET /portal/appointments<br/>só os próprios"]
    H --> J["POST /portal/appointments<br/>mesmas regras de recurso<br/>e janela da recepção"]
    H --> K["PATCH /portal/appointments/{id}/cancel"]
    H --> L["/portal/privacy<br/>solicitações LGPD"]

    classDef ok fill:#dcfce7,stroke:#16a34a,color:#14532d
    class H ok
```

## 2.9 LGPD — solicitações do titular

```mermaid
flowchart TD
    subgraph titular["Titular — role: client"]
        A(["/portal/privacy"]) --> B["POST /privacy/requests<br/>type: export ou deletion"]
        B --> C(["status = pending"])
        C --> D["GET /privacy/requests<br/>só as próprias"]
    end

    subgraph staff["Quem tem privacy.manage"]
        R["POST /privacy/requests/clients/{client}<br/>pedido que chegou por fora do sistema<br/>type + channel + notes opcional"]
        R --> R1{"Titular é cliente<br/>desta clínica?"}
        R1 -->|Não| R2["404"]
        R1 -->|Sim| R3{"Já anonimizado?"}
        R3 -->|Sim| R4["409 paciente já anonimizado<br/>qualquer tipo, nada gravado"]
        R3 -->|Não| R5{"Pendente do<br/>mesmo tipo?"}
        R5 -->|Sim| R6["409 pendente duplicada"]
        R5 -->|Não| R7(["status = pending<br/>origin = clinic<br/>registered_by = ator"])

        E["GET /privacy/requests/clients/{client}<br/>valida que o titular é cliente<br/>desta clínica antes de listar"]
        E --> F{"Tipo da solicitação"}

        F -->|export| G["POST /{id}/export"]
        G --> G1{"Tipo confere e<br/>ainda não executada?"}
        G1 -->|Não| G2["422 tipo divergente<br/>ou 409 já executada"]
        G1 -->|Sim| G3["Reúne todos os prontuários<br/>do titular"]
        G3 --> G4(["status = completed<br/>executed_by = ator"])

        F -->|deletion| H["POST /{id}/anonymize"]
        H --> H1{"Tipo confere e<br/>ainda não executada?"}
        H1 -->|Não| G2
        H1 -->|Sim| H2["Transação:<br/>apaga linhas das fotos<br/>+ anonimiza PII do cliente<br/>anonymized_at = now()<br/>+ revoga access e refresh tokens"]
        H2 --> H3["Após o commit:<br/>remove binários do storage"]
        H3 --> H4(["status = completed"])
    end

    C --> E
    R7 --> E
    I["Registros clínicos são preservados<br/>retenção legal — sem hard delete"] -.- H2
    J["Binários fora da transação:<br/>storage não é transacional.<br/>O resíduo aceitável é arquivo órfão,<br/>nunca linha apontando para<br/>arquivo apagado"] -.- H3

    classDef ok fill:#dcfce7,stroke:#16a34a,color:#14532d
    classDef bad fill:#fee2e2,stroke:#dc2626,color:#7f1d1d
    classDef warn fill:#fef3c7,stroke:#d97706,color:#78350f
    class G4,H4,R7 ok
    class G2,R2,R4,R6 bad
    class H2,H3 warn
```

## 2.10 Financeiro — comissões

```mermaid
flowchart TD
    A(["Quem tem financial.view-reports<br/>em /financial"]) --> B["GET /commissions<br/>filtro por profissional e período"]
    A --> C["GET /financial/summary?period=YYYY-MM"]
    C --> C1["Receita bruta = soma de price<br/>Comissões = soma de amount<br/>Lucro líquido = bruta − comissões"]

    A --> D["POST /commissions/close<br/>period = YYYY-MM"]
    D --> E{"Período já<br/>fechado?"}
    E -->|Sim| F["409 'Period already closed'"]
    E -->|Não| G{"Existe comissão<br/>aberta no período?"}
    G -->|Não| H["422 'No completed appointments<br/>in this period'"]
    G -->|Sim| I["Marca todas como closed"]
    I --> J(["Retorna total de comissões,<br/>valor somado e<br/>número de profissionais"])

    K["Cálculo: percentage → price × valor/100<br/>fixed → valor fixo<br/>CommissionService::calculate"] -.- C1

    classDef ok fill:#dcfce7,stroke:#16a34a,color:#14532d
    classDef bad fill:#fee2e2,stroke:#dc2626,color:#7f1d1d
    class J ok
    class F,H bad
```

> ⚠️ O que está desenhado aqui é o que a API expõe hoje. **A criação da linha de comissão não está ligada ao fluxo do atendimento**, então em uso real a tabela está sempre vazia: o `summary` devolve zeros e o `close` sempre cai no 422 de "no completed appointments". Ligação absorvida pela LUX-164 — ver [Pendências conhecidas](#pendências-conhecidas).

---

# Parte 3 — Fluxo de desenvolvimento

## 3.1 Ritual de uma task

```mermaid
flowchart TD
    A(["Task selecionada no Jira"]) --> B["Intake: lê critérios de aceite,<br/>confere sprint e fila de merge,<br/>questiona o que estiver ambíguo"]
    B --> C{"Entendimento<br/>alinhado?"}
    C -->|Não| B
    C -->|Sim| D["Jira → Em andamento"]
    D --> E["develop sincronizada<br/>git switch -c feat/lux-NNN-slug"]
    E --> F["/luxclin:implement"]
    F --> G["/luxclin:gates<br/>review e QA em paralelo"]
    G --> H{"Achados?"}
    H -->|Sim| I["/luxclin:fix"]
    I --> G
    H -->|Não| K["sail bin pint<br/>repo inteiro, não só --dirty"]
    K --> L["/luxclin:done"]
    L --> M["Comenta as decisões no Jira"]
    M --> N["Abre PR: O que foi feito /<br/>Como testar / Observações"]
    N --> O["CI"]
    O --> P{"CI verde?"}
    P -->|Não| F
    P -->|Sim| Q["Merge na develop"]
    Q --> R["Validação CA a CA"]
    R --> S{"Todos os critérios<br/>atendidos?"}
    S -->|Não| F
    S -->|Sim| T(["Jira → Concluído"])

    U["Doc divergindo do código?<br/>A correção entra no MESMO diff.<br/>Código na develop é a verdade."] -.- G
    V["Edição manual depois do gate<br/>exige revalidar pint --test"] -.- K

    classDef ok fill:#dcfce7,stroke:#16a34a,color:#14532d
    classDef gate fill:#ede9fe,stroke:#7c3aed,color:#2e1065
    class T ok
    class G,K gate
```

O ritual (comandos, agentes de review e QA, estado da tarefa e a trava de conclusão) vem do plugin de
workflow do Luxclin, versionado no repositório dele, e não de arquivos deste repositório. Os gates de
review e QA rodam em paralelo, cada um num subagente próprio; a mudança de processo é feita no plugin.

## 3.2 Branches e proteções

```mermaid
---
config:
  gitGraph:
    mainBranchName: develop
---
gitGraph
    commit id: "task anterior"
    branch feat/lux-157
    checkout feat/lux-157
    commit id: "implementação"
    commit id: "ajustes do /review"
    commit id: "ajustes do /qa"
    checkout develop
    merge feat/lux-157 id: "PR aprovada + CI verde"
    commit id: "próxima task"
```

- Base de toda feature: `develop`. Nomenclatura `feat/lux-NNN-slug`.
- CI dispara em `push` e `pull_request` para `main` e `develop`.
- **No frontend**, a proteção da `develop` exige `Lint + Typecheck`, `Build` e o contexto **`E2E (Playwright)`** — por isso existe o job agregador `e2e-gate` com esse nome exato: a matrix de shards reporta `E2E shard 1/3`, `2/3`, `3/3`, e sem o agregador a PR ficaria esperando um check que ninguém reporta.
- **No backend**, a proteção da `develop` exige `Lint (Pint)`, `Tests + Coverage` e `SonarCloud Analysis`, e a da `main` exige os mesmos três. O `Tests + Coverage` é o agregador das fatias: elas não são checks obrigatórios, e quem garante que passaram é o agregador (ver 3.3 e o [documento 17](17-ci-testes.md)).
- Commits e corpos de PR não levam rastro de IA.

## 3.3 CI — backend

```mermaid
flowchart TD
    A(["push ou PR em main/develop<br/>concurrency: push novo no PR cancela<br/>a rodada anterior; develop e main nunca"]) --> B["Job: Lint (Pint)<br/>pint --test --parallel --cache-file<br/>spec: scribe:generate, deriva e redocly lint"]
    A --> S["Job: Tests: shard 1/1<br/>cada fatia: shard.php plan com os pesos do cache<br/>e shard.php config da sua parte<br/>pest --parallel --processes=2<br/>--coverage-php e --log-teamcity"]

    S --> T["Job: Tests + Coverage (agregador)<br/>if: always(), exige needs.*.result == success<br/>shard.php verify: cada arquivo rodou uma vez<br/>phpcov merge → coverage.xml<br/>coverage.php check: 80 global,<br/>90 agendamento e 90 financeiro (--source)"]

    T --> D{"push na<br/>develop?"}
    D -->|Sim| W["Pesos (TeamCity)<br/>salvos em actions/cache"]
    T --> Y{"Evento é<br/>pull_request?"}
    Y -->|Sim| F["Job: SonarCloud<br/>needs: test<br/>baixa o coverage.xml"]
    F --> G(["CI concluída"])
    W --> E(["CI concluída"])
    B --> G

    H["As fatias não são checks obrigatórios;<br/>o agregador reprova se qualquer fatia<br/>não passou ou foi pulada."] -.- T
    I["Postgres de cada fatia por docker run em tmpfs,<br/>fsync, synchronous_commit e full_page_writes off<br/>(o setup-backend espera o pg_isready)"] -.- S

    classDef obrigatorio fill:#ede9fe,stroke:#7c3aed,color:#2e1065
    classDef ok fill:#dcfce7,stroke:#16a34a,color:#14532d
    class B,T,F obrigatorio
    class E,G ok
```

Detalhes e tempos medidos no [documento 17](17-ci-testes.md).

## 3.4 CI — frontend

```mermaid
flowchart TD
    A(["push ou PR em main/develop<br/>concurrency: cancela runs anteriores<br/>da mesma ref"]) --> B["Job: Lint + Typecheck<br/>Node 22 · npm ci<br/>npm run lint<br/>npm run typecheck"]
    A --> C["Job: Build<br/>configuração de produção"]
    A --> D["Job: Build (E2E)<br/>NEXT_PUBLIC_API_URL → stub :8788"]

    D --> D1["Upload de .next<br/>include-hidden-files<br/>sem .next/cache"]
    D1 --> E["Job: E2E — matrix shard 1..3<br/>fail-fast: false<br/>Playwright sobe o stub + next start"]
    E --> F["Job: e2e-gate<br/>nome público 'E2E (Playwright)'<br/>agrega os shards"]

    A --> G{"Evento é<br/>pull_request?"}
    G -->|Sim| H["Job: SonarCloud<br/>fetch-depth: 0"]

    F --> I(["CI concluída"])
    B --> I
    C --> I

    J["O E2E não precisa de backend:<br/>o webServer do Playwright sobe<br/>o stub HTTP em tests/e2e/stub/"] -.- E

    classDef gate fill:#ede9fe,stroke:#7c3aed,color:#2e1065
    classDef ok fill:#dcfce7,stroke:#16a34a,color:#14532d
    class B,E,F gate
    class I ok
```

## 3.5 Cobertura de testes por módulo

O que sustenta a afirmação "está finalizado".

| Módulo | Backend (Pest) | Frontend (Playwright) |
|---|---|---|
| Auth · convite · set-password | `Auth/AuthTest`, `Auth/SetPasswordTest`, `Services/Auth/LoginAttemptCountingTest` | `auth.spec`, `set-password.spec` |
| Usuários da equipe | `User/UserTest`, `User/UserRoleInClinicTest` | — |
| Clientes/pacientes | `Client/ClientTest`, `Client/ClientEmailUniquenessTest` | `patients.spec` |
| Recursos físicos | `Resource/RoomTest`, `EquipmentTest`, `ProcedureTest`, `ProcedureProfessionalTest`, `ResourceNameUniquenessTest`, `ExistsInClinicTest` | `rooms.spec`, `equipment.spec`, `procedures.spec` |
| Configuração da clínica | `Clinic/ClinicSettingsTest`, `ClinicBusinessHoursTest`, `ClinicWeeklyScheduleTest` | `settings.spec` |
| Agendamento | 11 arquivos em `Appointment/` — scheduling, concorrência, janela, compatibilidade, lookups, update, persistência de status | `appointments.spec`, `appointment-edit.spec`, `appointment-edit-gating.spec` |
| Prontuário | `Clinical/ClinicalRecordTest`, `ClinicalTimelineTest`, `ClinicalCompareTest` | 7 specs `medical-record*`, `patient-record-access.spec` |
| Portal do cliente | `Portal/PortalAuthTest`, `PortalAppointmentTest`, `PortalAppointmentSchedulingRulesTest`, `PortalAppointmentConcurrencyTest` | — |
| LGPD | 6 arquivos em `Privacy/` | `privacy.spec` |
| Financeiro | `Financial/CommissionTest`, `Services/Financial/CommissionServiceTest` | 14 specs: `financial-close-period`, `financial-export`, `financial-daily-revenue`, `commissions-*` |
| Dashboard | `Dashboard/` — clínica e profissional | `dashboard-clinic*.spec`, `dashboard-professional.spec` |
| Onboarding e provisionamento | `Clinic/` — provisionamento, convite, passos do onboarding | `onboarding*.spec` |
| Fila e worker | `Queue/` — heartbeat do consumidor | — |
| Landing | — | `landing.spec` |

Total no frontend: **90 specs Playwright**. Gestão de profissionais é o que ainda não tem spec dedicada — [LUX-152](https://gabhenkar.atlassian.net/browse/LUX-152).

---

# Pendências conhecidas

Coisas que o código revela como incompletas. **Nenhuma aparece nos diagramas acima** — ficam aqui, cada uma com a task que já tem dono no Jira, para não se perderem na próxima vez que este documento for regerado.

Reconferido item a item contra a `develop` em **2026-09-03**, quando quatro dos seis itens do levantamento de 05/08 já tinham sido fechados. O item 1 foi fechado depois, pela LUX-156.

| # | Pendência | Task | Status em 2026-09-03 |
|---|---|---|---|
| 1 | Equipamento nunca é reservado no agendamento | [LUX-156](https://gabhenkar.atlassian.net/browse/LUX-156) | ✅ Resolvido |
| 2 | Comissão nunca é gerada pelo fluxo real | [LUX-164](https://gabhenkar.atlassian.net/browse/LUX-164) | ✅ Resolvido |
| 3 | `no_show` sem transição | [LUX-162](https://gabhenkar.atlassian.net/browse/LUX-162) | ✅ Resolvido |
| 4 | Confirmar e marcar falta sem botão na agenda | [LUX-166](https://gabhenkar.atlassian.net/browse/LUX-166) | ✅ Resolvido |
| 5 | Horário de funcionamento duplicado em `clinics` | [LUX-167](https://gabhenkar.atlassian.net/browse/LUX-167) | **Ainda pendente** |
| 6 | Módulos sem E2E | [LUX-92](https://gabhenkar.atlassian.net/browse/LUX-92) · [LUX-93](https://gabhenkar.atlassian.net/browse/LUX-93) · [LUX-94](https://gabhenkar.atlassian.net/browse/LUX-94) · [LUX-152](https://gabhenkar.atlassian.net/browse/LUX-152) | ✅ Quase fechado — resta a gestão de profissionais |

## Funcionalidade

**1. Reserva de equipamento — resolvido pela [LUX-156](https://gabhenkar.atlassian.net/browse/LUX-156).** ✅
O levantamento registrava duas modelagens de "equipamento do procedimento" que não conversavam: o pivot `procedure_equipment` (N:N), que o CRUD escreve, e a coluna `procedures.equipment_id` (1:1), que ninguém escrevia e era a que o agendamento lia. O equipamento nunca entrava na checagem sob lock e dois atendimentos no mesmo aparelho eram aceitos. **Fechado:** o pivot é a única modelagem; o agendamento, pela recepção e pelo portal, reserva todos os equipamentos do procedimento em `appointment_equipment`, com a exclusion constraint nessa tabela, e a sala compatível é a interseção das salas dos equipamentos. As colunas `procedures.equipment_id` e `appointments.equipment_id` saíram do banco sem migração de dados, porque ainda não havia produção.

**2. Comissões — resolvido pela [LUX-164](https://gabhenkar.atlassian.net/browse/LUX-164).** ✅
O levantamento de 05/08 registrava que `CommissionService::generateForAppointment()` não tinha chamador em `app/` — só nos testes —, o que deixava a tabela `commissions` sempre vazia em uso real, `financial/summary` devolvendo zeros e `commissions/close` caindo sempre na `ValidationException`. **Fechado:** o `ClinicalRecordService` hoje recebe o `CommissionService` por injeção de construtor e chama `generateForAppointment($appointment)` dentro da transação do `finalize()` (`app/Services/Clinical/ClinicalRecordService.php:167`). A ligação é chamada direta, como a task decidiu: não há evento nem observer no caminho da comissão. Continua não havendo `app/Observers/`. O `app/Events/` só tem o `ClientExportFinished` e o `ClientImportUpdated`, transmitidos ao front pelo broadcast da exportação e da importação de pacientes, e o único listener do projeto é o `CountSentMail`, que conta os e-mails enviados e fica registrado no `AppServiceProvider` (ver a doc 21).

**3. `AppointmentStatus::NoShow` — resolvido pela [LUX-162](https://gabhenkar.atlassian.net/browse/LUX-162).** ✅
O case existia no enum e era tratado nos filtros da agenda, mas nenhuma escrita atribuía o status: agendamento com falta ficava em `pending` para sempre, e a guarda `isPast()` do `assertEditable()` deixava o registro preso sem saída. **Fechado:** `PATCH /appointments/{id}/no-show` existe em `routes/api/appointments.php:28`, apontando para `AppointmentController::noShow`.

**4. Confirmar e marcar falta na agenda — resolvido pela [LUX-166](https://gabhenkar.atlassian.net/browse/LUX-166).** ✅
O `AppointmentDetailsDrawer` tinha só cancelar e check-in; `PATCH /confirm` existia no backend sem nenhum chamador no front. **Fechado:** os dois hooks existem em `src/features/appointments/hooks/useAppointments.ts` (`/confirm` na linha 175, `/no-show` na 194) e o drawer consome ambos (`useConfirmAppointment` e `useMarkNoShow`).

**5. Horário de funcionamento duplicado — [LUX-167](https://gabhenkar.atlassian.net/browse/LUX-167), ainda pendente.**
Esta duplicação é deliberada e tem prazo. `clinics.opening_time` / `closing_time` permanecem no banco (`2026_07_23_000002_add_business_hours_to_clinics_table.php`) como default que semeia as sete linhas de `clinic_business_hours` na criação da clínica, e o `ClinicSettingsResource` continua devolvendo os dois campos (linha 47) — porque a tela entregue pela LUX-150 os consome, e removê-los antes de a LUX-167 existir quebraria essa tela. Os campos saem do payload no PR que integra a LUX-167.

A LUX-157, que aparecia aqui como "em andamento", **foi concluída**: a revalidação de agendamentos futuros em dia que passou a ser fechado (rebaixamento para `pending` + coluna `review_reason`) está na `develop`, no `AppointmentReviewFlagging`.

## Cobertura

**6. Módulos sem spec Playwright — quase fechado.** ✅
O levantamento de 05/08 apontava três áreas sem E2E: financeiro, gestão de profissionais e agendamento pelo portal. Duas fecharam:

- **Financeiro** ([LUX-92](https://gabhenkar.atlassian.net/browse/LUX-92), [LUX-93](https://gabhenkar.atlassian.net/browse/LUX-93), [LUX-192](https://gabhenkar.atlassian.net/browse/LUX-192)): 14 specs, de `financial-close-period` a `commissions-extract` e `financial-export`.
- **Portal do cliente** ([LUX-94](https://gabhenkar.atlassian.net/browse/LUX-94)): 16 specs, cobrindo booking, regras, fuso da clínica, histórico e perfil.

**Resta a gestão de profissionais** ([LUX-152](https://gabhenkar.atlassian.net/browse/LUX-152)): a página `src/app/(private)/professionals/page.tsx` existe, e há specs que tocam o profissional por outro ângulo (`agenda-professional-filter`, `dashboard-professional`, `financial-professional-filter`), mas **nenhuma spec exercita o CRUD da equipe em si**.

A suíte E2E do frontend tem hoje **90 specs**. A confiabilidade dela — garantir que o stub responda como o Laravel responde — é a [LUX-205](https://gabhenkar.atlassian.net/browse/LUX-205).

## Documentação C4 — [LUX-112](https://gabhenkar.atlassian.net/browse/LUX-112), reaberta em 2026-08-05

A LUX-112 ("Revisão de Cobertura Geral ≥75%, Documentação C4 e Instruções de Deploy") estava marcada como **Concluída** desde 2026-04-11 — dois dias após ser criada e antes do desenvolvimento dos módulos, ou seja, fechamento em lote na montagem do backlog, não entrega. **Card reaberto** (Sprint 13 estava com estado `future`, então nenhuma sprint encerrada foi alterada) com a auditoria CA a CA registrada em comentário.

Estado reconferido contra a `develop` em **2026-09-03**:

| CA | Exigência | Estado |
|---|---|---|
| CA 01 | Cobertura ≥75% global; agendamento e financeiro ≥90% | ✅ **Atendido** — a CI cobra os três pisos: `--min=75` global, `phpunit.appointment.xml` e `phpunit.financial.xml` com `--min=90`. O piso do financeiro, que faltava em 05/08, existe. A `develop` está verde |
| CA 02 | Views C4 de contexto e container, notação C4 | ✅ **Produzido, aguardando merge** — [`10-c4-contexto.md`](./10-c4-contexto.md) e [`11-c4-container.md`](./11-c4-container.md) nesta branch. O caminho mudou: o CA pedia `docs/architecture/` em inglês e foi **emendado em 28/08/2026** para `docs/arquitetura/`, evitando duas pastas de arquitetura no mesmo repositório |
| CA 03 | `docs/deploy.md` reproduzível, validado em ambiente limpo | ⚠️ **Escrito, validação pendente** — [`../deploy.md`](../deploy.md) produzido a partir do estado real da `develop`; falta a execução ponta a ponta em ambiente limpo que a RN 02 exige |
| CA 04 | Badge SonarCloud no `README.md` do backend | ❌ **Não atendido** — nenhum badge no README |
| CA 05 | PR de consolidação com review | Pendente — é o PR desta branch |
| CA 06 | Branch protection na `develop` e `main` do backend | ❌ **Não atendido** — `gh api .../branches/develop/protection` responde `404 Branch not protected` nas duas branches. O CI roda e passa, mas **nada impede merge com ele vermelho**. CA herdado da LUX-87, que foi fechada sem ele |
| CA 07 | Gate do Sonar valendo (sem `continue-on-error`) | ❌ **Não atendido** — o job `sonarcloud` do `.github/workflows/ci.yml` ainda tem `continue-on-error: true`, com o comentário "não bloqueia até SONAR_TOKEN e organização estarem configurados". O `SONAR_TOKEN` está cadastrado desde 15/04/2026, ou seja, a condição já foi satisfeita e a linha ficou para trás — o `sonar.qualitygate.wait=true` não tem efeito prático |

**O que falta para fechar o card:** badge no README (CA 04), branch protection (CA 06), remover o `continue-on-error` do Sonar (CA 07) e rodar o `deploy.md` em ambiente limpo (CA 03). Os CA 01 e CA 02 estão prontos.

**Este arquivo não fecha o CA 02** — não está em notação C4 formal. Quem fecha são os dois documentos escritos separadamente:

| Arquivo | Conteúdo | Destino no repositório |
|---|---|---|
| `10-c4-contexto.md` | C4 nível 1 — Contexto | `luxclin-backend/docs/arquitetura/10-c4-contexto.md` |
| `11-c4-container.md` | C4 nível 2 — Container | `luxclin-backend/docs/arquitetura/11-c4-container.md` |
| `deploy.md` | Guia de deploy (CA 03) | `luxclin-backend/docs/deploy.md` |

Este `00-diagramas.md` continua sendo o material complementar: nível 3 (componente), fluxos de negócio e fluxo de desenvolvimento, que o CA 02 não pede.

Sobre a **RN 01** do card ("documentação não pode ser gerada por IA sem revisão manual"): os arquivos foram gerados a partir da leitura do código e **revisados manualmente pelo Gabriel** antes de entrarem no repositório.

---

## Como manter estes diagramas

- **Mermaid** renderiza no GitHub — basta commitar este `.md`.
- Para exportar PNG/SVG: [mermaid.live](https://mermaid.live) ou `npx @mermaid-js/mermaid-cli -i architecture.md -o architecture.png`. Nesta máquina o Chromium do Puppeteer precisa de `-p config.json` com `{"args":["--no-sandbox"]}` — o AppArmor do Ubuntu bloqueia o sandbox.
- Se precisar de **C4 formal** com views consistentes derivadas de um modelo único, o caminho é [Structurizr DSL](https://structurizr.com/dsl), que exporta para Mermaid/PlantUML.
- Ao regerar: confira a seção de pendências primeiro — item resolvido sai de lá e entra nos diagramas.
- As views C4 formais ([`10-c4-contexto.md`](./10-c4-contexto.md) e [`11-c4-container.md`](./11-c4-container.md)) são independentes deste arquivo e precisam ser atualizadas junto: elas são o que o CA 02 valida.
