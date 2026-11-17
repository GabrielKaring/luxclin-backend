# 8. Provisionamento de clínica e convite de onboarding

## O problema

Até o provisionamento existir, não havia caminho de código que criasse uma clínica. Ela nascia pelo
`TestUsersSeeder` ou por `INSERT` manual — não havia endpoint, comando nem serviço. Um SaaS que não
sabe criar o próprio tenant não tem como receber cliente.

A clínica nasce **antes da compra**: pelo cadastro público, em teste gratuito, ou pelo
`clinic:provision`, que o operador roda em teste ou com uma assinatura manual. Quem vai operar a
clínica recebe um link para completar o cadastro. A compra vem depois, pelo checkout, e converte a
clínica que já existe ([documento 19](19-assinatura-e-cobranca.md), "A ativação"). O provisionamento
cria o tenant e emite o convite; a conclusão pelo link é outro assunto.

## O gatilho é adaptador, o serviço é o que fica

`ClinicProvisioningService` (`app/Services/Clinic/`) não conhece requisição HTTP nem payload de
gateway. Quem o chama é o comando `clinic:provision` e a confirmação do cadastro público (seção
"Cadastro público", abaixo), adaptadores finos sobre o mesmo serviço. O pagamento não provisiona
nada: o webhook confirmado no gateway passa pelo `SubscriptionSynchronizer`, que converte a clínica
existente por `clinic_id` (seção "Clínica em teste gratuito").

O gatilho manual não é paliativo. Com o checkout no ar, sobra caso para ele: cliente vendido por
fora, conta de cortesia, recuperação de suporte.

## A transação, e o que ela precisa lembrar

Clínica, papéis da clínica, usuário owner e o vínculo de papel nascem juntos ou não nascem:

```php
DB::transaction(function () {
    $clinic = $this->clinics->create([...]);

    $this->roles->provisionClinicRoles($clinic->id);

    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $owner = $this->users->create([... 'clinic_id' => $clinic->id ...]);
    $owner->assignRole('owner');
});
```

A chamada a `setPermissionsTeamId` é o detalhe que não pode faltar. O Spatie está configurado com
teams e `clinic_id` como chave (documento 4), e quem resolve o team numa requisição é o middleware
`SetPermissionTeamId` — que **não roda em comando artisan**. Sem a chamada explícita, o vínculo em
`model_has_roles` nasce com clínica nula, o provisionamento "passa", e o defeito só aparece semanas
depois, quando a dona da clínica loga e toma 403 em tudo. É falha silenciosa e tardia, o pior par
possível; por isso existe teste que verifica a coluna `clinic_id` do pivot.

Os papéis de equipe são da clínica (`roles.clinic_id` = clínica, documento 4), então o
provisionamento os cria antes de atribuir: `RoleRepository::provisionClinicRoles` grava `owner`,
`admin`, `professional` e `receptionist` com os defaults de `ClinicRole::defaultPermissions()`, e o
`owner` com a matriz inteira. O `assignRole('owner')` resolve o `owner` recém-criado porque o team
já é a clínica nova. As permissões precisam existir antes: elas vêm do `RolesAndPermissionsSeeder`,
e sem o catálogo no ambiente o `PermissionDoesNotExist` do Spatie é convertido em mensagem própria,
dentro da transação, e nada é gravado. O cache de permissões do Spatie é limpo depois do commit,
para que a primeira requisição da clínica já enxergue os papéis novos.

O `owner` atribuído aqui não entra na trilha de papéis (`log_name = permissions`): ela registra
decisão de permissão da equipe, e o dono nasce dono.

## O convite

O owner nasce **sem senha utilizável**: a coluna é `NOT NULL`, então grava-se um valor aleatório,
mesmo precedente do convite de usuário interno. Ele não consegue logar até concluir o cadastro.

O convite vive em `invitation_tokens`:

- **Só o hash é guardado.** O valor em claro existe entre a geração e o e-mail, e nunca volta ao banco.
- **O contexto fica na própria linha.** Um convite emitido para um fim não é aceito no outro, e a
  garantia está na consulta (`where context = ?`), não na lembrança de quem escreve o endpoint.
- **A validade vem de configuração** (`auth.onboarding_invite_expire_hours`, padrão 24 horas), e o
  prazo exibido no e-mail deriva dela — nunca literal no texto.

O convite de **usuário interno** continua no broker `invites` sobre `password_reset_tokens`. Não foi
migrado de propósito: dois armazenamentos separados já garantem, por construção, que um token não
abre a porta do outro, e unificar arrastaria o `SetPasswordController` e a tela `/set-password` do
frontend junto.

### O literal da rota é contrato

`ClinicOnboardingNotification::urlFor()` é o único lugar que monta `/onboarding?token=`. O serviço
precisa da URL para devolvê-la ao comando, e a notificação precisa dela para o botão do e-mail —
duplicar o literal significaria quebrar e-mail já enviado ao mudar um dos dois.

A URL leva **só o token**, sem o e-mail. O `/set-password` carrega o e-mail porque o broker do
Laravel indexa por ele; aqui a tabela é indexada por hash, então o parâmetro extra só vazaria dado.

## Reemissão

A emissão vive em `OnboardingInvitationIssuer`: ela descarta o convite pendente e emite outro, para
nunca haver dois links válidos. Dois caminhos a usam, com guardas diferentes — o comando, que
reconvida por CNPJ, e o pedido do próprio owner, por e-mail.

**O que bloqueia a reemissão é a conclusão do cadastro (`onboarding_step`), nunca o consumo do
convite.** A distinção é o ponto todo: consumido significa que o link virou sessão, não que o
cadastro terminou. Quem abre o link e fecha o navegador antes de definir a senha fica sem senha, sem
sessão e com o token gasto — travar aí o deixaria sem caminho de volta, resolvível só por
intervenção no banco. O guard olhou o consumo enquanto a marca de conclusão não existia; hoje ela
existe.

### Reenvio pedido pelo owner

`POST /api/v1/onboarding/resend` recebe um e-mail e responde sempre a mesma coisa. Endereço
desconhecido, usuário que não é owner, conta inativa e cadastro já concluído terminam iguais, em
silêncio: a resposta não pode virar consulta de quem tem conta no sistema.

O limite de taxa desta rota (`onboarding-resend`, definido no `AppServiceProvider`) conta em duas
chaves. Só por IP não protegeria o alvo real do abuso — a caixa
de entrada de quem recebe —, porque endereços rotativos furariam o teto; e ainda faria uma clínica
atrás de NAT gastar a cota coletivamente. O segundo limite é pelo hash do e-mail alvo.

## Por que o comando imprime a URL

A notificação é `ShouldQueue` e a fila é `database`. Sem worker, o e-mail fica na tabela `jobs` e
dizer "enviado" seria mentira — por isso o comando diz **enfileirado** e imprime o link. É o único
caminho de recuperação quando o e-mail não chega, e o cenário que ele evita é o mais caro do fluxo:
cliente pago sem acesso, sem ninguém saber.

## CNPJ

`App\Support\Cnpj` normaliza (remove máscara, aplica caixa alta) e valida pelos dígitos
verificadores, espelhando o par `Cpf`/`ValidCpf`.

Desde julho de 2026 as doze primeiras posições podem conter letras; só os dois verificadores
continuam numéricos. No cálculo, cada caractere entra como código ASCII menos 48 — o que dá 0-9 para
dígitos e 17-42 para letras. Por isso a normalização **preserva letras**: descartá-las, como se faz
com CPF, reprovaria todo CNPJ novo.

A unicidade de `clinics.document` é comparada sobre o valor normalizado. Gravar às vezes com máscara
e às vezes sem faria o mesmo CNPJ entrar duas vezes sem o índice único perceber — foi o que motivou
alinhar o seeder e a factory ao formato sem máscara.

### CNPJ no passo de dados da clínica

`POST /api/v1/onboarding/clinic` exige `document` de **toda** clínica, a do cadastro público, que
nasce sem CNPJ, e a do `clinic:provision`, que nasce com ele. O `ValidCnpj` confere os
verificadores, o `UniqueClinicDocument` recusa o CNPJ de outra clínica, e o
`ClinicOnboardingService::setClinicData` grava o valor normalizado, o mesmo formato do `provision`.

- **A recusa não identifica o dono.** O erro sai em `details.document` ("Este CNPJ já está
  cadastrado em outra clínica."), sem nome nem id. Quem preenche o passo pode ter acabado de se
  cadastrar pelo formulário público, e o nome da outra clínica seria dado de outro tenant. A mensagem
  do `clinic:provision` continua citando nome e id: ela só aparece para o operador, que precisa
  saber qual clínica já tem o documento.
- **Clínica removida conta.** O índice único inclui as linhas com `deleted_at`, então a regra também
  as conta. Ignorá-las não chegaria a 500, porque a violação do índice vira o mesmo erro de campo
  (item abaixo), mas o erro só viria na escrita, depois de os outros campos passarem: quem errou
  mais de um campo veria o do CNPJ só na tentativa seguinte.
- **O índice é a última guarda.** Duas clínicas que submetem o mesmo CNPJ ao mesmo tempo passam ambas
  pela validação; a violação do índice na escrita vira o mesmo erro de campo, não 500.
- **A clínica que já tem CNPJ só o reinforma.** A regra de unicidade desconsidera a própria
  clínica, e o serviço recusa em `details.document` um CNPJ diferente do cadastrado: ele foi
  conferido por quem provisionou, e o cadastro inicial não é caminho para trocá-lo. Para essa
  clínica, a tela envia de volta o `clinic.document` que o `GET /api/v1/me` devolve.
- **As mensagens moram no enum `ClinicDocumentRefusal`**, que a regra e o serviço usam: a recusa da
  validação e a da violação do índice saem com o mesmo texto sem o serviço depender de uma `Rule`.
- **Risco aceito: o passo responde se um CNPJ já é cliente.** A recusa não diz de quem é o
  documento, mas diz que ele está tomado, e o passo só avança quando o CNPJ é aceito, então um owner
  autenticado pode submeter CNPJs um atrás do outro e separar os que já têm clínica. O que limita a consulta é o
  `throttle:authenticated` das rotas do passo e o custo de conseguir uma sessão de owner, que passa
  pelo cadastro público e pelo limite de taxa dele (`clinic-registration`, seção "Abuso e repetição").
  O `PUT /api/v1/clinic/settings` responde a mesma coisa, sob o mesmo teto.

Depois deste passo a clínica do cadastro público passa a ser alcançada pelo `clinic:provision --resend`
e pelo `clinic:convert-trial`, que a localizam por CNPJ.

### CNPJ nas configurações da clínica

`PUT /api/v1/clinic/settings` aplica ao `document` as mesmas regras do passo do onboarding: `ValidCnpj`,
`UniqueClinicDocument` desconsiderando a própria clínica e contando as removidas, gravação sem máscara
pelo `ClinicSettingsService::update`, e a violação do índice convertida no mesmo erro de campo. A
diferença é que aqui o CNPJ **pode ser trocado**: outro CNPJ válido que não seja de outra clínica é
aceito, mas **não removido**: a clínica que já tem CNPJ e manda `null` (ou texto vazio, que chega como
`null`) recebe `422` em `details.document` ("O CNPJ da clínica não pode ser removido.",
`ClinicDocumentRefusal::REMOVAL`). Limpar o CNPJ liberaria o número para outra clínica e tiraria a
clínica do alcance do `clinic:convert-trial` e do `clinic:provision --resend`, que a localizam por
ele. A recusa é do `ClinicSettingsService::update`, que é quem conhece o CNPJ atual; por isso ela
chega depois da validação, e não junto com os outros erros de campo. A clínica sem CNPJ continua
podendo mandar `null`, sem efeito, e `document` ausente não mexe no campo (`sometimes`).

**Com assinatura paga pelo gateway, o CNPJ congela.** O cliente da clínica no gateway de pagamento é o
CNPJ, e trocá-lo com a assinatura viva desencontraria a cobrança. A regra `DocumentNotFrozen` recusa um
CNPJ diferente do atual com `422` em `details.document` ("O CNPJ não pode ser trocado enquanto a clínica
tem assinatura paga. Fale com o suporte para trocá-lo.", `ClinicDocumentRefusal::FROZEN`). Reinformar o
mesmo CNPJ passa. Não há comando para a troca ([documento 19](19-assinatura-e-cobranca.md), "O CNPJ
congela").

O `clinic:provision` também conta a clínica removida: o `findByDocumentIncludingTrashed` encontra a
dona do CNPJ mesmo com `deleted_at`, e o comando termina com a mensagem de CNPJ já usado, dizendo que a
clínica foi removida, em vez de estourar o índice na escrita.

## Clínica com o cadastro pendente

O middleware `onboarding.completed` (alias de `EnsureOnboardingCompleted`) barra, com `403` e o código
`ONBOARDING_INCOMPLETE`, qualquer rota de negócio de uma clínica que ainda não concluiu o cadastro.

A sessão emitida pelo convite existe para o owner atravessar os passos, não para operar a clínica:
sem a guarda, quem parou no meio agenda, fatura e convida gente com metade da configuração no lugar.
Deixar isso a cargo da tela seria delegar autorização a quem não a aplica.

O `GET /api/v1/me` fica **fora** da guarda de propósito — é por ele que o frontend descobre o passo
pendente e sabe que precisa levar o owner de volta ao cadastro. Os próprios endpoints de onboarding
também ficam de fora, pelo motivo óbvio.

A resposta inclui `onboarding_step`, para a tela saber onde retomar sem uma segunda chamada.

O portal do cliente é alcançado pela mesma regra: as rotas autenticadas entram na guarda, e o
registro — que é público e não tem usuário para o middleware inspecionar — recusa no
`PortalRegistrationService` com erro em `clinic_id` (seção "Autocadastro do portal"). Sem isso, saber
o UUID de uma clínica parada no meio do cadastro bastaria para criar conta de paciente nela.

A ordem dos middlewares é deliberadamente diferente nos dois lados. Nas rotas internas a guarda vem
**antes** da permissão, porque quem está ali é da clínica e a resposta útil é "termine o cadastro". No
portal ela vem **depois** do `role:client`: um cliente legítimo de clínica pendente recebe
`ONBOARDING_INCOMPLETE`, mas quem não é cliente daquele portal recebe `FORBIDDEN` e não fica sabendo
em que passo a clínica parou.

## Clínica em teste gratuito

`clinic:provision ... --trial` cria a clínica em teste gratuito (`access_status = trial`, com
`trial_ends_at` a 14 dias), e a linha `Acesso` da saída mostra o estado e a data de fim. Se o e-mail
do owner ou o CNPJ já passaram por outra clínica, mesmo eliminada, ela nasce `trial_expired`, e a
saída avisa (seção "Um teste por e-mail e por CNPJ" do [documento 18](18-teste-gratuito-ciclo-de-vida.md)).
Sem a flag a clínica nasce `active` e o comando exige o plano e o prazo de uma assinatura manual:
`--plan=essencial|profissional|premium` e `--until=AAAA-MM-DD` (último dia, no fuso da clínica) ou
`--indefinite`, com `--interval=monthly|annual` opcional. Sem eles nada é criado, porque clínica
`active` sem assinatura fica no plano Essencial. O `--trial` não vale com `--resend`, e as opções do
plano não valem com nenhum dos dois: o comando recusa.

A clínica sai do teste quando o owner assina pelo checkout e o pagamento é confirmado no gateway
([documento 19](19-assinatura-e-cobranca.md)). O operador também converte à mão com o
`clinic:convert-trial {cnpj} --plan=... --until=...|--indefinite`, por CNPJ, com as mesmas opções de
plano, que cria a assinatura manual na mesma transação. O ciclo inteiro, do bloqueio de escrita à
eliminação, está no [documento 18](18-teste-gratuito-ciclo-de-vida.md).

O provisionamento depende do catálogo de permissões: faltando no banco alguma permissão dos defaults,
como o `billing.manage`, que o `RolesAndPermissionsSeeder` cria, o `clinic:provision` termina com "O
catálogo de permissões não existe neste ambiente" e a transação é desfeita.

## Cadastro público

O formulário público (`POST /api/v1/auth/register-clinic`) não cria tenant: grava a intenção de
cadastro e manda o link de confirmação. O link leva à **mesma tela do convite**,
`/onboarding?token=` — `ClinicRegistrationConfirmationNotification::urlFor()` delega ao
`ClinicOnboardingNotification::urlFor()`, que continua sendo o único lugar que monta o literal.

### O formulário não diz quem já é cliente

A resposta é o mesmo `202`, com o mesmo corpo e os mesmos cabeçalhos, para endereço inédito e para
endereço que já pertence a um usuário, ativo, desativado ou removido (`emailExistsIncludingTrashed`).
Por isso o `RegisterClinicRequest` não usa o `UniqueEmail`: a recusa por e-mail duplicado
transformaria o formulário público em consulta de quem tem conta. A tela não tem erro de "e-mail já
cadastrado".

- **O tempo também não diz.** A requisição só valida e enfileira o `ProcessClinicRegistration`, igual
  para qualquer endereço. Consultar a conta, gravar a intenção e escolher o e-mail acontecem no job,
  fora do tempo de resposta. Medido em processo, gravar a intenção custa cerca de 1,5 ms de mediana;
  é pouco, mas é o tipo de diferença que dezenas de requisições separam do ruído.
- **Quem já tem conta recebe outro e-mail**, `ClinicRegistrationAccountExistsNotification`: nenhuma
  intenção é criada, e a mensagem orienta a entrar pelo login (o botão), a recuperar a senha por um
  link "Esqueci a senha" para `/forgot-password` do frontend e, para
  quem quer outra clínica, a se cadastrar com outro endereço. Ela não leva nada do formulário, que
  qualquer pessoa preenche com o e-mail de outra, e só repete o que o dono do endereço já sabe.
- **A conta removida recebe o mesmo e-mail.** Não mandar nada deixaria quem se cadastrou esperando
  um link que não vem; um texto próprio contaria ao titular o estado da conta. O e-mail genérico é
  verdadeiro para os três casos — o endereço está vinculado a uma conta — e o texto inclui o caminho
  de quem foi desativado: falar com o responsável pela clínica.
- **Os dois e-mails passam pelo mesmo caminho**: a consulta ao `DeliverabilityGuard` (endereço
  bloqueado não recebe nenhum dos dois) e a fila.
- **O domínio sem MX continua recusado na validação.** A `DeliverableEmailDomain` responde pelo
  domínio, não pela conta: dois endereços do mesmo domínio, um com conta e outro sem, recebem a
  mesma resposta.

A tela troca o token no `POST /api/v1/onboarding/session`, como faz com o convite. O
`ClinicOnboardingService::openInvitation` pergunta primeiro ao `ClinicRegistrationService::confirm`
se o token é de uma intenção; se for, o tenant nasce ali, e o resto segue o caminho do convite:

1. `ClinicProvisioningService::provisionConfirmedRegistration` cria clínica, papéis e owner pela
   mesma transação do `provision`, com o nome da clínica, o nome e o e-mail da intenção, em teste
   gratuito (ou já `trial_expired`, se o e-mail já passou por outra clínica), e emite o convite de onboarding **sem e-mail**
   (`OnboardingInvitationIssuer::issueUnsentFor`). Quem confirmou já está com o link aberto, e um
   segundo e-mail traria um link que a própria confirmação gasta em seguida.
2. A abertura avança o passo de `registered` para `setting_password` e troca o convite pelo grant
   `clinic_onboarding`. A resposta é a mesma do convite: tokens de sessão e `step`.

Tudo isso roda numa transação só. Se a troca pelo grant falha, a clínica, o owner e o convite
voltam junto, e a pessoa não fica com um tenant criado e sem sessão.

O que muda em relação ao `provision`:

- **Sem CNPJ.** A clínica nasce com `document` nulo; o CNPJ é obrigatório no passo de dados da
  clínica do onboarding (seção "CNPJ no passo de dados da clínica"). Até esse passo, o
  `clinic:provision --resend` e o `clinic:convert-trial`, que localizam a clínica por CNPJ, não a
  alcançam; o reenvio pelo próprio owner (`/onboarding/resend`) alcança.
- **Sem consulta de MX.** O endereço acabou de receber o link: a regra de domínio entregável já
  rodou no formulário, e a confirmação é a prova de que a caixa existe.
- **O teste conta da confirmação**, porque é nela que o `ClinicTrialService::start` roda.

Token que não é de convite nem de intenção recebe a mesma recusa do convite inválido.

### Abuso e repetição

- **Limite de taxa.** O `POST /api/v1/auth/register-clinic` usa o limiter `clinic-registration`
  (`AppServiceProvider`): 5 por minuto e 20 por hora por IP, e 3 por hora por endereço, contado pelo
  `Email::fingerprint` do que foi digitado, o mesmo teto por endereço do `onboarding-resend`. O teto
  por endereço protege a caixa de quem recebe o e-mail; o por IP segura quem gira endereços. O
  estouro responde `429` `TOO_MANY_REQUESTS` com `Retry-After`. A chave não consulta o banco, então
  endereço com e sem conta gastam o balde do mesmo jeito e recebem o mesmo `429`.
- **Repetir o cadastro reenvia o e-mail.** É assim que a tela oferece o "reenviar": o mesmo POST.
  Existe no máximo uma intenção por endereço (índice único em `email`), e o processamento grava por
  `upsert`: a intenção pendente é substituída com token novo, prazo renovado e os nomes e o aceite do
  envio mais recente. O link anterior deixa de valer, porque só o hash do token novo fica guardado. O
  aceite novo substitui o antigo porque é o que a pessoa deu ao pedir o link que ela vai abrir. A
  resposta é o mesmo `202`, e a decisão continua no job; por isso o job repetido pela fila também não
  duplica nada, só troca o token.
- **A intenção vence.** O prazo é `AUTH_REGISTRATION_INTENT_EXPIRE_HOURS` (48h). Intenção vencida
  não confirma: o `POST /api/v1/onboarding/session` responde a recusa do convite inválido e não cria
  nada.
- **Confirmar duas vezes cria uma clínica só.** A confirmação trava a linha da intenção
  (`lockForUpdate`) dentro da transação da abertura do link, copia o aceite para a clínica e apaga a
  intenção na mesma transação. O link reaberto, inclusive ao mesmo tempo, não acha mais a intenção e
  recebe a recusa do convite inválido. Endereço que ganhou conta por outro caminho entre o cadastro e
  a confirmação recebe a mesma recusa, em vez de colidir no índice de `users.email`.
- **A prova do aceite fica na clínica.** `clinics.terms_version`, `terms_accepted_at` e
  `terms_accepted_ip` recebem o aceite da intenção na confirmação; são nulos na clínica do
  `clinic:provision`, que não passa pelo formulário. O IP fica fora do histórico da clínica
  ([documento 7](07-lgpd-privacidade.md), "Quais campos cada model manda para o histórico").
- **A vencida é apagada.** `clinic:discard-expired-registrations` roda todo dia e apaga as intenções
  com `expires_at` vencido, que ganhou índice para isso ([deploy](../deploy.md), seção "Scheduler").

## Autocadastro do portal

O paciente se cadastra no portal pelo link que a clínica divulga, `/register/patient?clinic=<uuid>` no
frontend, que manda o `clinic_id` no corpo do `POST /api/v1/portal/register`. O formulário recebe
`name`, `email`, `cpf`, `phone` (opcional) e `clinic_id`, **sem senha**, e não cria usuário: o
`PortalRegistrationService` grava uma intenção e manda o link de confirmação. A senha é definida na
confirmação, na tela `/register/patient/confirm?token=` do frontend, e é ali que a conta nasce. Nenhuma
credencial fica guardada antes de o dono da caixa abrir o link, pelo mesmo critério do cadastro de
clínica.

A tela de confirmação fica fora do prefixo `/portal` de propósito: no frontend esse prefixo é privado, e
quem chega pelo link ainda não tem sessão.

### O autocadastro do portal não diz quem já é paciente

O critério é o da seção "O formulário não diz quem já é cliente", aplicado ao portal:

- **Mesma resposta para todo endereço.** `202` com `{"data": {"message": "Enviamos um e-mail para
  você confirmar o cadastro."}}`, os mesmos cabeçalhos, para endereço inédito e para endereço com
  conta ativa, desativada ou removida. O `PortalRegisterRequest` não usa o `UniqueEmail`.
- **O tempo também não diz.** A requisição valida, confere a clínica e enfileira o
  `ProcessPortalRegistration`. Consultar a conta (`emailExistsIncludingTrashed`), gravar a intenção e
  escolher o e-mail acontecem no job.
- **Dois e-mails, pelo mesmo caminho.** Endereço com conta recebe o
  `PortalRegistrationAccountExistsNotification`, que orienta a entrar pelo login, a recuperar a senha
  por `/forgot-password` e, se a conta foi desativada, a falar com a clínica; nenhuma intenção é criada.
  Ele não repete nada do formulário, que qualquer um preenche com o endereço de outra pessoa. Endereço
  sem conta recebe o `PortalRegistrationConfirmationNotification`, com o nome da clínica e o link. Os
  dois passam pelo `DeliverabilityGuard::notifyAddress`: endereço bloqueado não recebe nenhum deles.
- **O CPF não é consultado no formulário.** Ele vai para a intenção em dígitos e só é conferido na
  confirmação, onde o CPF com ficha da recepção vira pedido de vínculo. Recusar aqui uma ficha que já
  tem acesso diria a qualquer um que aquele CPF é paciente da clínica.

### O que continua respondendo 422

- **Formato** de `name`, `email`, `cpf` (`ValidCpf`) e `phone`.
- **Domínio que não recebe e-mail** (`DeliverableEmailDomain`). Responde pelo domínio, não pela conta.
- **Clínica inexistente** (`ClinicExists`). O `clinic_id` vem do link da clínica, é UUID v7 e não se
  adivinha; quem tem o link é paciente que a clínica convidou. Responder "esta clínica não existe" não
  conta nada sobre pessoa nenhuma.
- **Clínica com o cadastro pendente** (`Esta clínica ainda não está atendendo pelo portal.`) **ou que
  não escreve, seja pelo teste gratuito vencido, seja pela assinatura suspensa, cancelada ou bloqueada,
  ou sem o módulo `client_portal` no plano** (`Esta clínica não está aceitando novos cadastros pelo
  portal.`, a mesma mensagem para o acesso e para o plano), as duas em
  `clinic_id`. Também revelam o estado da clínica, e não o de uma pessoa, então ficam na requisição,
  antes do dispatch: deixar para o job faria o paciente esperar um e-mail que não vem. A checagem é
  regra de negócio e mora no `PortalRegistrationService`, não no Request.

### A confirmação

A tela `/register/patient/confirm?token=` manda `token`, `password` e `password_confirmation` para o
`POST /api/v1/portal/register/confirm`, público. A senha segue o `Password::defaults()`, com os erros em
`password` como em toda troca de senha. O `PortalRegistrationService::confirm` faz numa transação só:

1. busca a intenção pelo hash do token, entre as ainda no prazo, e trava a linha
   (`findUnexpiredByTokenForUpdate`);
2. confere de novo que o endereço não tem conta (`emailExistsIncludingTrashed`);
3. confere de novo a clínica, pela mesma regra do formulário: cadastro concluído, escrita liberada e o
   módulo do portal no plano;
4. procura a ficha com o CPF da intenção na mesma clínica, lida com trava
   (`findByCpfAndClinicForUpdate`), e segue por um de dois caminhos. A ficha excluída libera o CPF, então
   a clínica pode ter uma ficha excluída e uma não excluída com o mesmo CPF: a leitura prefere a não
   excluída, e só devolve a excluída quando ela é a única;
5. apaga a intenção, nos dois caminhos: o link vale uma vez só.

**Sem ficha, a conta nasce.** O usuário é criado com nome, e-mail, CPF e telefone da intenção, o e-mail
é marcado como verificado, porque abrir o link é a prova de que a caixa é de quem se cadastrou, e ganha
o papel `client` com o team da clínica. Depois do commit, a escrita de senha vai para a trilha
(`password.changed`, origem `portal_register`) e a sessão é aberta pelo `AuthService::login`. A resposta
é `201` com `{"data": {"user": ..., ...tokens}}`, no formato do login. A trilha fica fora da transação
porque uma falha dela não pode desfazer a conta.

**Com ficha que aceita vínculo, a ficha não muda.** Ficha ativa, não removida e ainda sem e-mail e sem
senha não é mais vinculada na confirmação: o pentest de 13/11/2026 mostrou que bastava saber o CPF de uma
paciente para tomar a ficha dela, com o prontuário, cadastrando-se no portal com outro e-mail. O
cadastro vira um **pedido de vínculo** (`portal_link_requests`, seção "O pedido de vínculo"), com nome,
e-mail e telefone da intenção, o telefone como veio, e a senha guardada só em hash (cast `hashed` do
`PortalLinkRequest`). Nenhuma sessão é aberta. A resposta é `202`:

```json
{"data": {"status": "pending_approval", "message": "Recebemos seu cadastro. A clínica vai conferir seus dados e liberar o acesso ao portal; avisaremos por e-mail."}}
```

A diferença entre o `201` e o `202` conta a quem controla a caixa que o CPF digitado tem ficha na
clínica. É aceita: só chega aqui quem abriu o link no próprio e-mail, sob o limiter da confirmação, e a
ficha continua fechada até a equipe conferir. Mais de um pedido pendente para a mesma ficha é aceito,
vindo de cadastros diferentes: se o segundo substituísse ou barrasse o primeiro, quem chegasse antes
bloquearia ou sobrescreveria o pedido da paciente real.

**A recusa é uma só.** Token inexistente, vencido ou já usado, CPF cuja ficha já tem acesso, está
inativa ou foi removida (sem outra ficha não removida com o mesmo CPF), endereço que ganhou conta entre o
cadastro e a confirmação e clínica que deixou de aceitar cadastro respondem o mesmo `422` `VALIDATION_ERROR`, em `token`: `Não foi possível concluir o
cadastro com este link. Faça o cadastro de novo ou procure a clínica.` Nesses casos nenhum pedido é
criado e a intenção fica. O link é tudo o que a pessoa apresenta, e dizer qual parte falhou contaria o
estado da ficha. Só chega a essa resposta quem controla a caixa que recebeu o link, e sob o limiter
`credential-exchange`, o mesmo do `/auth/set-password`, que conta por token e por IP.

**Confirmar duas vezes cria uma conta só.** A trava da intenção serializa as confirmações do mesmo
link: a primeira cria a conta, ou o pedido, e apaga a intenção, e as outras não acham mais a intenção e
recebem a recusa.

**A confirmação espera a aprovação em curso.** A ficha lida com `FOR UPDATE` é a mesma linha que a
aprovação trava: a confirmação que chega durante uma aprovação da mesma ficha espera o commit e, ao ler,
encontra o e-mail já gravado e recebe a recusa. Sem ficha, ou com o mesmo endereço em clínicas
diferentes, quem decide é o índice único (`users.email`, ou `clinic_id` e `cpf` entre as fichas não
excluídas): a violação de
unicidade de quem chega depois vira a mesma recusa, e não um `500`.

### O pedido de vínculo

A equipe decide os pedidos por três rotas em `routes/api/clients.php`, atrás de `auth:api`,
`throttle:authenticated`, `onboarding.completed`, `clinic.readable` e `clinic.writable` (que só barra
as escritas), do módulo `client_portal` do plano (`PLAN_UPGRADE_REQUIRED` antes da permissão) e de
`patients.edit` (`FORBIDDEN`). Por padrão a permissão vem com owner, admin e recepção.

- **`GET /api/v1/portal-link-requests?status=`** lista os pedidos da clínica, paginados, do mais antigo
  para o mais recente; `status` é `pending` (padrão), `approved` ou `rejected`. Cada item traz o que a
  pessoa informou no portal (`name`, `email`, `phone`), a ficha (`client.id`, `client.name` e
  `client.cpf`, completo para quem tem `patients.view-identity` e parcial para os demais, como no
  `ClientResource`) e a decisão (`decided_at`, `decided_by_name`). O hash da senha nunca sai.
- **`POST /api/v1/portal-link-requests/{id}/approve`**: o `PortalLinkRequestService::approve` trava a
  ficha antes de tudo (`findInClinicWithTrashedForUpdate`) e, depois, o pedido, e reconfere os dois sob
  a trava. Grava na ficha o e-mail do pedido, o hash da senha em `users.password` (o cast `hashed` não
  refaz o hash de um valor já em hash, então a paciente entra com a senha que escolheu no cadastro) e o
  telefone, quando veio; marca o e-mail como verificado e dá o papel `client`. O pedido fica `approved`,
  com `decided_by` e `decided_at`, e os outros pendentes da mesma ficha ficam `rejected`. O hash da
  senha é anulado no pedido aprovado e em cada recusado, porque decidido o pedido ele não serve mais.
  Depois do commit, a escrita de senha vai para a trilha (`password.changed`, origem
  `portal_link_approved`, primeiro acesso, com a ficha como titular e quem aprovou como autor) e a
  paciente recebe o `PortalAccessApprovedNotification`, em fila e cifrado, no e-mail do pedido. Responde
  `200` com o pedido.
- **`POST /api/v1/portal-link-requests/{id}/reject`** marca o pedido como `rejected` e anula o hash da
  senha dele, sem tocar a ficha e sem e-mail. Os outros pendentes da ficha continuam pendentes.

Os conflitos respondem `409` `RESOURCE_CONFLICT`, sem mudar nada: `Este pedido já foi decidido.` (aprovar
ou recusar pedido que não está mais pendente), `A ficha já tem acesso ao portal.` (aprovar quando a ficha
ganhou e-mail ou senha, foi desativada ou removida) e `O e-mail deste pedido já está em uso.` (o e-mail
ganhou conta depois do cadastro; quem decide é o índice único de `users.email`). Pedido de outra clínica
responde `404`.

**Duas aprovações da mesma ficha terminam em uma.** As duas travam a mesma linha de `users`; a segunda
espera, relê o pedido já recusado pela primeira e recebe o `409`. A recusa trava só o pedido, então
aprovar e recusar ao mesmo tempo não se travam em ciclo.

**Fica para depois:** a equipe não recebe e-mail quando chega pedido, só vê a fila no painel; e o pedido
pendente não expira, fica na fila até alguém decidir.

### Repetição, abuso e descarte

- **Limite de taxa.** O limiter `portal-register` mantém 30 por minuto e 60 por hora por IP e ganha 3
  por hora por endereço, pelo `Email::fingerprint` do que foi digitado, o mesmo teto do
  `clinic-registration`. A chave não consulta o banco: endereço com e sem conta gastam o balde igual.
- **Reenviar substitui.** Existe no máximo uma intenção por endereço em cada clínica (índice único em
  `clinic_id` e `email`), e o job grava por `upsert`: nome, CPF, telefone, token e prazo são os do
  envio mais recente, e só o link mais recente vale.
- **A intenção vence em `AUTH_REGISTRATION_INTENT_EXPIRE_HOURS`** (48h), a mesma variável do cadastro
  de clínica. A vencida é apagada pelo `portal:discard-expired-registrations`, todo dia às 04:35 UTC
  ([deploy](../deploy.md), seção "Scheduler"). É um comando irmão, e não o
  `clinic:discard-expired-registrations` generalizado: as duas intenções são de domínios diferentes,
  com serviços diferentes, e cada falha aparece no log com o nome da rotina que falhou. O CPF é dado
  pessoal de quem ainda não confirmou nada; apagar ao vencer é o que limita o tempo que ele fica
  guardado sem titular.
- **A intenção tem `clinic_id`**, com chave estrangeira em cascata: a eliminação da clínica a leva
  junto. O model usa o `HasTenantScope`, que não muda nada nos caminhos atuais quando não há bearer (job,
  comando e rota pública chamada sem `Authorization`), e impede que uma leitura feita com sessão de equipe
  enxergue intenções de outra clínica. A trait lê o `Auth::guard('api')->user()`, que resolve o bearer
  mesmo em rota sem `auth:api`: a confirmação chamada com o bearer de alguém da equipe de outra clínica
  não acha a intenção e responde a recusa genérica em `token`.
- **O payload da fila é cifrado.** O `ProcessPortalRegistration` implementa `ShouldBeEncrypted`, porque
  leva o CPF digitado, e o payload fica no Redis e, se o job falhar, em `failed_jobs`.
