# 18. Teste gratuito: ciclo de vida da clínica em teste

Uma clínica provisionada em teste tem 14 dias de uso pleno. Se não converter, perde a escrita, mas
continua lendo e exportando. Noventa dias depois do fim do teste, com aviso ao owner sete dias
antes, os dados dela são eliminados de forma definitiva, banco e storage, sem tocar em nenhuma
outra clínica.

Este documento cobre o estado de acesso, o bloqueio de escrita, a rotina diária e o que a
eliminação apaga e deixa para trás. A clínica que assina sai do teste e passa à régua da assinatura,
descrita no [documento 19](19-assinatura-e-cobranca.md). A instalação do scheduler e o runbook
operacional estão em [`docs/deploy.md`](../deploy.md), seção "Scheduler".

## Os estados

O estado vive na própria clínica, na coluna `clinics.access_status`, com o enum
`App\Enums\ClinicAccessStatus`:

| Estado | Significa | Escreve? |
|---|---|---|
| `trial` | Em teste, com `trial_ends_at` no futuro | sim |
| `trial_expired` | O teste terminou e a clínica não converteu | não |
| `active` | Clínica convertida, ou que nunca esteve em teste | sim |

Os estados da assinatura (`past_due`, `suspended`, `canceled` e `blocked`) estão no
[documento 19](19-assinatura-e-cobranca.md), seção "A régua de acesso".

No `clinic:provision`, o teste é **opt-in**: `clinic:provision ... --trial` cria a clínica em
`trial` com `trial_ends_at` a 14 dias. Sem a flag ela nasce `active`, com `trial_ends_at` nulo e uma
assinatura manual, que o comando exige (`--plan` e `--until` ou `--indefinite`).
A migration `2026_10_08_000001_add_trial_access_to_clinics_table` criou a coluna com default
`active`, então toda clínica que já existia ficou fora do teste.

A clínica que nasce pelo cadastro público entra em teste sem flag, a menos que o e-mail já tenha
passado por outra clínica (seção "Um teste por e-mail e por CNPJ"): é a confirmação do e-mail que a
cria, e os 14 dias contam **da confirmação**, não do cadastro. O link pode ser aberto horas depois do
formulário, e esse tempo não sai do teste de quem ainda nem tinha conta. O caminho está no
[documento 8](08-provisionamento-clinica.md), seção "Cadastro público".

A terceira coluna, `trial_deletion_warned_at`, guarda quando a clínica foi avisada da eliminação, no
e-mail dos owners ativos ou, sem owner ativo que receba, de um admin ativo.

### O status efetivo

Uma clínica `trial` cuja data de fim já chegou é tratada como `trial_expired` **antes** de a rotina
gravar a mudança. A regra está em `ClinicAccessService::statusAt` (com o
`ClinicTrialService::isTrialRunning`), e é ela que o `/me`, os portões de acesso e o cadastro pelo
portal consultam. Sem isso o bloqueio dependeria do horário do cron: a clínica escreveria entre o fim
do teste e a próxima execução das 04:00 UTC.

O status gravado continua importando para a rotina, que é quem registra a transição na trilha.

### O que o `/me` mostra

O bloco `clinic` do `GET /api/v1/me` ganhou `access`, montado por `ClinicAccessService::accessOf`. No
teste ele tem estas três chaves e as três datas da assinatura (`current_period_end`, `grace_ends_at` e
`blocked_at`) nulas:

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

O plano efetivo da clínica em teste é o Profissional, e o `/me` diz em `clinic.plan.recommended` qual
plano o uso dela indica ([documento 19](19-assinatura-e-cobranca.md), "O plano efetivo").

## Um teste por e-mail e por CNPJ

O teste sai uma vez por e-mail de owner e uma vez por CNPJ, inclusive depois de a clínica que o
usou ser eliminada. A eliminação apaga a clínica e o usuário de vez, o que libera o CNPJ e o e-mail
para as conferências de unicidade do `clinic:provision` e do cadastro público. O que fica para
reconhecê-los é a **impressão**, na tabela global `trial_fingerprints`.

### A impressão

Cada linha guarda o tipo (`email` ou `document`, enum `TrialFingerprintKind`), o resumo, a clínica
que informou o dado (`origin_clinic_id`) e a data. O resumo é um HMAC-SHA256
(`TrialFingerprintDigest`) com a chave `trial.fingerprint_key`, que é a `TRIAL_FINGERPRINT_KEY` ou,
sem ela, a `APP_KEY`. Hash sem chave não serviria: o espaço de CNPJs é pequeno o bastante para um
dicionário. A troca da chave em uso faz o sistema esquecer quem já passou pelo Luxclin, e é por isso
que a chave própria existe: com ela, a `APP_KEY` pode ser rotacionada sem levar a antifraude junto. A
condição é a `TRIAL_FINGERPRINT_KEY` estar preenchida **antes** da primeira impressão gravada, ou
seja, antes de subir a versão que grava impressões. Preenchê-la depois equivale a trocar a chave em
uso: as impressões gravadas com a `APP_KEY` deixam de casar, e a antifraude recomeça do zero
([deploy](../deploy.md), seção "Variáveis relevantes só em produção").

As clínicas criadas antes da tabela não têm impressão: a migration
`2026_10_09_000004_create_trial_fingerprints_table` não preenche nada para trás. O e-mail e o CNPJ
delas só passam a contar quando forem informados de novo (no passo de dados ou nas configurações, que
gravam o CNPJ).

Antes do resumo, o CNPJ perde a máscara (`Cnpj::normalize`). O e-mail vai para minúsculas, sem
espaços nas pontas, e a parte local perde o `+sufixo` em **qualquer** domínio, não só no Gmail. No `gmail.com` e no `googlemail.com`, que
entregam na mesma caixa, a parte local também perde os pontos e o domínio vira `gmail.com`:
`Ana.Paula+promo@googlemail.com` e `anapaula@gmail.com` têm a mesma impressão. Essa normalização é
só daqui; o `Email::normalize`, que serve para enviar e autenticar, continua só em minúsculas.

A tabela não tem `clinic_id` nem chave estrangeira para `clinics`, de propósito: a eliminação apaga
toda linha com `clinic_id` da clínica, e a impressão precisa ficar. O `origin_clinic_id` serve só
para tirar da conferência o que a própria clínica já informou.

### Quando ela é gravada e conferida

A impressão é gravada **sempre que o dado é informado**, mesmo que nada mude no teste:

| Onde | Grava | Confere e, se outra clínica já informou o dado |
|---|---|---|
| Criação da clínica (`clinic:provision` e confirmação do cadastro público) | e-mail do owner e CNPJ, se houver | com `--trial` ou no cadastro público, a clínica nasce `trial_expired`, com `trial_ends_at` no instante da criação |
| Passo de dados do onboarding (`POST /onboarding/clinic`) | CNPJ | o teste que estiver correndo termina na hora |
| Configurações da clínica (`PUT /clinic/settings` com `document`) | CNPJ | o teste que estiver correndo termina na hora |

Só o e-mail do owner que criou a clínica ganha impressão. Owner convidado depois e troca de e-mail
de usuário não gravam nada. Como a criação grava também a clínica sem `--trial`, o e-mail ou o CNPJ de
uma clínica que nunca esteve em teste também tira o teste de uma clínica nova: a regra é "já passou
pelo Luxclin", não "já teve teste".

Conferência e gravação de uma mesma impressão são serializadas por um advisory lock de transação do
PostgreSQL sobre o resumo (`TrialFingerprintRepository::lockForTransaction`), tomado antes da
conferência e solto no commit. Sem ele, dois cadastros confirmados ao mesmo tempo com apelidos do
mesmo e-mail (`ana+1@gmail.com` e `ana+2@gmail.com`) conferiam cada um antes de o outro gravar, e os
dois ganhavam o teste. A criação trava só o e-mail. O CNPJ dispensa o lock, porque o índice único de
`clinics.document` já impede duas clínicas com o mesmo, e travá-lo na criação deixava um deadlock
com o onboarding e as configurações, que gravam o CNPJ antes de conferir a impressão.

O que a própria clínica já informou não conta: trocar o CNPJ nas configurações e voltar ao antigo
não reinicia nem encerra nada. O CNPJ não é recusado por já ter passado por outra clínica. A unicidade entre
clínicas que existem continua sendo a única recusa. A clínica sem os 14 dias existe, termina o
onboarding (que fica fora do bloqueio de escrita) e pode converter.

O teste negado entra na trilha como `denied`, com o motivo em `reused` (`email` ou `document`). A
clínica que nasce sem teste tem `old = active`, o default da coluna antes da primeira transição,
como no `started`. Daí em diante ela segue o ciclo de qualquer `trial_expired`: aviso e eliminação
contam a partir do `trial_ends_at`.

A resposta do `POST /auth/register-clinic` continua cega: é a mesma para e-mail novo e para e-mail
que já passou por outra clínica. Quem descobre é o dono do endereço, no e-mail de confirmação, que
avisa que o endereço já passou por outra clínica no Luxclin e que a conta será criada sem o período de
teste gratuito. O `clinic:provision --trial` avisa o operador na saída.

Telefone e IP não entram na conferência.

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
recusa todo método que não seja GET, HEAD ou OPTIONS quando a clínica do usuário não escreve. O irmão
dele, `EnsureClinicReadable` (`clinic.readable`), recusa até a leitura, mas só da clínica `blocked`,
que é estado da assinatura ([documento 19](19-assinatura-e-cobranca.md)). Na clínica com o teste
vencido a recusa é esta:

```json
{
  "error": true,
  "code": "TRIAL_EXPIRED",
  "message": "O período de teste terminou. Seus dados seguem disponíveis para consulta e exportação.",
  "deletion_at": "2027-01-03T12:04:27.000000Z"
}
```

O status é 403. O `clinic.writable` deixa passar o método seguro sem consultar nada, mas o
`clinic.readable`, que roda antes dele no mesmo grupo, consulta a clínica e a assinatura em toda
requisição; os dois guardam o acesso calculado na requisição e o calculam uma vez só. Usuário sem
`clinic_id` passa pelos dois: quem responde a ele é o `permission:` da rota. A regra "a clínica pode
escrever?" tem uma fonte só, o `ClinicAccessService`, que os portões e o cadastro pelo portal usam.

### Onde ele está, e a ordem

- **Rotas internas:** no grupo de `routes/api.php` que já tinha o `onboarding.completed`, logo
  depois dele e do `clinic.readable`.
- **Portal:** no grupo autenticado de `routes/api/portal.php`, depois do `role:client`, do
  `onboarding.completed` e do `clinic.readable`, e antes do `plan.module:client_portal` e da
  permissão.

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

No portal o `role:client` vem primeiro: quem não é cliente daquele portal recebe `FORBIDDEN` antes
de descobrir que o teste da clínica venceu. O cliente legítimo recebe o `TRIAL_EXPIRED` com uma
mensagem neutra e sem o `deletion_at`, porque a situação comercial da clínica não é dele.

### O que fica aberto

| Rota | Por que |
|---|---|
| `routes/api/auth.php` inteiro (login, refresh, logout, troca de senha) | Fora do grupo. Quem está com o teste vencido precisa entrar para exportar |
| `GET /api/v1/me` e `POST /api/v1/me/email-change*` | Fora do grupo. O `/me` é por onde o frontend descobre o estado |
| `routes/api/onboarding.php` | Fora do grupo **de propósito**: owner de clínica vencida com o cadastro incompleto continua gravando os passos (senha, perfil, dados da clínica e preferências). A clínica do cadastro público nasce sem CNPJ, e é o passo de dados da clínica que o grava; sem ele, a clínica vencida não teria como chegar à assinatura. Os passos só gravam o cadastro e a configuração da própria clínica e do owner: senha, perfil, dados da clínica e, nas preferências, fuso, `opening_time`, `closing_time` e `uses_commission` na clínica e a janela de funcionamento em `clinic_business_hours`. Nenhum deles toca agenda, cliente, prontuário ou financeiro |
| `/api/v1/billing/*` | Fora do grupo: a clínica vencida consulta os planos e assina pelo checkout ([documento 19](19-assinatura-e-cobranca.md)) |
| `POST /api/v1/privacy/requests` | Direito do titular não para com o teste vencido. `withoutMiddleware(['clinic.readable', 'clinic.writable'])` no arquivo inteiro de `routes/api/privacy.php` |
| `GET` e `POST /api/v1/privacy/requests/clients/{client}` | O pedido que o titular faz por fora do sistema também é direito dele, e a clínica o registra e consulta com o teste vencido. Mesma exceção do arquivo; continuam o `onboarding.completed` do grupo e o `permission:privacy.manage` da rota |
| `POST /api/v1/privacy/requests/{id}/export` e `/anonymize` | A execução do pedido do titular é obrigação da clínica. Mesma exceção |
| `GET /api/v1/clients/{client}/medical-record.pdf`, `GET /api/v1/financial/export`, `GET /api/v1/commissions/export` | São GET, e nenhuma das três grava. É a exportação que a clínica tem até a eliminação |

No portal, o paciente segue consultando, mas não edita o perfil, não agenda e não cancela, e recebe
o mesmo `TRIAL_EXPIRED` com o `deletion_at`.

### O cadastro pelo portal

`POST /api/v1/portal/register` é público, então não há usuário para o middleware inspecionar. O
`PortalRegistrationService::register` recusa a clínica que não escreve com **422** em `clinic_id`,
`"Esta clínica não está aceitando novos cadastros pelo portal."`, do mesmo jeito que recusa a
clínica com o cadastro pendente, antes de enfileirar qualquer coisa
([documento 8](08-provisionamento-clinica.md), "Autocadastro do portal"). A mesma mensagem vale para a
clínica sem o módulo `client_portal` no plano.

A confirmação, `POST /api/v1/portal/register/confirm`, também é pública e confere a clínica de novo,
pela mesma regra: se o teste venceu entre o cadastro e o clique no link, a conta não é criada e a
resposta é a recusa genérica da confirmação, **422** em `token` (`"Não foi possível concluir o cadastro
com este link. Faça o cadastro de novo ou procure a clínica."`), e não a mensagem de `clinic_id`.

## A rotina diária

`clinic:process-trials` (`ProcessTrialsCommand` sobre o `TrialRoutineService`) roda às 04:00 UTC,
agendado em `routes/console.php` com `withoutOverlapping()` e `onOneServer()`. Cada execução
começa tentando de novo os arquivos que ficaram no storage em eliminações anteriores (seção "Arquivos
que não saem do storage") e depois faz quatro passos, nesta ordem:

1. **Lembra.** Clínica `trial` a 4 dias e a 1 dia do fim (`trial.ending_reminder_days`, contados no
   fuso da clínica) recebe o `TrialEndingNotification`, com a data do fim e o plano recomendado na hora
   do envio. Um lembrete por marco, e sai o mais próximo do fim que já chegou: a rotina parada no D-4
   que volta no D-3 ou no D-2 ainda manda o D-4; a que só volta no D-1 manda só o D-1.
2. **Vence.** Clínica `trial` com `trial_ends_at <= agora` passa a `trial_expired`, com o evento
   `expired` na trilha, e recebe o `TrialEndedNotification` (D0), com a data da eliminação e o plano
   recomendado.
3. **Avisa.** Clínica `trial_expired`, sem aviso e com `agora >= deletion_at - warning_days`
   recebe o `TrialDeletionWarningNotification` (seção seguinte), com a data da eliminação no fuso da
   clínica e a orientação de exportar ou assinar. Só com o e-mail já na fila grava, juntos,
   `trial_deletion_warned_at` e o evento `deletion_warned`.
4. **Elimina.** Clínica `trial_expired`, avisada, com `agora >= deletion_at` (já com o `max` da
   seção anterior), é apagada pelo `ClinicPurgeService`.

O D-4, o D-1 e o D0 seguem as regras de destinatário, marca e alerta dos avisos da assinatura
([documento 19](19-assinatura-e-cobranca.md), "E-mails"), com marca em `clinic_notice_marks`. Clínica
que já assinou saiu do teste e não recebe nenhum deles. O D0 que falha no despacho não segura o
vencimento: a clínica vence, a linha diz `teste vencido, mas o aviso do fim do teste falhou, ver log` e
o comando termina com código 1.

### Recuperação

A seleção de cada passo é por "já passou do prazo", não por "é hoje". Um dia sem cron, ou uma semana,
não pula nenhuma clínica: a próxima execução pega tudo o que ficou para trás, e numa única execução
uma clínica pode vencer e ser avisada. Eliminar na mesma execução não acontece, porque a eliminação
exige `warning_days` desde o aviso gravado.

Cada clínica roda isolada:

- **Relê com lock.** Entre a seleção e a gravação, a clínica é relida com `lockForUpdate` e a
  condição é conferida de novo. Uma conversão que chegue no meio vence, e a linha da saída diz
  `estado mudou antes do processamento, nada feito`. No aviso de eliminação a releitura acontece duas
  vezes: ao escolher os destinatários e de novo, depois do despacho, antes de gravar a marca. A
  conversão que chega entre a escolha e a gravação não impede o e-mail, que já saiu ou está saindo, mas
  a clínica convertida não recebe marca de eliminação: a linha diz `aviso de eliminação enviado, mas a
  clínica mudou (assinou) antes da marca` (seção "O e-mail sai antes da marca").
- **Falha numa não para as outras.** A exceção é logada com o `clinic_id` e o passo, a clínica sai
  como `falhou, ver log`, e o comando termina com `FAILURE` depois de processar o resto.

### Quem recebe o aviso, e a clínica retida

O aviso de eliminação vai para:

1. **Todos os owners ativos** que recebem e-mail (`TrialRoutineOutcome::Warned`);
2. **O admin ativo mais antigo** que recebe e-mail, quando não há owner ativo ou nenhum deles recebe
   (`TrialRoutineOutcome::WarnedAdmin`).

É a mesma regra dos avisos da assinatura (`ClinicRecipientService::noticeRecipients`). Owner ou admin
desativado fica de fora, e não toma a vez de ninguém: não consegue entrar para exportar o que o aviso
pede, e avisá-lo deixaria a clínica dada como avisada sem que nenhuma pessoa ativa soubesse da
eliminação.

"Recebe e-mail" é não estar bloqueado em `undeliverable_addresses`
([documento 12](12-email-transacional.md)): os destinatários são escolhidos sob o lock, sem gravar
nada, e o `notify` confere a guarda de novo na hora do despacho. A busca é pelo pivô de papéis com o `clinic_id`
explícito (`UserRepository::allByRoleInClinic`), que não depende do team corrente do Spatie, e por
isso funciona no comando artisan sem `setPermissionsTeamId`.

**Sem nenhum destinatário a clínica fica retida** (`TrialRoutineOutcome::Retained`): nada é gravado,
`trial_deletion_warned_at` continua nulo e sai um `warning` no log. A clínica é selecionada de novo no
dia seguinte e **nunca é eliminada**, porque eliminar sem o aviso despachado é exatamente o que a regra
existe para impedir. Ela fica em `trial_expired`, só leitura, até alguém agir, e:

- **O operador é alertado** pelo `OperatorAlerter` (`app/Services/Observability/`): `error` no log, que
  sobe ao Sentry, e e-mail para `billing.operator_alert_email` (`OPERATOR_ALERT_EMAIL`), sem dado
  pessoal, só o `clinic_id` e as datas. O mesmo alerta sobre a mesma clínica sai no máximo uma vez a
  cada 20 horas (`OperatorAlertType::throttleMinutes`, janela em cache): uma vez por execução diária,
  sem repetir em reexecução manual no mesmo dia. Sem e-mail configurado, só o log. Falha do próprio
  alerta, inclusive do cache, não derruba a rotina.
- **`clinic:retained-trials` lista as retidas:** as clínicas cujo aviso já devia ter saído e que não
  têm owner nem admin ativo com e-mail que receba.

As saídas e o que fazer com cada uma estão no runbook do `deploy.md`.

### O e-mail sai antes da marca

As filas têm `after_commit = false`: notificação despachada dentro de uma transação vai para o Redis
na hora, e uma transação revertida depois disso deixaria o e-mail saindo sem nada gravado. E a marca
gravada antes do e-mail é pior, porque marca sem e-mail leva à eliminação de quem nunca foi avisado,
prontuário incluso. Por isso o aviso tem três passos, e nenhum deles põe e-mail dentro de transação:

1. **Escolhe, sob lock, sem gravar nada:** relê a clínica, confere a condição e escolhe os destinatários.
2. **Despacha fora de transação** o `TrialDeletionWarningNotification`, um por destinatário.
3. **Grava, numa transação nova e sob lock:** relê a clínica, confere a condição de novo e só então
   grava **juntos** `trial_deletion_warned_at` e o evento `deletion_warned`. Se a clínica mudou no
   meio (convertida, por exemplo), não grava nada.

A data prometida no e-mail e a marca saem do mesmo instante da execução, então o `deletion_at` que a
clínica passa a ter é exatamente o que o e-mail diz.

Nenhuma falha deixa marca sem e-mail. O que pode acontecer:

- o despacho lança exceção antes de sair para alguém (fila fora, configuração de e-mail recusada): nada
  gravado, `falhou, ver log`, e a clínica volta no dia seguinte;
- o despacho sai para parte dos destinatários e falha nos demais: a marca é gravada com quem já recebeu,
  os demais ficam sem o aviso, para não repetir a quem recebeu, e a linha diz `aviso de eliminação
  enviado só a parte dos destinatários, marca gravada` e conta como falha;
- a guarda descarta todos os endereços entre a escolha e o despacho: nada sai e nada é gravado,
  `estado mudou antes do processamento, nada feito`;
- a clínica muda (assina) entre a escolha e a gravação: o e-mail saiu e a marca não é gravada, o que
  é o certo para quem assinou;
- o passo 3 falha, ou o processo cai entre o despacho e o passo 3: o e-mail já saiu e nada foi
  gravado, e a clínica volta no dia seguinte.

O risco que sobra é **e-mail de aviso repetido**: no dia seguinte, depois de uma falha no passo 3, com a
data recalculada a partir do novo aviso, que nunca é anterior à do primeiro; e no mesmo dia, quando uma
execução manual roda junto com a do agendador. O `withoutOverlapping()` só vale entre execuções do
agendador: as duas escolhem a mesma clínica, uma depois da outra, despacham as duas, e a segunda
encontra a marca já gravada e termina sem marca nova. Eliminar sem aviso despachado não acontece por
nenhum desses caminhos.

## A eliminação

`ClinicPurgeService::purgeIfDue` trabalha sempre com `clinic_id` explícito: fora de requisição não
há usuário autenticado, e o `HasTenantScope` não filtra nada ([documento 2](02-multi-tenancy.md)).

A clínica que já assinou nunca entra aqui. Além do prazo e do aviso, a condição exige que ela nunca
tenha tido assinatura (`clinic_subscriptions`), pagamento (`billing_payments`) nem checkout pendente,
e as duas tabelas têm chave estrangeira `restrict` para `clinics`. O checkout pendente de uma clínica
cujo prazo já venceu é descartado pela rotina da assinatura (`billing:process`, às 04:15 UTC), e a
eliminação acontece na execução seguinte ([documento 19](19-assinatura-e-cobranca.md)).

Por isso o `ClinicPurgeRepository` não apaga nada de cobrança (`clinic_subscriptions`,
`billing_payments`, checkouts), e isso não é lacuna: a clínica que tem alguma dessas linhas não passa
pelo `ClinicTrialService::isDueForPurge`, e a chave estrangeira `restrict` recusaria a eliminação se
passasse. O pentest de 13/11/2026 apontou a ausência; ficou registrada aqui, sem correção.

Dentro de uma transação, com a clínica relida sob lock e a condição conferida de novo:

1. **Coleta os arquivos.** Caminho e disco de `clinical_record_photos` (original e miniatura), de
   `client_documents`, inclusive os de registro com soft delete, e o CSV de todo pedido de
   `client_exports` da clínica, pelo caminho derivado do pedido (`ClientExportPath`) e no disco
   gravado nele, com ou sem `path`, porque o job interrompido deixa o arquivo no disco sem gravar o
   `path`. O pedido que nunca gerou arquivo entra igual, e o arquivo ausente conta como apagado. Se
   a eliminação levar o pedido enquanto o job ainda gera o arquivo, o job confere o pedido depois de
   gravar e, sem ele, apaga o que acabou de gravar; na falha do job, o arquivo é apagado mesmo sem
   o pedido.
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
7. **Registra os arquivos coletados como pendentes** em `pending_file_deletions`.

Depois do commit: limpeza do cache de permissões do Spatie, os arquivos no storage, um por um, o
evento `purged` e o `Log::info` com o `clinic_id` e as contagens. Arquivo que sai do storage sai
também da tabela de pendências; o que não sai não desfaz nada, porque o banco já foi.

### Arquivos que não saem do storage

`pending_file_deletions` guarda disco, caminho, número de tentativas e a última tentativa. É global,
sem `clinic_id`: sobrevive à eliminação da clínica que tinha o arquivo, e caminho de arquivo não
identifica ninguém. O registro entra **dentro da transação** que apaga o banco, então nem uma queda
do processo entre o commit e o storage deixa arquivo sem rastro.

O `PendingFileDeletionService` faz as duas pontas: apaga logo depois do commit e, no começo de cada
execução da rotina, tenta de novo até 500 pendências, as menos tentadas primeiro. Arquivo que já não
existe conta como apagado. Cada falha soma uma tentativa e sobe um `error` no log por disco, com os
caminhos. A nova tentativa roda **antes** da eliminação do dia, então o que falhou hoje só é tentado
na execução seguinte. O arquivo órfão não expõe dado de outra clínica.

A anonimização do titular ([documento 7](07-lgpd-privacidade.md)) também apaga o storage depois do
commit, mas **não** usa esta tabela: lá não há pendência nem nova tentativa, e o arquivo que falha
continua só no disco.

### O evento `purged`

A trilha do teste (`log_name = trial`, enum `TrialActivity`) registra `started`, `denied`,
`converted`, `expired`, `deletion_warned` e `purged`, sem dado pessoal: só status de origem e
destino, datas e, no `denied`, o tipo do dado que já tinha passado por outra clínica. O
`purged` é o único que sobrevive à eliminação, e por isso não tem subject (a clínica não existe mais
para ser apontada). Ele leva nas propriedades o `clinic_id`, o status de origem, `trial_ends_at`,
`trial_deletion_warned_at` e as contagens: usuários, agendamentos, prontuários, entradas de
histórico, arquivos apagados do storage (`files`) e arquivos que ficaram pendentes (`files_pending`).
Por contar o que saiu de fato do storage, ele é gravado **depois do commit**, e não dentro da
transação, e por isso não é prova incondicional de que a eliminação aconteceu. Se o processo cair
durante a remoção dos arquivos, ou se o banco falhar ao tirar ou marcar uma pendência (`remove` ou
`recordFailedAttempt`), a clínica já foi apagada e o `purged` não é gravado. Na falha do banco, a
linha da clínica na saída é `falhou, ver log`, com a exceção e o `clinic_id` no log, e o comando
termina com `FAILURE`; na queda do processo não há linha nenhuma. Nesses casos o rastro da eliminação
é o log, a ausência da clínica no banco e as pendências que tiverem ficado em
`pending_file_deletions`.

### O que sobra

A eliminação apaga o que é da clínica. Cinco coisas ficam, de propósito ou por não serem dela:

- **As linhas `log_name = auth` sem subject.** As recusas de login (`login.failed` e
  `login.wait_opened`) gravam o `email_fingerprint` e o IP de quem tentou (`LoginAuditLog`), sem
  subject nem causer, porque a tentativa também acontece contra endereço que não é de ninguém. Não
  há como ligá-las à clínica sem guardar o e-mail em claro, que é o que o resumo existe para evitar.
  O IP é dado pessoal; a exceção está registrada no [documento 7](07-lgpd-privacidade.md).
- **`undeliverable_addresses`.** A tabela é global e guarda o endereço que devolveu, não a clínica
  ([documento 12](12-email-transacional.md)). Um owner com e-mail devolvido continua bloqueado.
- **As linhas de `pending_file_deletions`** dos arquivos que o storage recusou. A tabela é global, sem
  `clinic_id`, e guarda só disco e caminho; cada linha sai quando o arquivo some do disco, numa
  execução seguinte da rotina (seção "Arquivos que não saem do storage").
- **As linhas de `trial_fingerprints`** da clínica: o resumo do e-mail do owner que criou a clínica e de
  cada CNPJ que ela informou. Owner convidado depois e troca de e-mail não gravam impressão. Ficam de propósito, para que a mesma pessoa ou empresa não ganhe outro teste
  (seção "Um teste por e-mail e por CNPJ"). Guardam só o HMAC, nunca o dado em claro; a base legal e a
  retenção estão no [documento 7](07-lgpd-privacidade.md).
- **Os payloads de `failed_jobs`.** Job que esgotou as tentativas guarda a notificação serializada,
  com nome da clínica e destinatário. O `ProcessClinicRegistration`, que leva o cadastro público
  para a fila, guarda o que o formulário recebeu: nome da clínica, nome e e-mail de quem será o
  owner e o IP do aceite. Ele e as notificações com dado pessoal ou token vão cifrados, legíveis só
  com a `APP_KEY`; as linhas gravadas antes da cifra continuam em claro
  ([documento 7](07-lgpd-privacidade.md), "Jobs que falham"). A eliminação não toca nessa tabela.

A intenção de cadastro (`clinic_registration_intents`) não está na lista porque não sobrevive à
clínica: a confirmação copia o aceite dos termos (versão, data e IP) para `clinics.terms_version`,
`terms_accepted_at` e `terms_accepted_ip` e apaga a intenção na mesma transação que cria a clínica.
A prova do aceite passa a viver e morrer com a clínica, e sai na eliminação junto com ela. A
intenção que vence sem confirmação, e que nunca virou clínica, é apagada pela rotina diária
`clinic:discard-expired-registrations` ([deploy](../deploy.md), seção "Scheduler").

## A conversão

A clínica sai do teste de dois jeitos, ambos pelo `ClinicTrialService::convertLocked`, que aceita
`trial` ou `trial_expired`, passa para `active`, limpa `trial_deletion_warned_at` e grava o evento
`converted`, tudo na mesma transação da assinatura nova. A escrita volta na hora, sem perda de dado, e
a eliminação deixa de valer.

- **Pagamento pelo checkout.** O webhook (ou a verificação do owner, ou a reconciliação diária) confirma
  o pagamento no gateway e converte a clínica por `clinic_id`, com os dias que faltavam do teste somados
  ao primeiro período ([documento 19](19-assinatura-e-cobranca.md), "A ativação").
- **Comando do operador.** `clinic:convert-trial {cnpj} --plan=... --until=AAAA-MM-DD|--indefinite`
  (`ConvertTrialCommand`) relê a clínica com lock pelo CNPJ e cria uma assinatura manual do plano.
  Clínica já `active` ou CNPJ inexistente terminam com mensagem em português e `FAILURE`.

## Ressalva jurídica

A eliminação inclui o prontuário, o que contraria a guarda de 20 anos que o resto do sistema
respeita. A exceção e o motivo estão no [documento 7](07-lgpd-privacidade.md), e a revisão
jurídica precisa acontecer antes de o primeiro teste real chegar a 90 dias vencido.

---

*Referência de implementação: estado em `app/Enums/ClinicAccessStatus.php` e na migration
`2026_10_08_000001_add_trial_access_to_clinics_table`, status efetivo em
`app/Services/Clinic/ClinicAccessService.php`, regra em
`app/Services/Clinic/ClinicTrialService.php`, rotina em `app/Services/Clinic/TrialRoutineService.php`
e `app/Console/Commands/ProcessTrialsCommand.php`, lembretes em
`app/Services/Clinic/TrialReminderService.php`, destinatários em
`app/Services/Clinic/ClinicRecipientService.php`, retidas em
`app/Console/Commands/ListRetainedTrialsCommand.php`, alerta em
`app/Services/Observability/OperatorAlerter.php`, eliminação em
`app/Services/Clinic/ClinicPurgeService.php` e `app/Repositories/Eloquent/ClinicPurgeRepository.php`,
impressões em `app/Services/Clinic/TrialFingerprintService.php`, `app/Support/TrialFingerprintDigest.php`
e `app/Repositories/Eloquent/TrialFingerprintRepository.php`,
arquivos pendentes em `app/Services/Storage/PendingFileDeletionService.php`,
trilha em `app/Repositories/Eloquent/TrialAuditRepository.php`, bloqueio em
`app/Http/Middleware/ClinicAccessGate.php` e `app/Http/Middleware/EnsureClinicWritable.php`, avisos em
`app/Notifications/TrialEndingNotification.php`, `app/Notifications/TrialEndedNotification.php` e
`app/Notifications/TrialDeletionWarningNotification.php`. Testes em
`tests/Feature/Clinic/ClinicTrialCommandsTest.php`, `tests/Feature/Clinic/ClinicTrialWriteRestrictionTest.php`,
`tests/Feature/Clinic/ClinicTrialRoutineTest.php`, `tests/Feature/Auth/MeClinicAccessTest.php` e
`tests/Unit/Architecture/ClinicPurgeActivityCoverageTest.php`.*
