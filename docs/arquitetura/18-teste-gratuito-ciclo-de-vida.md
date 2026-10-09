# 18. Teste gratuito: ciclo de vida da clínica em teste

Uma clínica provisionada em teste tem 14 dias de uso pleno. Se não converter, perde a escrita, mas
continua lendo e exportando. Noventa dias depois do fim do teste, com aviso ao owner sete dias
antes, os dados dela são eliminados de forma definitiva, banco e storage, sem tocar em nenhuma
outra clínica.

Este documento cobre o estado de acesso, o bloqueio de escrita, a rotina diária e o que a
eliminação apaga e deixa para trás. A instalação do scheduler e o runbook operacional estão em
[`docs/deploy.md`](../deploy.md), seção "Scheduler".

## Os estados

O estado vive na própria clínica, na coluna `clinics.access_status`, com o enum
`App\Enums\ClinicAccessStatus`:

| Estado | Significa | Escreve? |
|---|---|---|
| `trial` | Em teste, com `trial_ends_at` no futuro | sim |
| `trial_expired` | O teste terminou e a clínica não converteu | não |
| `active` | Clínica convertida, ou que nunca esteve em teste | sim |

No `clinic:provision`, o teste é **opt-in**: `clinic:provision ... --trial` cria a clínica em
`trial` com `trial_ends_at` a 14 dias. Sem a flag ela nasce `active`, com `trial_ends_at` nulo.
A migration `2026_10_08_000001_add_trial_access_to_clinics_table` criou a coluna com default
`active`, então toda clínica que já existia ficou fora do teste.

A clínica que nasce pelo cadastro público sempre entra em teste, sem flag: é a confirmação do
e-mail que a cria, e os 14 dias contam **da confirmação**, não do cadastro. O link pode ser aberto
horas depois do formulário, e esse tempo não sai do teste de quem ainda nem tinha conta. O caminho
está no [documento 8](08-provisionamento-clinica.md), seção "Cadastro público".

A terceira coluna, `trial_deletion_warned_at`, guarda quando o owner foi avisado da eliminação.

### O status efetivo

Uma clínica `trial` cuja data de fim já chegou é tratada como `trial_expired` **antes** de a rotina
gravar a mudança. A regra está em `ClinicTrialService::effectiveStatus`, e é ela que o `/me`, o
bloqueio de escrita e o cadastro pelo portal consultam. Sem isso o bloqueio dependeria do horário
do cron: a clínica escreveria entre o fim do teste e a próxima execução das 04:00 UTC.

O status gravado continua importando para a rotina, que é quem registra a transição na trilha.

### O que o `/me` mostra

O bloco `clinic` do `GET /api/v1/me` ganhou `access`, montado por `ClinicTrialService::accessOf`:

```json
"access": {
  "status": "trial_expired",
  "trial_ends_at": "2026-10-05T12:04:27.000000Z",
  "deletion_at": "2027-01-03T12:04:27.000000Z"
}
```

- `trial`: `trial_ends_at` preenchido, `deletion_at` nulo.
- `trial_expired`: as duas datas.
- `active`: as duas nulas, **mesmo que a coluna `trial_ends_at` ainda guarde a data do teste
  antigo**. A conversão não apaga essa coluna, e o frontend não precisa saber dela.

## As datas

Os três prazos estão em `config/trial.php`, cada um com variável de ambiente:

| Chave | Variável | Padrão | Uso |
|---|---|---|---|
| `duration_days` | `TRIAL_DURATION_DAYS` | 14 | Duração do teste |
| `purge_after_days` | `TRIAL_PURGE_AFTER_DAYS` | 90 | Dias entre o fim do teste e a eliminação |
| `warning_days` | `TRIAL_WARNING_DAYS` | 7 | Antecedência do aviso, e intervalo mínimo entre o aviso e a eliminação |

`deletion_at` não é coluna, é derivado (`ClinicTrialService::deletionDate`):

```
sem aviso:  deletion_at = trial_ends_at + purge_after_days
com aviso:  deletion_at = max(trial_ends_at + purge_after_days, trial_deletion_warned_at + warning_days)
```

O segundo termo existe para o caso do aviso atrasado. Se o cron ficou parado e o owner só foi
avisado no dia 100, a eliminação vai para o dia 107, e não para o 104: o owner sempre tem pelo
menos `warning_days` reais entre o e-mail e a eliminação. A data nova aparece no `/me`, no 403 e no
próprio e-mail.

O `trial_ends_at + purge_after_days` continua no `max` depois do aviso, então aumentar o prazo de
eliminação também vale para quem já foi avisado.

## O bloqueio de escrita

O middleware `EnsureClinicWritable` (alias `clinic.writable`, registrado em `bootstrap/app.php`)
recusa todo método que não seja GET, HEAD ou OPTIONS quando a clínica do usuário não escreve:

```json
{
  "error": true,
  "code": "TRIAL_EXPIRED",
  "message": "O período de teste terminou. Seus dados seguem disponíveis para consulta e exportação.",
  "deletion_at": "2027-01-03T12:04:27.000000Z"
}
```

O status é 403. Método seguro passa sem consultar o banco, e usuário sem `clinic_id` também passa:
quem responde a ele é o `permission:` da rota. A regra "a clínica pode escrever?" tem uma fonte só,
`ClinicTrialService::allowsWrites`, que o middleware e o cadastro pelo portal usam.

### Onde ele está, e a ordem

- **Rotas internas:** no grupo de `routes/api.php` que já tinha o `onboarding.completed`, logo
  depois dele.
- **Portal:** no grupo autenticado de `routes/api/portal.php`, depois do `role:client`, da
  permissão e do `onboarding.completed`.

A ordem na cadeia tem consequência na resposta, e foi conferida pelo kernel HTTP real:

1. **Onboarding antes.** Clínica vencida que não concluiu o cadastro recebe `ONBOARDING_INCOMPLETE`,
   que é o que a tela precisa para levar o owner de volta.
2. **O binding de rota antes.** O `SubstituteBindings` resolve o model antes do middleware do
   grupo, então id inexistente responde 404 `NOT_FOUND`, não `TRIAL_EXPIRED`. Id de outra clínica
   depende do model: o que tem `HasTenantScope`, como a sala em `DELETE /rooms/{room}`, não resolve
   e também dá 404; o `{client}` resolve para `User`, que não tem o escopo no binding, e numa
   clínica vencida o id de cliente de outra clínica recebe `TRIAL_EXPIRED` em vez do 404 que a
   clínica ativa recebe.
3. **`TRIAL_EXPIRED` antes do `permission:` da rota.** O middleware do grupo roda antes do da rota,
   então uma recepcionista sem `financial.*` que tenta fechar comissões numa clínica vencida recebe
   `TRIAL_EXPIRED`, e não `FORBIDDEN`. É o mesmo padrão do `onboarding.completed`. Pelo mesmo motivo
   o corpo não chega a ser validado: escrita com payload inválido numa clínica vencida dá 403, não
   422.

No portal a ordem é a inversa da interna: quem não é cliente daquele portal recebe `FORBIDDEN`
antes de descobrir que o teste da clínica venceu.

### O que fica aberto

| Rota | Por que |
|---|---|
| `routes/api/auth.php` inteiro (login, refresh, logout, troca de senha) | Fora do grupo. Quem está com o teste vencido precisa entrar para exportar |
| `GET /api/v1/me` e `POST /api/v1/me/email-change*` | Fora do grupo. O `/me` é por onde o frontend descobre o estado |
| `routes/api/onboarding.php` | Fora do grupo |
| `POST /api/v1/privacy/requests` | Direito do titular não para com o teste vencido. `withoutMiddleware('clinic.writable')` em `routes/api/privacy.php` |
| `POST /api/v1/privacy/requests/{id}/export` e `/anonymize` | A execução do pedido do titular é obrigação da clínica. Mesma exceção |
| `GET /api/v1/clients/{client}/medical-record.pdf`, `GET /api/v1/financial/export`, `GET /api/v1/commissions/export` | São GET, e nenhuma das três grava. É a exportação que a clínica tem até a eliminação |

No portal, o paciente segue consultando, mas não edita o perfil, não agenda e não cancela, e recebe
o mesmo `TRIAL_EXPIRED` com o `deletion_at`.

### O cadastro pelo portal

`POST /api/v1/portal/register` é público, então não há usuário para o middleware inspecionar. O
`PortalRegistrationService::register` recusa a clínica que não escreve com **422** em `clinic_id`,
`"Esta clínica não está aceitando novos cadastros pelo portal."`, do mesmo jeito que recusa a
clínica com o cadastro pendente, antes de enfileirar qualquer coisa
([documento 8](08-provisionamento-clinica.md), "Autocadastro do portal").

A confirmação, `POST /api/v1/portal/register/confirm`, também é pública e confere a clínica de novo,
pela mesma regra: se o teste venceu entre o cadastro e o clique no link, a conta não é criada e a
resposta é a recusa genérica da confirmação, **422** em `token` (`"Não foi possível concluir o cadastro
com este link. Faça o cadastro de novo ou procure a clínica."`), e não a mensagem de `clinic_id`.

## A rotina diária

`clinic:process-trials` (`ProcessTrialsCommand` sobre o `TrialRoutineService`) roda às 04:00 UTC,
agendado em `routes/console.php` com `withoutOverlapping()` e `onOneServer()`. Cada execução faz
três passos, nesta ordem:

1. **Vence.** Clínica `trial` com `trial_ends_at <= agora` passa a `trial_expired`, com o evento
   `expired` na trilha.
2. **Avisa.** Clínica `trial_expired`, sem aviso e com `agora >= deletion_at - warning_days`
   recebe o `TrialDeletionWarningNotification` no e-mail do owner, com a data da eliminação no fuso
   da clínica e a orientação de exportar ou assinar. Grava `trial_deletion_warned_at` e o evento
   `deletion_warned`.
3. **Elimina.** Clínica `trial_expired`, avisada, com `agora >= deletion_at` (já com o `max` da
   seção anterior), é apagada pelo `ClinicPurgeService`.

### Recuperação

A seleção de cada passo é por "já passou do prazo", não por "é hoje". Um dia sem cron, ou uma semana,
não pula nenhuma clínica: a próxima execução pega tudo o que ficou para trás, e numa única execução
uma clínica pode vencer e ser avisada. Eliminar na mesma execução não acontece, porque a eliminação
exige `warning_days` desde o aviso gravado.

Cada clínica roda isolada:

- **Relê com lock.** Entre a seleção e a gravação, a clínica é relida com `lockForUpdate` e a
  condição é conferida de novo. Uma conversão que chegue no meio vence, e a linha da saída diz
  `estado mudou antes do processamento, nada feito`.
- **Falha numa não para as outras.** A exceção é logada com o `clinic_id` e o passo, a clínica sai
  como `falhou, ver log`, e o comando termina com `FAILURE` depois de processar o resto.

### Owner ausente ou e-mail bloqueado

O owner é achado por `UserRepository::findByRoleInClinic`, com o `setPermissionsTeamId` da clínica
antes, porque em comando artisan o middleware do Spatie não roda ([documento 8](08-provisionamento-clinica.md)).

- **Sem owner** (`TrialRoutineOutcome::WarningSkipped`): nada é enviado nem gravado, e sai um
  `warning` no log.
- **E-mail do owner bloqueado** (`TrialRoutineOutcome::WarningUndelivered`): a guarda de
  entregabilidade descarta o despacho ([documento 12](12-email-transacional.md)), o `notify`
  devolve falso e, de novo, nada é gravado.

Nos dois casos `trial_deletion_warned_at` continua nulo, então a clínica é selecionada de novo no
dia seguinte, com outra linha na saída e outro `warning`, e **nunca é eliminada**: eliminar sem o
aviso despachado é exatamente o que a regra existe para impedir. A clínica fica em `trial_expired`, só
leitura, até alguém agir. As saídas estão no runbook do `deploy.md`.

## A eliminação

`ClinicPurgeService::purgeIfDue` trabalha sempre com `clinic_id` explícito: fora de requisição não
há usuário autenticado, e o `HasTenantScope` não filtra nada ([documento 2](02-multi-tenancy.md)).

Dentro de uma transação, com a clínica relida sob lock e a condição conferida de novo:

1. **Coleta os arquivos.** Caminho e disco de `clinical_record_photos` (original e miniatura) e de
   `client_documents`, inclusive os de registro com soft delete.
2. **Apaga as credenciais** dos usuários da clínica, inclusive os removidos: rotações de refresh
   token, refresh tokens, access tokens, auth codes e device codes do Passport, `sessions` e
   `password_reset_tokens` pelo e-mail.
3. **Apaga o histórico** do `activity_log`: o que tem um usuário da clínica como causer ou subject,
   a própria clínica como subject (aí entram os eventos `started`, `converted`, `expired` e
   `deletion_warned`), qualquer linha de um model com `clinic_id` da lista
   `ClinicPurgeRepository::LOGGED_CLINIC_MODELS`, e o que aponta para a clínica pelas propriedades
   (`clinic_id`, `client_id`, `user_id` ou `clinical_record_id` em `attributes` ou `old`). É isso
   que alcança o log de foto, documento e ausência já apagados. O
   `tests/Unit/Architecture/ClinicPurgeActivityCoverageTest.php` reprova model novo com `clinic_id`
   e histórico que não entre na lista.
4. **Apaga papéis e vínculos:** `model_has_roles` e `model_has_permissions` da clínica e dos
   usuários dela, e os `roles` com `clinic_id`. O papel global `client` tem `clinic_id` nulo e fica.
5. **Apaga os agendamentos** antes dos usuários e da clínica, porque `appointment_equipment.equipment_id` é
   `NO ACTION` e a cascata da clínica não decidiria a ordem entre agendamento e equipamento.
6. **Apaga os usuários** e, por último, **a clínica**, os dois com `forceDelete`. As tabelas com
   `clinic_id` em cascata vão junto.
7. **Grava o evento `purged`**, ainda dentro da transação.

Depois do commit: `Log::info` com o `clinic_id` e as contagens, limpeza do cache de permissões do
Spatie e, por último, os arquivos no storage, agrupados por disco. Arquivo que não sai não desfaz
nada, porque o banco já foi: a falha vai para o log com o disco e os caminhos, que não identificam
ninguém. O arquivo órfão não expõe dado de outra clínica. É o mesmo desenho da anonimização
([documento 7](07-lgpd-privacidade.md)).

### O evento `purged`

A trilha do teste (`log_name = trial`, enum `TrialActivity`) registra `started`, `converted`,
`expired`, `deletion_warned` e `purged`, sem dado pessoal: só status de origem e destino e datas. O
`purged` é o único que sobrevive à eliminação, e por isso não tem subject (a clínica não existe mais
para ser apontada). Ele leva nas propriedades o `clinic_id`, o status de origem, `trial_ends_at`,
`trial_deletion_warned_at` e as contagens: usuários, agendamentos, prontuários, entradas de
histórico e arquivos. É a prova de que a eliminação aconteceu e do que ela levou.

### O que sobra

A eliminação apaga o que é da clínica. Três coisas ficam, de propósito ou por não serem dela:

- **As linhas `log_name = auth` sem subject.** As recusas de login (`login.failed` e
  `login.wait_opened`) gravam o `email_fingerprint` e o IP de quem tentou (`LoginAuditLog`), sem
  subject nem causer, porque a tentativa também acontece contra endereço que não é de ninguém. Não
  há como ligá-las à clínica sem guardar o e-mail em claro, que é o que o resumo existe para evitar.
  O IP é dado pessoal; a exceção está registrada no [documento 7](07-lgpd-privacidade.md).
- **`undeliverable_addresses`.** A tabela é global e guarda o endereço que devolveu, não a clínica
  ([documento 12](12-email-transacional.md)). Um owner com e-mail devolvido continua bloqueado.
- **Os payloads de `failed_jobs`.** Job que esgotou as tentativas guarda a notificação serializada,
  com nome da clínica e destinatário. O `ProcessClinicRegistration`, que leva o cadastro público
  para a fila, guarda o que o formulário recebeu: nome da clínica, nome e e-mail de quem será o
  owner e o IP do aceite. A eliminação não toca nessa tabela.

A intenção de cadastro (`clinic_registration_intents`) não está na lista porque não sobrevive à
clínica: a confirmação copia o aceite dos termos (versão, data e IP) para `clinics.terms_version`,
`terms_accepted_at` e `terms_accepted_ip` e apaga a intenção na mesma transação que cria a clínica.
A prova do aceite passa a viver e morrer com a clínica, e sai na eliminação junto com ela. A
intenção que vence sem confirmação, e que nunca virou clínica, é apagada pela rotina diária
`clinic:discard-expired-registrations` ([deploy](../deploy.md), seção "Scheduler").

## A conversão

Enquanto a assinatura pelo produto não existe ([LUX-200](https://gabhenkar.atlassian.net/browse/LUX-200)),
converter é o comando `clinic:convert-trial {cnpj}` (`ConvertTrialCommand` sobre
`ClinicTrialService::convert`). Ele relê a clínica com lock, aceita `trial` ou `trial_expired`,
passa para `active`, limpa `trial_deletion_warned_at` e grava o evento `converted`. A escrita volta
na hora, sem perda de dado. Clínica já `active` ou CNPJ inexistente terminam com mensagem em
português e `FAILURE`.

A LUX-200 troca só quem dispara: o webhook de pagamento chama o mesmo service.

## Ressalva jurídica

A eliminação inclui o prontuário, o que contraria a guarda de 20 anos que o resto do sistema
respeita. A exceção e o motivo estão no [documento 7](07-lgpd-privacidade.md), e a revisão
jurídica precisa acontecer antes de o primeiro teste real chegar a 90 dias vencido.

---

*Referência de implementação: estado em `app/Enums/ClinicAccessStatus.php` e na migration
`2026_10_08_000001_add_trial_access_to_clinics_table`, regra em
`app/Services/Clinic/ClinicTrialService.php`, rotina em `app/Services/Clinic/TrialRoutineService.php`
e `app/Console/Commands/ProcessTrialsCommand.php`, eliminação em
`app/Services/Clinic/ClinicPurgeService.php` e `app/Repositories/Eloquent/ClinicPurgeRepository.php`,
trilha em `app/Repositories/Eloquent/TrialAuditRepository.php`, bloqueio em
`app/Http/Middleware/EnsureClinicWritable.php`, aviso em
`app/Notifications/TrialDeletionWarningNotification.php`. Testes em
`tests/Feature/Clinic/ClinicTrialCommandsTest.php`, `tests/Feature/Clinic/ClinicTrialWriteRestrictionTest.php`,
`tests/Feature/Clinic/ClinicTrialRoutineTest.php`, `tests/Feature/Auth/MeClinicAccessTest.php` e
`tests/Unit/Architecture/ClinicPurgeActivityCoverageTest.php`.*
