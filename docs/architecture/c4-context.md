# C4 Nível 1 — Diagrama de Contexto

> **Destino:** `luxclin-backend/docs/architecture/c4-context.md` (CA 02 da [LUX-112](https://gabhenkar.atlassian.net/browse/LUX-112)).
> Notação C4 em Mermaid, renderizada nativamente pelo GitHub.

O Luxclin é um sistema de gestão para clínicas de estética, multi-tenant: cada clínica é um tenant isolado por `clinic_id`. Este nível responde **quem usa o sistema e com o que ele conversa**, sem entrar em tecnologia interna.

```mermaid
C4Context
    title Contexto — Luxclin (Gestão de Clínicas de Estética)
    UpdateLayoutConfig($c4ShapeInRow="4", $c4BoundaryInRow="1")

    Person(owner, "Proprietário / Admin", "Configura a clínica e a equipe")
    Person(reception, "Recepcionista", "Opera a agenda")
    Person(professional, "Profissional", "Atende e registra prontuário")
    Person_Ext(client, "Cliente / Paciente", "Autoatendimento pelo portal")

    System(luxclin, "Luxclin", "Gestão de clínicas de estética: agenda, prontuário eletrônico, comissões e portal do cliente")

    System_Ext(smtp, "Servidor de e-mail", "SMTP: convites de acesso")
    System_Ext(objectstore, "Object storage", "Cloudflare R2: fotos clínicas")

    Rel(owner, luxclin, "Administra a clínica")
    Rel(reception, luxclin, "Opera a agenda")
    Rel(professional, luxclin, "Registra prontuários")
    Rel(client, luxclin, "Usa o portal")

    Rel(luxclin, smtp, "Envia convite de acesso", "SMTP")
    Rel(luxclin, objectstore, "Grava fotos e emite URLs assinadas", "API S3 / HTTPS")
```

## Atores

| Ator | Papel no sistema | O que faz |
|---|---|---|
| Proprietário / Administrador | `owner`, `admin` | Configuração da clínica e grade semanal, cadastro de equipe, salas, equipamentos e procedimentos, painel financeiro, execução de solicitações LGPD |
| Recepcionista | `receptionist` | Criação, edição, confirmação e cancelamento de agendamentos; cadastro de pacientes; check-in |
| Profissional de estética | `professional` | Check-in, prontuário (rascunho, fotos, finalização, adendos), histórico e comparação de sessões dos pacientes que atendeu |
| Cliente / Paciente | `client` | Registro no portal, agendamento e cancelamento dos próprios atendimentos, solicitações de exportação e exclusão de dados |

Os quatro papéis são definidos pelo `RolesAndPermissionsSeeder` e vinculados à clínica como *team* do Spatie Permission — o `clinic_id` do usuário é o team ID.

## Sistemas externos

| Sistema | Por que existe | Onde aparece no código |
|---|---|---|
| Servidor SMTP | Entrega do `InviteUserNotification`, o convite que permite ao membro da equipe definir a senha no primeiro acesso | `UserService::create()` |
| Object storage S3-compatible (Cloudflare R2) | Fotos clínicas são dado sensível de saúde: ficam em bucket privado (`visibility: private`) e nunca são servidas diretamente pela API — só por URL assinada com TTL curto | `config/clinical.php`, `config/filesystems.php` (disco `clinical`), `PhotoStorageService` |

Em desenvolvimento o SMTP é o Mailpit do Sail (`mailpit:1025`) e o disco pode cair para `local`; a decisão de arquitetura — bucket privado com URL assinada — é a mesma nos dois ambientes.

## Fora do contexto hoje

Não há integração de pagamento, gateway de assinatura, agenda externa (Google Calendar), WhatsApp ou SMS. O envio transacional é SMTP genérico — a troca por Resend é a [LUX-193](https://gabhenkar.atlassian.net/browse/LUX-193), e o checkout com provisionamento automático é a [LUX-200](https://gabhenkar.atlassian.net/browse/LUX-200); ambas pendentes. O sistema também **não está em produção**: não há deploy em cloud (é a [LUX-99](https://gabhenkar.atlassian.net/browse/LUX-99)).
