# C4 Nível 1 — Diagrama de Contexto

> **Destino:** `luxclin-backend/docs/arquitetura/10-c4-contexto.md` (CA 02 da [LUX-112](https://gabhenkar.atlassian.net/browse/LUX-112)).
> Notação C4 em Mermaid, renderizada nativamente pelo GitHub. Nível 2 em [`11-c4-container.md`](./11-c4-container.md).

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

    System_Ext(mail, "Provedor de e-mail", "Resend: e-mail transacional e devolução")
    System_Ext(objectstore, "Object storage", "Cloudflare R2: fotos clínicas")

    Rel(owner, luxclin, "Administra a clínica")
    Rel(reception, luxclin, "Opera a agenda")
    Rel(professional, luxclin, "Registra prontuários")
    Rel(client, luxclin, "Usa o portal")

    Rel(luxclin, mail, "Envia e-mail transacional", "API HTTPS")
    Rel(mail, luxclin, "Devolve bounce e reclamação", "Webhook assinado")
    Rel(luxclin, objectstore, "Grava fotos e emite URLs assinadas", "API S3 / HTTPS")
```

## Atores

| Ator | Papel no sistema | O que faz |
|---|---|---|
| Proprietário / Administrador | `owner`, `admin` | Configuração da clínica e grade semanal, cadastro de equipe, salas, equipamentos e procedimentos, painel financeiro, execução de solicitações LGPD. O `owner` é ainda quem percorre o onboarding inicial (`routes/api/onboarding.php`), quando a clínica nasce por provisionamento |
| Recepcionista | `receptionist` | Criação, edição, confirmação e cancelamento de agendamentos; cadastro de pacientes; check-in |
| Profissional de estética | `professional` | Check-in, prontuário (rascunho, fotos, finalização, adendos), histórico e comparação de sessões dos pacientes que atendeu |
| Cliente / Paciente | `client` | Registro no portal, agendamento e cancelamento dos próprios atendimentos, solicitações de exportação e exclusão de dados |

Os quatro papéis de equipe (`owner`, `admin`, `professional`, `receptionist`) são de cada clínica, criados no provisionamento com permissões padrão, e o `client` é global; o vínculo do usuário com o papel fica na clínica, que é o *team* do Spatie Permission — o `clinic_id` do usuário é o team ID. A tabela acima descreve o acesso padrão: cada clínica pode redistribuir as permissões de `admin`, `professional` e `receptionist`, e o `owner` fica sempre com todas. Ver [Autorização](04-autorizacao-spatie-teams.md).

## Sistemas externos

| Sistema | Por que existe | Onde aparece no código |
|---|---|---|
| Provedor de e-mail (Resend) | Entrega os cinco e-mails transacionais: convite de equipe, convite de onboarding do `owner`, redefinição de senha, aviso de senha alterada e aviso de conta travada. É o que permite definir a senha no primeiro acesso. E é o único sistema externo que **chama de volta**: devolução e reclamação de spam entram por webhook assinado e viram bloqueio de endereço | `UserService::create()`, `OnboardingInvitationIssuer`, `PasswordResetService`, `PasswordChangeService`, `LoginLockService`, `ResendWebhookController` |
| Object storage S3-compatible (Cloudflare R2) | Fotos clínicas são dado sensível de saúde: ficam em bucket privado (`visibility: private`) e nunca são servidas diretamente pela API — só por URL assinada com TTL curto | `config/clinical.php`, `config/filesystems.php` (disco `clinical`), `PhotoStorageService` |

Em desenvolvimento o e-mail sai por SMTP para o Mailpit do Sail (`mailpit:1025`) e nada deixa a máquina; em staging e produção o transporte é a API do Resend, sobre o domínio verificado. Quem decide é o `MAIL_MAILER` (`log` se a variável não existir). O disco em desenvolvimento pode cair para `local`, mas a decisão de arquitetura — bucket privado com URL assinada — é a mesma nos dois ambientes. Detalhes do e-mail em [`12-email-transacional.md`](./12-email-transacional.md).

## Fora do contexto hoje

Não há integração de pagamento, gateway de assinatura, agenda externa (Google Calendar), WhatsApp ou SMS. O checkout com provisionamento automático é a [LUX-200](https://gabhenkar.atlassian.net/browse/LUX-200), pendente: hoje a clínica nasce por comando (`clinic:provision`), e não por compra.

O sistema também **não está em produção**: não há deploy em cloud (é a [LUX-99](https://gabhenkar.atlassian.net/browse/LUX-99)).

---

_Reconferido contra a `develop` em 2026-09-03; e-mail reconferido na LUX-226 em 2026-09-08._
