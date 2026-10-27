# 6. Concorrência e lock pessimista

## O problema: race condition no agendamento

O fluxo de criar um agendamento é "ler, decidir, escrever":

1. **Ler**: o horário X da sala Y está livre?
2. **Decidir**: está livre → posso criar.
3. **Escrever**: `INSERT` do agendamento.

Com duas requisições simultâneas (duas recepcionistas, ou um duplo clique), ambas executam o
passo 1 **antes** de qualquer uma executar o passo 3. As duas leem "livre", as duas decidem
"posso", as duas gravam — **overbooking**: dois agendamentos para a mesma sala/profissional no
mesmo horário. Esse é o defeito mais grave possível no domínio de uma clínica, e ele não aparece
em teste manual, porque exige colisão de timing.

Validação no FormRequest ou verificação no Service **não resolvem** — elas são o passo 1/2 do
problema, não a solução. A janela entre a leitura e a escrita continua existindo.

## A solução: transação + lock pessimista

O módulo de agendamento fecha a janela no banco, respeitando as camadas (documento 1):

- **Repository** — `AppointmentRepository::firstOverlap()` e `firstEquipmentOverlap()`
  (`app/Repositories/Eloquent/AppointmentRepository.php`) devolvem o agendamento de início mais cedo
  que ocupa o recurso (`professional_id`, sala ou algum dos equipamentos) no intervalo, ignorando
  status que não ocupam agenda (`cancelled`, `no_show`), e aceitam um flag `lock`:

  ```php
  ->when($lock, fn ($q) => $q->lockForUpdate())   // SELECT ... FOR UPDATE
  ```

- **Service** — `AppointmentSchedulingService`
  (`app/Services/Appointment/AppointmentSchedulingService.php`) executa a criação dentro de
  `DB::transaction(...)` e, dentro dela, verifica cada recurso com `lock: true` antes de gravar.
  Conflito → exceção que vira `409 RESOURCE_CONFLICT`.

O `SELECT ... FOR UPDATE` faz o PostgreSQL **bloquear as linhas lidas** até o `COMMIT`. A segunda
transação concorrente fica em espera na verificação; quando prossegue, já enxerga o agendamento
criado pela primeira e recebe o conflito. O resultado é determinístico: uma requisição ganha
(`201`), a outra recebe `409 RESOURCE_CONFLICT` — nunca as duas.

### O `FOR UPDATE` da verificação não basta: travas de linha nos recursos

A verificação com `lock: true` só trava linhas que **existem**. Com o horário livre não há agendamento
para travar, e duas gravações seguem juntas até a constraint `EXCLUDE` do banco. Ela recusa a
segunda, mas também pode fechar deadlock: dois `UPDATE` concorrentes esperam um pelo outro na
checagem da constraint, e o lado abortado sai com `40P01`, que vira 500. E o que não é agendamento
(ausência, manutenção) nem aparece nessa verificação.

Por isso quem grava agendamento trava antes as linhas dos **recursos** que usa: o profissional em
`users`, a sala em `rooms`, o equipamento em `equipment`. Quem grava algo que muda a resposta dessa
verificação trava a mesma linha. A segunda transação espera a primeira terminar e, quando segue, já
lê o que ela gravou.

| quem | o que trava, nesta ordem |
|---|---|
| agendamento pela recepção, criação e edição (`AppointmentSchedulingService::reserve`, via `AppointmentResourceReservation`) | profissional → salas (a escolhida e, na edição, a de onde o agendamento sai), por id → equipamentos do procedimento, por id → na edição, o próprio agendamento → agendamentos (`firstOverlap`, `firstEquipmentOverlap`) |
| mudança de status pela recepção (`AppointmentSchedulingService::cancel`, `confirm`, `markNoShow`, `checkIn`) | o agendamento |
| cancelamento pelo portal (`AppointmentService::cancelForClient`) | o agendamento |
| agendamento pelo portal (`AppointmentService::create`, via `AppointmentResourceReservation`) | profissional → todas as salas compatíveis com o procedimento, por id, antes de escolher a primeira livre → equipamentos do procedimento, por id → agendamentos (`firstOverlap`, `firstEquipmentOverlap`) |
| ausência do profissional (`ProfessionalAbsenceService`) | profissional |
| manutenção criada ou reagendada (`MaintenanceService::schedule`, `reschedule`) | a sala **ou** o equipamento da janela → agendamentos da sala marcados para revisão, por id |
| horário da clínica salvo (`AppointmentReviewFlagging::flagOutsideSchedule`) | profissionais dos agendamentos que saem da grade, por id (`FOR NO KEY UPDATE`) → esses agendamentos, por id |
| profissional desativado (`AppointmentReviewFlagging::flagForDeactivatedProfessional`) | o profissional (`FOR NO KEY UPDATE`) → agendamentos futuros em aberto dele, por id |
| equipamento editado (`EquipmentService::update`) | salas (a atual e a nova), por id → equipamento |
| procedimento criado ou editado (`ProcedureRepository`) | profissionais vinculados → equipamentos vinculados, pelas chaves estrangeiras dos vínculos |

A ordem global é **profissional → salas (por id) → equipamento → agendamentos**, e todo caminho a
respeita. É isso que impede o ciclo: nenhuma transação espera por um recurso de ordem menor do que
um que ela já segura.

Chave estrangeira também trava. Gravar uma linha que aponta para `rooms`, `equipment` ou `users`
pede `FOR KEY SHARE` na linha apontada, e isso conflita com o `FOR UPDATE` de quem travou o
recurso. A ordem vale também para o que a chave estrangeira pede:

- o `UPDATE equipment SET room_id` pede a sala nova quando já segura o equipamento; por isso a
  edição de equipamento trava as salas **antes** de gravar. Travar também a sala atual faz o
  agendamento pela recepção, que confere a compatibilidade com a sala antiga, esperar a mudança. O
  portal não espera do mesmo jeito: ele lê as salas compatíveis antes de travá-las e não relê a
  compatibilidade depois da trava. A sala atual
  é relida depois da trava: se outra edição a trocou nesse meio tempo, as travas voltam ao savepoint
  e a leitura recomeça, em vez de travar a sala certa por cima e sair da ordem por id;
- os vínculos do procedimento pedem os profissionais e os equipamentos vinculados; por isso os
  profissionais são gravados antes dos equipamentos.

A edição decide sobre a linha travada do agendamento, não sobre a leitura do começo da requisição:
um cancelamento ou outra mudança de status gravada antes dela é visto e recusa a edição, e a mudança
de status que chega depois espera a edição terminar e valida o estado já gravado. A sala de onde o
agendamento sai e as dispensas da validação vêm da leitura anterior às travas; se a linha travada
mostra outra sala, outro profissional ou outro horário, as travas voltam ao savepoint e recomeçam
com a linha relida, como na edição de equipamento.

A marcação para revisão também decide sobre as linhas travadas: o `FOR UPDATE` reavalia o filtro
de status na versão já gravada, então um cancelamento ou check-in commitado enquanto ela esperava
fica de fora, em vez de voltar para pendente. Ela trava o profissional antes dos agendamentos porque
a edição segura a própria linha antes de travar, na verificação de sobreposição, o agendamento com que conflita;
marcar agendamento por agendamento sem essa trava fechava ciclo com ela. O modo é `FOR NO KEY
UPDATE`: espera quem agenda (`FOR UPDATE`), mas não quem só grava vínculo com o profissional pela
chave estrangeira (`FOR KEY SHARE`), como o procedimento, que grava os vínculos fora da ordem por id.
Continua aberto o caso da edição que troca o profissional, que trava só o novo: a marcação pelo
profissional antigo não a espera.

Um caminho novo sobre esses recursos precisa se encaixar na mesma ordem. Segurar o equipamento e
depois pedir uma sala ou um profissional, ainda que só pela chave estrangeira, fecha deadlock com o
agendamento.

### O que o 409 da agenda interna diz

Na criação e na edição pela recepção, o 409 aponta o recurso ocupado: `conflict` diz o tipo
(`professional`, `room`, `equipment`) e `resource` traz o `id` e o `name` do profissional, da sala ou
do equipamento, com o `starts_at` e o `ends_at` do agendamento que o ocupa — o de início mais cedo
quando há mais de um; entre equipamentos ocupados por agendamentos que começam juntos, o de menor
nome. A `message` repete nome e horário (`H:i`) no fuso da clínica, como em
"Laser 1 está reservado das 15:00 às 16:00.".

Quando o conflito chega pela constraint `EXCLUDE` (a corrida que a verificação não viu), a exceção
só sabe o tipo. O `AppointmentSchedulingService` relê o agendamento que ocupa o recurso depois do
rollback, já fora da transação, no mesmo ponto em que anexa as `suggestions`; se a outra transação
também caiu e nada ocupa o recurso, `resource` fica de fora do corpo e a mensagem segue a genérica
do tipo.

Cada um desses 409 grava uma linha em `conflict_blocked_events` (quem pediu, `create` ou `update`, o
tipo, o recurso e o horário pedido), que o painel conta como `month.conflicts_blocked`; sem recurso
identificado, a linha fica com `resource_id` nulo. A gravação vem depois das `suggestions`, fora da
transação desfeita, e não muda a resposta: se falhar, o 409 sai igual e a falha vai para o log de
erro. Recusa por validação (ausência, manutenção, fora do horário) não grava, nem o conflito do portal.

O portal não muda: a mesma reserva roda lá, mas o `AppointmentService` converte o conflito em 422 em
`starts_at` com a mensagem genérica, sem nome nem horário de outra cliente.

### Por que dentro de `DB::transaction()`?

O lock **é propriedade da transação**: sem transação, o `FOR UPDATE` libera imediatamente e não
protege nada. Além disso, a transação garante atomicidade — se qualquer passo falhar, nada é
persistido pela metade.

### Pessimista vs. otimista

- **Pessimista** (`lockForUpdate`): assume que conflito vai acontecer e serializa o acesso ao
  recurso disputado. Custo: requisições concorrentes sobre o *mesmo* recurso esperam umas às
  outras. Para agendamento é o ajuste certo — a disputa é real, localizada (uma sala, um horário)
  e o custo de errar é alto.
- **Otimista** (versão/timestamp + retry): assume que conflito é raro e detecta na escrita. Evita
  espera, mas empurra a complexidade para o retry. Faz sentido em edição de cadastros, não no
  fluxo de reserva.

## Regras associadas (LUX-108)

A LUX-108 consolida a cobertura do módulo (≥ 90%) sobre esse mecanismo:

- Testes do módulo rodam contra **PostgreSQL, não SQLite** — o comportamento do `FOR UPDATE` no
  SQLite não é equivalente, e um teste que passa no banco errado não prova nada.
- Deve existir teste de integração simulando as duas requisições paralelas e verificando o par
  `201`/`409` (ver documento 5).
- Side effects (e-mail, evento, notificação) não são disparados de dentro da transação — um
  rollback não pode deixar um e-mail de confirmação já enviado para um agendamento que não existe.

## Onde mais o padrão se aplica

Nem todo recurso disputado é uma linha do banco. A renovação de sessão (documento 3) é o mesmo
"ler‑decidir‑escrever" — o refresh token é lido, a decisão é rotacionar ou replicar, e a escrita é a
emissão do par novo —, mas o que precisa ser serializado é o **token**, não uma tabela. Ali o lock é
`Cache::lock` (driver `database`, via `cache_locks`) em vez de `lockForUpdate`. A pergunta é a
mesma; o que muda é onde mora o recurso.

Qualquer "ler‑decidir‑escrever" sobre recurso disputado: fechamento mensal de comissões
(o fechamento é incremental — fecha apenas as comissões ainda em aberto do período, e o lock na
leitura é o que impede dois fechamentos simultâneos de pagarem o mesmo conjunto duas vezes),
contadores e geração de sequências. A pergunta a se fazer diante de um fluxo novo: *se duas requisições idênticas
chegarem no mesmo milissegundo, o resultado ainda é correto?* Se a resposta depender de sorte,
falta transação com lock.
