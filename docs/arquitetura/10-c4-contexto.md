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
    System_Ext(gateway, "Gateway de pagamento", "AbacatePay: checkout, assinatura e cobrança")

    Rel(owner, luxclin, "Administra a clínica")
    Rel(reception, luxclin, "Opera a agenda")
    Rel(professional, luxclin, "Registra prontuários")
    Rel(client, luxclin, "Usa o portal")

    Rel(luxclin, mail, "Envia e-mail transacional", "API HTTPS")
    Rel(mail, luxclin, "Devolve bounce e reclamação", "Webhook assinado")
    Rel(luxclin, objectstore, "Grava fotos e emite URLs assinadas", "API S3 / HTTPS")
    Rel(luxclin, gateway, "Catálogo, checkout, assinaturas, troca de plano e cancelamento", "API HTTPS")
    Rel(gateway, luxclin, "Eventos de pagamento e assinatura", "Webhook com segredo e HMAC")
```

## Atores

| Ator | Papel no sistema | O que faz |
|---|---|---|
| Proprietário / Administrador | `owner`, `admin` | Configuração da clínica e grade semanal, cadastro de equipe, salas, equipamentos e procedimentos, painel financeiro, execução de solicitações LGPD. O `owner` é ainda quem percorre o onboarding inicial (`routes/api/onboarding.php`), quando a clínica nasce por provisionamento |
| Recepcionista | `receptionist` | Criação, edição, confirmação e cancelamento de agendamentos; cadastro de pacientes; check-in |
| Profissional de estética | `professional` | Check-in, prontuário (rascunho, fotos, finalização, adendos), histórico e comparação de sessões dos pacientes que atendeu |
| Cliente / Paciente | `client` | Registro no portal, agendamento e cancelamento dos próprios atendimentos, solicitações de exportação e exclusão de dados |

Os quatro papéis de equipe (`owner`, `admin`, `professional`, `receptionist`) são de cada clínica, criados no provisionamento com permissões padrão, e o `client` é global; o vínculo do usuário com o papel fica na clínica, que é o *team* do Spatie Permission — o `clinic_id` do usuário é o team ID. A tabela acima descreve o acesso padrão: cada clínica pode redistribuir as permissões de `admin`, `professional` e `receptionist`, e o `owner` fica sempre com todas. O papel decide só o acesso: quem atende é quem tem perfil profissional na clínica, qualquer que seja o papel. Ver [Autorização](04-autorizacao-spatie-teams.md).

## Sistemas externos

| Sistema | Por que existe | Onde aparece no código |
|---|---|---|
| Provedor de e-mail (Resend) | Entrega os e-mails transacionais: os disparados por ação de alguém (convites, senha, conta travada, cadastro público) e os das rotinas do teste gratuito e da cobrança ([`12-email-transacional.md`](./12-email-transacional.md)). É o que permite definir a senha no primeiro acesso. Também **chama de volta**: devolução e reclamação de spam entram por webhook assinado e viram bloqueio de endereço | `UserService::create()`, `OnboardingInvitationIssuer`, `PasswordResetService`, `PasswordChangeService`, `LoginLockService`, `ClinicNoticeService`, `ResendWebhookController` |
| Gateway de pagamento (AbacatePay) | Cobra a assinatura da clínica. A API cria os produtos do catálogo, o cliente e o checkout, lê e cancela assinaturas, pede a troca de plano (`change-plan`) e apaga checkouts pendentes. O gateway **chama de volta** pelo webhook (`POST /api/webhooks/abacatepay`), com segredo na query e HMAC do corpo; nenhum evento tem efeito sem a API conferir no próprio gateway o pagamento, o cancelamento ou a assinatura da falha de cobrança. Ver [`19-assinatura-e-cobranca.md`](./19-assinatura-e-cobranca.md) | `HttpAbacatePayClient`, `AbacatePayWebhookController`, `SubscriptionSynchronizer`, `BillingReconciliationService` |
| Object storage S3-compatible (Cloudflare R2) | Fotos clínicas são dado sensível de saúde: ficam em bucket privado (`visibility: private`) e nunca são servidas diretamente pela API — só por URL assinada com TTL curto | `config/clinical.php`, `config/filesystems.php` (disco `clinical`), `PhotoStorageService` |

Em desenvolvimento o e-mail sai por SMTP para o Mailpit do Sail (`mailpit:1025`) e nada deixa a máquina; em staging e produção o transporte é a API do Resend, sobre o domínio verificado. Quem decide é o `MAIL_MAILER` (`log` se a variável não existir). O disco em desenvolvimento pode cair para `local`, mas a decisão de arquitetura — bucket privado com URL assinada — é a mesma nos dois ambientes. Detalhes do e-mail em [`12-email-transacional.md`](./12-email-transacional.md).

## Fora do contexto hoje

Não há agenda externa (Google Calendar), WhatsApp, SMS nem emissão de nota fiscal. O pagamento não cria clínica: ela nasce antes, pelo cadastro público com teste gratuito ou pelo `clinic:provision`, e o pagamento confirmado converte a clínica que já existe.

A produção é uma VPS com Docker Compose, publicada pelo GitHub Actions ([LUX-99](https://gabhenkar.atlassian.net/browse/LUX-99)); a topologia está em [`11-c4-container.md`](./11-c4-container.md#topologia-de-produção) e a operação em [`../deploy.md`](../deploy.md), seção 14.

---

_Reconferido contra a `develop` em 2026-09-03; e-mail reconferido na LUX-226 em 2026-09-08._
