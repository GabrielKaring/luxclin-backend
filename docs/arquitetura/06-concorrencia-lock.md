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

- **Repository** — `AppointmentRepository::hasOverlap()`
  (`app/Repositories/Eloquent/AppointmentRepository.php`) verifica sobreposição de horário para um
  recurso (`professional_id`, sala etc.), ignorando status que não ocupam agenda
  (`cancelled`, `no_show`), e aceita um flag `lock`:

  ```php
  ->when($lock, fn ($q) => $q->lockForUpdate())   // SELECT ... FOR UPDATE
  ```

- **Service** — `AppointmentSchedulingService`
  (`app/Services/Appointment/AppointmentSchedulingService.php`) executa a criação dentro de
  `DB::transaction(...)` e, dentro dela, chama `hasOverlap($clinicId, ..., lock: true)` para cada
  recurso antes de gravar. Conflito → exceção que vira `409 RESOURCE_CONFLICT`.

O `SELECT ... FOR UPDATE` faz o PostgreSQL **bloquear as linhas lidas** até o `COMMIT`. A segunda
transação concorrente fica em espera na verificação; quando prossegue, já enxerga o agendamento
criado pela primeira e recebe o conflito. O resultado é determinístico: uma requisição ganha
(`201`), a outra recebe `409 RESOURCE_CONFLICT` — nunca as duas.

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
