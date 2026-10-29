# 21. Lembrete e confirmação de presença por e-mail

Na véspera, a paciente com atendimento `pending` recebe um e-mail de lembrete e, se a clínica quiser,
confirma a presença com um clique, sem login. A recepção vê na agenda quem ficou sem lembrete e por
quê.

Este documento cobre a rotina que envia, quem recebe, a marca que fica em cada atendimento, o
orçamento que segura o volume de e-mail, o link de confirmação e o rodapé do e-mail. A página que a
paciente abre é do frontend; aqui fica a API que ela consome. A instalação do scheduler está em
[`docs/deploy.md`](../deploy.md), seção 11.

## As duas chaves da clínica

O lembrete é opt-in por clínica, nas colunas `clinics.notify_appointment_reminder` e
`clinics.notify_appointment_confirmation`, lidas e gravadas em `GET`/`PUT /api/v1/clinic/settings`
(`notifications.appointment_reminder` e `notifications.appointment_confirmation`).

| Chave | Ligada | Desligada |
|---|---|---|
| `notify_appointment_reminder` | a rotina envia o lembrete | a clínica fica fora da rotina |
| `notify_appointment_confirmation` | o e-mail traz o botão "Confirmar presença" | o e-mail só lembra, sem link |

As duas nascem **desligadas**. A migration
`2026_10_29_000001_turn_off_appointment_notifications_by_default` trocou o default das colunas para
`false` e desligou as duas em todas as clínicas que já existiam, inclusive as que tinham ligado em
Configurações antes de haver envio. Depois do deploy, quem quer o lembrete liga de novo.

## A rotina

O `appointments:send-reminders` (`SendAppointmentRemindersCommand`, que só chama o
`AppointmentReminderService::scheduleForTomorrow`) roda todo dia às **10:00 de Brasília**:

```php
Schedule::command('appointments:send-reminders')
    ->dailyAt('10:00')
    ->timezone('America/Sao_Paulo')
    ->withoutOverlapping()
    ->onOneServer()
    ->onFailure(...);           // Log::error
```

É a única rotina agendada fora do fuso da aplicação (UTC): no `schedule:list` ela aparece como
`0 13 * * *`. Ela não tem monitor de cron no Sentry: a cota do plano gratuito é de um monitor, que
fica na `clinic:process-trials` ([documento 15](15-observabilidade.md), "O que está ligado no
painel"). A falha dela sai no `Log::error` do `onFailure`.

A rotina não envia nada. Ela percorre as clínicas com o lembrete ligado, pega os atendimentos de
**amanhã no fuso de cada clínica** (`DayPeriod::on`), junta todos e os ordena por `starts_at`, do mais
cedo para o mais tarde, entre todas as clínicas. Para cada um cria a marca e, quando há o que enviar,
despacha um job `SendAppointmentReminder` na fila. A ordem importa por causa do orçamento: com a cota
no fim, quem fica sem lembrete é quem tem o horário mais tarde.

A falha ao listar uma clínica ou ao marcar um atendimento vai para o `Log::error` e não interrompe as
outras; no fim, o comando sai com código diferente de 0 se algo falhou. Se o despacho do job falhar, a
marca é apagada, para a próxima execução tentar de novo em vez de deixar um `queued` que nunca sai.

### Rodar duas vezes não manda dois e-mails

A tabela `appointment_reminders` tem `appointment_id` único. A marca é criada só se não existir
(`AppointmentReminderRepository::createUnlessExists`); se já existe, o atendimento é pulado. Um
atendimento recebe **um** lembrete na vida, mesmo remarcado depois para outro dia.

## Quem recebe

Entra na rotina o atendimento que cumpre tudo isto:

- a clínica tem `notify_appointment_reminder = true`;
- a clínica **escreve** (`ClinicAccessService::allowsWrites`): teste vencido, assinatura suspensa ou
  bloqueada ficam fora, porque confirmar a presença seria uma escrita que a clínica não pode fazer;
- o atendimento está `pending`, não está em revisão (`review_reason` nulo) e começa amanhã no fuso
  da clínica.

`confirmed` não recebe lembrete. Atendimento criado depois das 10:00 da véspera também não: a rotina
daquele dia já passou, e a do dia seguinte procura o dia depois.

Entre os que entram, a marca nasce de um destes jeitos:

| Situação da paciente | Marca |
|---|---|
| Sem e-mail, ou titular anonimizado (`anonymized_at` preenchido) | `not_sent` / `missing_email` |
| E-mail na lista de não entregáveis (`DeliverabilityGuard::blocking`, [documento 12](12-email-transacional.md)) | `not_sent` / `undeliverable_address` |
| Os demais | `queued`, e o job vai para a fila |

### O job confere de novo

Entre a rotina e o job pode passar tempo, e a fila pode estar parada. O `SendAppointmentReminder` roda
sob a trava do orçamento (abaixo) e, antes de enviar, recarrega o atendimento e a clínica. Se o
atendimento deixou de estar `pending`, entrou em revisão, saiu do dia de amanhã, ou se a clínica
desligou o lembrete ou perdeu a escrita, **a marca é apagada** e nada sai: a agenda volta a mostrar
`reminder: null`, porque não houve lembrete a dar. O e-mail e a lista de não entregáveis também são
conferidos de novo.

Passou por tudo, o job gera o token (só com `notify_appointment_confirmation` ligada), grava o
`sha256` dele na marca, envia o e-mail com `notifyNow`, sem segunda fila, e marca `sent` com o
`sent_at`. Se o envio lança exceção, o worker tenta de novo (`--tries=3`); esgotadas as tentativas, o
`failed()` do job marca `not_sent` / `delivery_failed`.

## A marca e os motivos

| `status` | `reason` | Significa |
|---|---|---|
| `queued` | nulo | Na fila, saindo |
| `sent` | nulo | Enviado; `sent_at` preenchido |
| `not_sent` | `quota_exhausted` | O orçamento de e-mail do dia ou do mês acabou |
| `not_sent` | `missing_email` | A paciente não tem e-mail, ou foi anonimizada |
| `not_sent` | `undeliverable_address` | O e-mail da paciente está na lista de não entregáveis |
| `not_sent` | `delivery_failed` | A fila esgotou as tentativas de envio |

Os valores são os enums `AppointmentReminderStatus` e `AppointmentReminderReason`. A marca tem
`HasTenantScope` e some com o atendimento ou com a clínica (chave estrangeira em cascata).

### Na agenda

Todo `AppointmentResource` traz o campo `reminder`: a lista da agenda, o detalhe, a lista de não
finalizados e as respostas de criar, editar, confirmar, cancelar, check-in e falta. A relação
`Appointment::reminder()` é carregada junto em cada um desses caminhos, numa consulta só para a lista
inteira.

```json
"reminder": null
"reminder": { "status": "sent", "reason": null, "sent_at": "2026-11-03T13:00:04.000000Z" }
"reminder": { "status": "not_sent", "reason": "quota_exhausted", "sent_at": null }
```

`null` quer dizer que não houve rotina para aquele atendimento (lembrete desligado, criado depois das
10:00 da véspera, véspera ainda não chegou, ou o job desistiu porque ele deixou de valer). Não é falha.
O `token_hash` nunca sai, e o portal da paciente (`ClientAppointmentResource`) não recebe o campo.

## O orçamento e o contador

O plano do provedor de e-mail tem teto por dia e por mês, e o lembrete cresce com a agenda de todas
as clínicas. Ele só sai enquanto o volume total enviado está abaixo de dois limites:

| Variável | `config('mail.reminder_budget.*')` | Padrão |
|---|---|---|
| `MAIL_REMINDER_DAILY_LIMIT` | `daily_limit` | 60 |
| `MAIL_REMINDER_MONTHLY_LIMIT` | `monthly_limit` | 2400 |

**O contador conta todo e-mail, e o limite só barra o lembrete.** O listener `CountSentMail` soma 1 a
cada `MessageSent`, isto é, a cada e-mail que o transporte de fato aceitou: o enfileirado não conta, e
a retentativa só conta se reenviou. O total vai para a tabela `mail_daily_usage`, uma linha por dia
com incremento atômico (`MailUsageCounter`, `MailUsageRepository`). O dia e o mês são os de
**São Paulo** (`MailUsageCounter::TIMEZONE`), fixos, não o fuso de cada clínica. O mês é a soma dos
dias.

O `ReminderBudget::allowsAnother` responde se cabe mais um: enviados hoje abaixo do limite diário
**e** enviados no mês abaixo do mensal. Só o job do lembrete pergunta. Convite, redefinição de senha,
aviso de cobrança e os outros e-mails do sistema nunca consultam o orçamento e nunca são barrados;
eles só gastam a folga.

Checar, enviar e contar acontecem sob um `Cache::lock` (`appointment-reminder-budget`), para dois
workers não gastarem a mesma folga. Os e-mails do sistema não passam pela trava e podem consumir a
folga no meio; o teto do lembrete continua valendo, porque a checagem vem antes de cada envio.

Com a cota no fim, o job marca `not_sent` / `quota_exhausted` e registra um `Log::error` uma vez por
dia de São Paulo. Não há e-mail de alerta: mandar e-mail para avisar que o e-mail acabou gastaria o
que falta.

## O link e a confirmação pública

O botão do e-mail aponta para o frontend:

```text
{APP_FRONTEND_URL}/confirm-appointment?token=<token>
```

O token é opaco, `Str::random(64)`, e não carrega o ID do atendimento. O banco guarda só o
`sha256` dele, em `appointment_reminders.token_hash`. Ele é gerado no envio de fato, nunca na rotina.

A página chama duas rotas públicas, fora do `auth:api` e sob o `throttle:credential-exchange` (20 por
hora por token, 30 por minuto e 200 por hora por IP; o limitador lê o `token` também da query):

| Rota | Faz |
|---|---|
| `GET /api/v1/appointment-confirmation?token=` | Mostra o resumo, sem alterar nada |
| `POST /api/v1/appointment-confirmation` (`{"token": ...}`) | Confirma |

A resposta traz só o que a página mostra: `status` (`pending` ou `confirmed`), `starts_at` com o offset
da clínica, `timezone` e `clinic.name`. Paciente, procedimento e profissional ficam de fora. O POST
acrescenta `already_confirmed`.

### A ordem de avaliação

O `AppointmentConfirmationService` avalia nesta ordem, igual no GET e no POST:

1. token desconhecido → `CONFIRMATION_LINK_INVALID`;
2. atendimento `cancelled` → `CONFIRMATION_APPOINTMENT_CANCELLED`;
3. já `confirmed` → 200, com `already_confirmed: true` no POST. Repetir o clique não dá erro;
4. `in_progress`, `completed`, `no_show`, ou `pending` com o horário de início já alcançado →
   `CONFIRMATION_LINK_EXPIRED`. O link vale até o início **atual** do atendimento: remarcado, ele
   mostra a data nova;
5. `pending` em revisão (`review_reason` preenchido) → `CONFIRMATION_UNDER_REVIEW`;
6. `pending` → confirma (só no POST).

| HTTP | `code` | `message` |
|---|---|---|
| 422 | `CONFIRMATION_LINK_INVALID` | Este link não é válido. Confira se abriu o endereço completo do e-mail ou fale com a clínica. |
| 422 | `CONFIRMATION_APPOINTMENT_CANCELLED` | Este atendimento foi cancelado. Para remarcar, fale com a clínica. |
| 422 | `CONFIRMATION_LINK_EXPIRED` | Este link expirou. |
| 422 | `CONFIRMATION_UNDER_REVIEW` | Este horário precisa ser revisto pela clínica. Aguarde o contato dela. |
| 422 | `VALIDATION_ERROR` | `token` ausente ou com mais de 128 caracteres, em `details.token` |
| 429 | `TOO_MANY_REQUESTS` | Limite do `credential-exchange` |

Os códigos vêm do enum `AppointmentConfirmationFailure`, lançados como
`AppointmentConfirmationException` e renderizados em `bootstrap/app.php`. A exceção não vai para o
log de erro: é recusa esperada, não falha.

### A mesma regra da equipe

O POST trava a linha do atendimento (`lockForUpdate`) numa transação e chama o
`AppointmentSchedulingService::applyConfirmation`, a mesma regra e o mesmo update do
`PATCH /appointments/{id}/confirm`. Na trilha, o causer é a **paciente** (`CauserResolver`), e o feed
do painel mostra "Cliente". Em erro, nada é alterado.

A confirmação pública não consulta `allowsWrites`. A clínica que perde a escrita depois do envio ainda
recebe a confirmação de quem já tinha o link; a janela é de no máximo um dia.

## O rodapé

O lembrete sai em nome da clínica (`LuxMailMessage::clinicFooter()`). No lugar do aviso global
"E-mail transacional enviado porque existe uma conta associada a este endereço", o rodapé diz que o
e-mail foi enviado pela Luxclin em nome da clínica e termina com "Não quer receber? Fale com a
clínica.": quem liga e desliga o lembrete é a clínica.

O lembrete também **não** traz a linha "Precisa de ajuda? Responda este e-mail ou escreva
para…" com o suporte do Luxclin, no HTML e no texto, porque a dúvida da paciente é com a clínica (`resources/views/vendor/mail/{html,text}/message.blade.php`).
Os outros e-mails continuam com ela. O lembrete com botão mantém o subcopy do link copiável.

O corpo diz o dia e a hora no fuso da clínica e o nome dela. Procedimento e profissional ficam de fora.

### O Reply-To

Todo e-mail do Luxclin responde para a caixa de suporte (`mail.reply_to`, o `MAIL_SUPPORT_ADDRESS`).
O lembrete é a exceção: quando a clínica tem `clinics.email` preenchido e válido, a resposta da
paciente vai para a clínica, e o Reply-To global sai do e-mail em vez de ir junto. Sem e-mail
cadastrado, ou com um valor que não é endereço, fica o Reply-To global. A escolha é do
`AppointmentReminderService` e a troca é feita na `AppointmentReminderNotification`.

## O que fica de fora

- WhatsApp, SMS e segundo lembrete.
- Lembrete para atendimento `confirmed`.
- Remarcar ou cancelar pelo e-mail.
- Novo lembrete quando o atendimento é remarcado depois de lembrado: a marca fica, e o link mostra a
  data nova.
- A página de confirmação e a UI da agenda e de Configurações, que são do frontend.
