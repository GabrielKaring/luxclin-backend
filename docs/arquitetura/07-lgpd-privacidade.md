# 7. Privacidade e LGPD: anonimização do titular

## Por que anonimizar em vez de apagar

Quando um cliente pede para excluir seus dados (um direito garantido pela LGPD), o pedido parece
simples: apagar o cliente e tudo que é dele. Mas na saúde existe uma obrigação que puxa para o
lado oposto — o prontuário do paciente **precisa ser guardado por muitos anos** (a norma do
conselho de medicina exige a retenção, hoje por 20 anos). Ou seja: apagar tudo desrespeitaria a
guarda obrigatória do prontuário; e manter o prontuário com o nome da pessoa desrespeitaria o
direito dela de ser esquecida.

A própria LGPD dá a saída para esse impasse: a **anonimização**. Em vez de apagar, tornamos a
pessoa não identificável — o registro clínico continua existindo, mas ninguém consegue mais dizer
de quem ele é. Um dado anonimizado deixa de ser um dado pessoal, então some da preocupação da lei
sem que o histórico médico seja destruído.

Por isso o luxclin **não apaga o cliente** num pedido de exclusão. Ele **anonimiza a pessoa e
mantém o conteúdo clínico**, agora sem dono identificável.

## Fundamentação jurídica (base legal da decisão)

Esta seção sustenta, com base normativa, *por que* a exclusão foi implementada como anonimização —
e por que não seria possível "fugir" dessa obrigação por outro caminho (por exemplo, uma cláusula
no termo de uso dizendo que o sistema é um mero intermediário que não retém dados).

**1. O dever de guardar o prontuário não nasce da LGPD — nasce da norma médica.** A retenção mínima
do prontuário é imposta pela **Resolução CFM nº 1.821/2007** e pela **Lei nº 13.787/2018**, que trata
da digitalização e da guarda do prontuário em meio eletrônico (guarda por prazo na casa de décadas —
no mínimo 20 anos a partir do último registro), como obrigação do profissional/estabelecimento de saúde.
É uma obrigação legal que independe da vontade do titular ou do desenvolvedor do software.

**2. A LGPD reconhece e acomoda essa retenção.** O **art. 16, I** da Lei 13.709/2018 autoriza a
conservação de dados **para o cumprimento de obrigação legal ou regulatória** pelo controlador,
mesmo após o término do tratamento. Ou seja, o direito de eliminação do titular (**art. 18, VI**)
**não é absoluto**: ele cede diante de uma guarda obrigatória por lei. A anonimização (**art. 5º,
XI**, e **art. 12**) é o mecanismo que a própria lei oferece para reconciliar os dois lados —
dado anonimizado deixa de ser dado pessoal e sai do escopo da LGPD, preservando o histórico clínico.

**3. Papel na LGPD é definido pelos fatos, não pelo contrato.** Quem trata dado pessoal é
**controlador** (decide finalidade e meios) ou **operador** (trata em nome do controlador) —
**arts. 5º, VI e VII, e 37 a 39**. Esse enquadramento decorre da conduta real, não do rótulo que se
dá a si mesmo. Declarar-se "intermediário que não retém dados" **num termo de uso não afasta a
responsabilidade** se, de fato, o sistema **persiste** os prontuários no banco: a realidade técnica
prevalece, e uma cláusula que o código desmente tende a **agravar** a responsabilidade, não a
excluí-la. No arranjo típico deste produto, a **clínica é a controladora** (decide coletar o
prontuário e para quê) e o **luxclin é operador** — mas o operador mantém deveres próprios de
segurança e de tratar conforme instrução (**art. 39**) e responde solidariamente (**art. 42**),
e o sistema precisa **tecnicamente suportar** a retenção e o atendimento de direitos para que a
clínica consiga cumprir a lei.

**Conclusão:** implementar exclusão como anonimização não é excesso de zelo — é o desenho que
**maximiza a conformidade**, conciliando o dever de guarda (CFM) com o direito de eliminação
(LGPD art. 18) exatamente pela via que a LGPD prevê (arts. 16 e 12). Remover esse fluxo, sob
qualquer reformulação contratual, deixaria o produto **menos** conforme, não mais.

## O que some e o que fica

- **Some (ou vira placeholder):** nome, e-mail, e-mail pendente de troca, CPF, telefone, data de nascimento, gênero,
  observações e os dados do responsável. A conta é desativada, as sessões abertas do titular são
  encerradas e fica registrado o momento em que a anonimização aconteceu.
- **Fica:** o prontuário e seus adendos. É o histórico clínico que a lei manda guardar — ele
  permanece, só que desligado da identidade da pessoa.
- **Também é removido:** as fotos clínicas, inclusive as de prontuário excluído. Uma foto
  identifica a pessoa de novo, então ela sai junto (o registro e o arquivo da imagem).
- **Também são removidos:** os documentos do cliente (o registro e o arquivo).
- **Continuam na tabela:** as notas e os alertas do cliente, com o texto atual. Só o log deles é
  limpo (ver "O que o histórico de auditoria guarda").
- **Também é apagada:** a observação (`notes`) de todas as solicitações LGPD do titular, na linha e
  no log. A prova de que o pedido foi atendido fica com a origem, o canal, quem registrou e as datas.
- **Também são apagados:** os pedidos de vínculo do portal com a ficha do titular
  (`portal_link_requests`), pendentes ou decididos. Eles guardam o nome, o e-mail e o telefone
  informados no cadastro do portal, e o pendente guarda também o hash da senha escolhida; o log deles
  é expurgado (ver "O que o histórico de auditoria guarda").

Registrar o momento da anonimização serve como comprovação de que o pedido foi atendido e evita
que a mesma pessoa seja processada duas vezes.

## Quem pede e quem executa

O processo tem dois passos, de propósito:

- **O pedido é registrado, por um de dois caminhos.** O próprio cliente registra pelo portal
  (`POST /privacy/requests`, origem `subject`), ou quem tem `privacy.manage` registra em nome dele
  o pedido que chegou por fora do sistema (`POST /privacy/requests/clients/{client}`, origem
  `clinic`). No segundo caminho a clínica informa o canal por onde o pedido chegou (`in_person`,
  `phone`, `email`, `whatsapp` ou `other`) e, se quiser, uma observação de até 500 caracteres, e a
  solicitação guarda quem a registrou. Na origem `subject`, quem registrou fica vazio: a origem já
  diz que foi o titular. Nos dois caminhos o pedido fica pendente, e fazer o pedido não dispara
  nada sozinho.
- **Um pedido pendente por tipo.** Registrar outro pedido do mesmo tipo para o mesmo paciente,
  enquanto um já está pendente, é recusado com `409 RESOURCE_CONFLICT`, venha ele do titular ou da
  clínica e qualquer que tenha sido a origem do pendente. Tipo diferente, ou pedido anterior já
  concluído, é aceito. A conferência fica no Service, sem índice no banco: dois registros
  simultâneos ainda podem passar.
- **Paciente anonimizado não recebe pedido novo.** O registro pela clínica para quem já tem
  `anonymized_at` é recusado com `409 RESOURCE_CONFLICT` ("Este paciente já foi anonimizado."),
  qualquer que seja o tipo, e nada é gravado. Essa recusa vem antes da de pedido pendente, e o
  paciente de outra clínica continua `404`. O registro pelo portal não precisa da regra, porque o
  titular anonimizado não entra mais no sistema: a anonimização desativa a conta, e o password
  grant recusa conta inativa (`User::validateForPassportPasswordGrant`); o e-mail vira um endereço
  `.invalid`; e, na mesma transação, todos os access e refresh tokens dele são revogados
  (`TokenRepository::revokeAllSessions`, o mesmo da exclusão de conta). A revogação é a primeira
  barreira; atrás dela, o guard `api` não resolve conta inativa e a renovação recusa o refresh token
  de conta inativa (documento 3, "Conta desativada não tem sessão").
- **Pedido pendente segura a exclusão do paciente.** A exclusão lógica do paciente
  (`DELETE /clients/{client}/account`) é recusada com `409 RESOURCE_CONFLICT` ("O paciente tem
  solicitação LGPD pendente; atenda antes de excluir.") enquanto houver solicitação pendente dele,
  de qualquer tipo e qualquer origem, e nada é excluído. Pedido concluído não bloqueia. A recusa vem
  depois das de paciente ativo e de agendamento futuro. Sem ela, o pedido ficaria inalcançável: as
  rotas de privacidade por paciente (`GET` e `POST /privacy/requests/clients/{client}`) respondem
  `404` para o paciente excluído, porque o binding não o encontra, e ele perde a sessão. A execução
  pelo id da solicitação (`/privacy/requests/{id}/export` e `/anonymize`) continua funcionando para
  o titular excluído, mas não há outra rota em que a clínica liste o pedido para chegar a esse id.
- **Quem tem `privacy.manage` executa** (admin e owner, por padrão). A anonimização não tem volta,
  então quem aperta o botão é sempre um responsável da clínica — não é algo que acontece
  automaticamente no instante do pedido. Só se executam pedidos da própria clínica, e a execução é
  a mesma qualquer que seja a origem.
- **A observação some na anonimização.** Ela é texto livre sobre o titular, então a anonimização
  a apaga em todas as solicitações dele, não só na que está sendo executada, e a tira também do log
  (ver "O que o histórico de auditoria guarda").

## Como a execução acontece

Ao executar, os registros no banco mudam de uma vez só (ou tudo, ou nada): as fotos e os documentos
são removidos, o prontuário é preservado, os dados pessoais do cliente são substituídos, o log é
expurgado, a observação das solicitações do titular é apagada, os pedidos de vínculo do portal com a
ficha dele são apagados, as sessões dele são revogadas e o pedido é marcado como concluído, guardando quem executou. Se qualquer etapa falhar,
nada fica pela metade — não dá para acabar com os dados pessoais apagados mas as fotos ainda no
lugar, nem o contrário.

Os arquivos das fotos e dos documentos ficam fora da transação: são apagados do storage só depois
do commit. Se essa etapa falhar, o banco já está anonimizado e o arquivo pode sobrar no disco.

Duas proteções simples evitam erro:

- Pedir "anonimizar" sobre um pedido que era de outro tipo (por exemplo, de exportação) é
  recusado, com uma mensagem explicando a inconsistência.
- Reexecutar um pedido que já foi concluído também é recusado — a operação não é refeita.

## O que o histórico de auditoria guarda

O `activity_log` registra as mudanças dos models, e antes da anonimização ele guardava a PII do
titular em `properties.old` e `properties.attributes`. Anonimizar sem limpar esse histórico
deixaria a pessoa reconhecível pelo log.

- **O ato não grava PII.** A troca dos dados pessoais roda sem log de model. No lugar fica um
  evento próprio: `log_name = privacy`, `description = subject.anonymized`, com o titular como
  subject, quem executou como causer e só o `data_subject_request_id` nas propriedades.
- **O histórico é expurgado, não apagado.** Na mesma transação, os logs ligados ao titular perdem
  as chaves com PII: do User, `name`, `email`, `pending_email`, `cpf`, `phone`, `birth_date`,
  `gender`, `guardian_name` e `guardian_cpf`; do documento, o `name`; da anotação, o `content`; do alerta,
  a `description`; da solicitação LGPD, o `notes`; do pedido de vínculo do portal, o `name`, o
  `email` e o `phone`; da foto, o `original_name`; do agendamento, o `cancellation_reason`. O
  documento, a anotação, o alerta, a solicitação LGPD e o pedido de vínculo são ligados ao
  titular pelo `client_id` do log `created` ou `deleted` deles, e daí todos os logs do mesmo
  registro são expurgados, inclusive os `updated` que não gravam o `client_id`. A foto é ligada pelo
  `clinical_record_id`, inclusive a de prontuário excluído. O agendamento é ligado pelo `client_id`
  da tabela `appointments`, inclusive o excluído e sem o escopo de tenant, porque o log dele não
  grava o `client_id`. A linha, o evento, o causer e as chaves que não são PII continuam, e a
  auditoria segue de pé.
- **O log do prontuário é retido.** A trilha de alteração do prontuário é exigida pelo CFM
  (Resolução CFM nº 1.821/2007), o prontuário tem a guarda mínima de 20 anos da Lei nº 13.787/2018, e o
  conteúdo atual dele já fica guardado, então o expurgo não toca esses logs.
- **O ator é da mesma clínica, ou não há ator.** A busca dos prontuários do titular passa pelo
  tenant scope: o expurgo espera um usuário autenticado da clínica do titular (a rota) ou nenhum
  usuário autenticado (a migration). Com um ator de outra clínica, os logs das fotos ficariam de fora.
- **Quem já tinha sido anonimizado** antes dessa regra é tratado pela migration
  `2026_09_28_000001_expunge_pii_from_activity_log_of_anonymized_subjects`, que aplica o mesmo
  expurgo a todo usuário com `anonymized_at`, inclusive os removidos. O `cancellation_reason` do
  agendamento entrou no expurgo depois e foi aplicado aos já anonimizados pela
  `2026_10_02_000001_expunge_cancellation_reason_from_activity_log_of_anonymized_subjects`, que
  reexecuta o expurgo inteiro. As duas não têm volta.
- **O pedido de vínculo é apagado antes do expurgo.** A remoção grava um log `deleted` com o
  `client_id`, que liga o pedido ao titular, e o expurgo tira dele e dos logs anteriores do mesmo
  pedido o `name`, o `email` e o `phone`.
- **A observação da solicitação é apagada antes do expurgo.** A anonimização anula o `notes` das
  solicitações do titular e só depois expurga o log: o `updated` dessa anulação grava o valor antigo
  em `old.notes`, e é o expurgo que o tira dali. Na ordem inversa, o valor antigo sobraria no log.

**Atenção:** atributo novo com PII no log do User, do documento, da anotação, do alerta, da
solicitação LGPD, do pedido de vínculo, da foto ou do agendamento precisa entrar nas listas do `PrivacyAuditRepository` e no teste do expurgo. Sem
isso, ele volta a ficar no log depois da anonimização.

## Quais campos cada model manda para o histórico

O padrão é `logFillable()` com `logOnlyDirty()` e `dontSubmitEmptyLogs()`: o log grava o que está
no `fillable`, e a atualização grava só o que mudou. `logOnly()` com lista manual fica reservado ao
model que tem no `fillable` um campo que não pode ir para o `activity_log`: credencial, o lugar
onde mora um arquivo, ou, quando o expurgo da anonimização não alcança o campo, PII do titular ou
texto livre sobre uma pessoa (titular ou profissional) que pode trazer dado de saúde. Texto livre
que descreve recurso da clínica, como o `notes` da manutenção e o `description` do procedimento,
segue o padrão. Onde o código ainda não cumpre a regra, a lista abaixo diz.

O `DataSubjectRequest` segue com `logFillable()` mesmo com o `notes` no `fillable`. O `notes` é a
observação que a clínica escreve ao registrar o pedido em nome do titular, texto livre sobre ele, e
o expurgo da anonimização o alcança (ver "O que o histórico de auditoria guarda"). Depois do
expurgo não nasce observação nova: a clínica não registra pedido para paciente já anonimizado
(`409 RESOURCE_CONFLICT`, ver "Quem pede e quem executa").

A exceção é o `ClinicalRecord`: ele usa `logFillable()` e loga `notes`, `skin_observations` e
`applied_products` de propósito, porque a trilha de alteração do prontuário é retida e fica fora do
expurgo (ver "O que o histórico de auditoria guarda"). Ela não se estende sozinha: outro model
clínico só entra nela com o motivo escrito aqui.

Os models que seguem com `logOnly()`:

| Model | Por que não usa `logFillable()` |
|---|---|
| `User` | `password` está no `fillable`, `notes` é texto livre fora da lista de PII expurgada, e `login_locked_at` é logado sem estar no `fillable` |
| `Appointment` | `notes` é texto livre da recepção, pode trazer dado de saúde e não é expurgado na anonimização. O `cancellation_reason`, também texto livre, é logado porque o expurgo o alcança. `equipment_id` saiu da lista junto com a coluna: os equipamentos reservados vivem em `appointment_equipment` e entram no histórico como `equipment_ids` (ver abaixo) |
| `ClinicalRecordPhoto` | `disk`, `path` e `thumbnail_path` dizem onde mora o binário de um dado sensível; o log registra o fato, não a localização |
| `ClientDocument` | o mesmo da foto, por `disk` e `path` |
| `ClinicalRecordAddendum` | `notes` é texto clínico que o expurgo não alcança. A exceção do prontuário não vale aqui: o adendo não muda depois de criado, então não há alteração a registrar, e o texto já fica guardado no próprio adendo |
| `ProfessionalAbsence` | `reason` é texto livre que pode trazer dado de saúde do profissional ("licença médica") |
| `PortalLinkRequest` | `password_hash` é credencial: é o hash da senha que a paciente escolheu no cadastro do portal, copiado para a ficha na aprovação e anulado no pedido assim que ele é decidido (aprovado, recusado ou recusado junto com a aprovação de outro pedido da mesma ficha). `name`, `email` e `phone` são logados porque o expurgo da anonimização os alcança |

Os equipamentos reservados pelo agendamento não são coluna do `Appointment`, então o `logOnly()` não
os alcança. O `AppointmentRepository`, único que grava `appointment_equipment`, registra uma entrada
`updated` própria no histórico do agendamento sempre que o conjunto muda (na criação, no
reagendamento e na troca de procedimento), com `attributes.equipment_ids` e `old.equipment_ids` em
ordem por id. Mudança só de período ou de ocupação, com o mesmo conjunto, não gera entrada: o
período já está no log do próprio agendamento. A entrada existe porque o conjunto é uma foto dos
equipamentos do procedimento no momento da escrita e pode divergir do procedimento atual, que
troca de equipamentos sem log; `procedure_id` e período não bastam para reconstruí-lo. Não é dado
pessoal: são ids de equipamento da clínica. Fica numa entrada separada, e não na do `updated` do
model, porque o Spatie monta essa entrada no evento do Eloquent, antes de a reserva ser gravada, e
ela nem existe quando só o conjunto muda. O feed de atividade do painel não a mostra, porque ele só
lê criação, mudança de status e reagendamento.

Model novo nasce com `logFillable()`. Se ele tiver um desses campos, usa `logOnly()` e entra nesta
lista com o motivo.

A intenção de cadastro público (`ClinicRegistrationIntent`) fica fora do histórico, sem
`LogsActivity`. Quase tudo no `fillable` dela é o que a regra acima tira do log: `token_hash` é
credencial (quem tem o token confirma o cadastro), e `owner_name`, `email` e `terms_accepted_ip` são
PII de alguém que ainda não é titular de conta nenhuma, então nenhum expurgo da anonimização o
alcança. Sobraria `clinic_name`, `terms_version`, `terms_accepted_at` e `expires_at`, que sem o resto
não dizem de quem é o cadastro. A prova do aceite também não depende do log: data, versão do documento e IP ficam na
própria linha da intenção e, na confirmação, passam para a clínica. E a linha é de vida curta por desenho: é
apagada na confirmação e, vencida, pela varredura diária (ver "O que a eliminação não alcança"); um log dela
sobreviveria a esse descarte, sem `clinic_id` e fora da eliminação da clínica.

A intenção de autocadastro do portal (`PortalRegistrationIntent`) também fica fora do histórico, pelo
mesmo motivo: `token_hash` é credencial, e `name`, `email`, `cpf` e `phone` são PII de quem ainda não
tem conta. A linha é apagada ao vencer, e um log dela sobreviveria ao descarte.

A `Clinic` segue com `logFillable()`, mas com `logExcept(['terms_accepted_ip'])`. A versão e a data do aceite
entram no log de criação da clínica do cadastro público; o IP não. A prova do aceite é a própria linha da
clínica, que guarda os três campos, e uma cópia do IP no histórico seria dado pessoal do owner sem finalidade
nova. Os três vivem e morrem com a clínica: a eliminação do teste gratuito apaga a linha e o histórico dela.

## A outra metade: exportação (portabilidade)

O mesmo recurso atende outro direito do cliente: **receber uma cópia dos próprios dados**. Nesse
caso, o sistema apenas reúne os prontuários da pessoa e conclui o pedido, sem alterar nada — é só
leitura. Assim como na exclusão, o pedido é do cliente, registrado por ele ou pela clínica em nome
dele, e quem executa é quem tem `privacy.manage`.

## A exceção: a conta de teste não convertida

Tudo acima vale para o pedido de um titular dentro de uma clínica que continua operando. A clínica
que entra em teste gratuito e não converte é outro caso: 90 dias depois do fim do teste, **todos os
dados dela são eliminados, prontuário incluso**, banco e storage. O desenho está no
[documento 18](18-teste-gratuito-ciclo-de-vida.md).

Isso contraria, à primeira vista, a guarda de 20 anos. A leitura adotada é que a guarda é dever da
**clínica**, a controladora (item 3 da fundamentação), e não do luxclin, que trata em nome dela. O
art. 16 da LGPD manda eliminar os dados depois do término do tratamento, e a conservação por
obrigação legal do inciso I é do controlador. Encerrada a relação, o luxclin não fica com o
prontuário de uma clínica que não é mais cliente, e a guarda passa a ser da clínica com a cópia que
ela recebeu. Por isso a eliminação só acontece depois de a clínica ter tido como levar os dados:

- desde o fim do teste até a eliminação, a clínica continua lendo e tem as três exportações (o
  prontuário de cada cliente em PDF, o relatório financeiro e o extrato de comissões);
- os owners ativos (ou, sem nenhum que receba, um admin ativo) são avisados por e-mail sete dias
  antes, com a data e a orientação de exportar ou assinar, e sem o aviso despachado a eliminação não
  acontece;
- os direitos do titular continuam atendidos até o fim: as rotas de privacidade ficam fora dos
  bloqueios de escrita e de leitura.

A clínica que já pagou nunca é eliminada por esse caminho: a eliminação exige que ela nunca tenha tido
assinatura, pagamento nem checkout pendente ([documento 19](19-assinatura-e-cobranca.md)).

**Ressalva jurídica pendente.** Essa leitura não passou por revisão jurídica. O projeto ainda não
tem dado real de clínica em teste, e a revisão precisa acontecer **antes de o primeiro teste real
chegar a 90 dias vencido**, o que não ocorre antes de janeiro de 2027. Se a revisão concluir que o
operador não pode eliminar o prontuário, a eliminação precisa mudar antes dessa data.

### O que a eliminação não alcança

As recusas de login (`login.failed` e `login.wait_opened`, `log_name = auth`) ficam depois da
eliminação, com o resumo do e-mail (`email_fingerprint`) e o **IP** de quem tentou. Elas não têm
subject nem causer, porque a tentativa também acontece contra endereço que não é de ninguém, e não
há como ligá-las à clínica sem guardar o e-mail em claro, que é o que o resumo existe para evitar
(`LoginAuditLog`). O IP é dado pessoal e fica pela finalidade de segurança da trilha. O
`activitylog.delete_records_older_than_days` está em 365, mas o `activitylog:clean` não é agendado,
então hoje essas linhas não têm descarte por idade.

O mesmo vale para os endereços em `undeliverable_addresses`, tabela global, e para as linhas de
`failed_jobs`. O payload dos jobs e das notificações com dado pessoal vai cifrado (seção "Jobs que
falham"), e só é legível com a `APP_KEY`; o das linhas gravadas antes da cifra continua em claro.
A lista completa do que sobra está no documento 18.

As impressões de quem já passou pelo Luxclin (`trial_fingerprints`) também ficam, de propósito. Cada linha é
o HMAC-SHA256 do e-mail do owner que criou a clínica ou do CNPJ informado, com chave própria
(`TRIAL_FINGERPRINT_KEY`, ou a `APP_KEY` sem ela), mais o tipo, a clínica de origem e a data. O dado em
claro não é guardado, e a chave impede o dicionário, que sobre CNPJ seria viável com hash puro. O e-mail
é normalizado antes do resumo, sem `+sufixo` em qualquer domínio e, só no Gmail, também sem pontos, e isso só serve para reconhecer
o mesmo endereço por trás de um apelido. A finalidade é impedir que a mesma pessoa ou empresa ganhe um
teste gratuito novo depois de já ter passado por outra clínica, inclusive uma clínica já eliminada, e a
base é a prevenção a fraude, por legítimo interesse (art. 7º, IX, da LGPD). O resumo continua sendo dado
pessoal pseudonimizado: quem tem a chave e o e-mail consegue conferir se ele já passou pelo Luxclin. As
clínicas criadas antes da tabela não têm impressão, porque não houve preenchimento retroativo: o e-mail e
o CNPJ delas só passam a contar quando forem informados de novo. Hoje a tabela não tem descarte, e as linhas ficam
por tempo indeterminado. ⚖️ **O prazo de retenção precisa de validação jurídica**, junto da ressalva
da eliminação acima, e o descarte por idade entra quando o prazo for definido. O desenho está no
[documento 18](18-teste-gratuito-ciclo-de-vida.md), seção "Um teste por e-mail e por CNPJ".

A intenção de cadastro (`clinic_registration_intents`) guarda nome e e-mail de quem será o owner e o
IP do aceite dos termos, sem `clinic_id`, e por isso a eliminação da clínica não a alcança. Ela não
precisa: a confirmação copia o aceite para a clínica e apaga a intenção na mesma transação que cria a
clínica, e a que vence sem confirmação é apagada pela rotina diária
`clinic:discard-expired-registrations`. O que fica dela é, no máximo, um dia além do `expires_at`.

A intenção de autocadastro do portal (`portal_registration_intents`) guarda nome, e-mail, CPF e
telefone de quem ainda não confirmou o endereço. Ela tem `clinic_id` com chave estrangeira em cascata,
então a eliminação da clínica a leva junto; a que vence sem confirmação é apagada pela rotina diária
`portal:discard-expired-registrations`, com a mesma folga de no máximo um dia. O payload do
`ProcessPortalRegistration`, que leva o CPF, é cifrado na fila (`ShouldBeEncrypted`), então o que
sobra em `failed_jobs` não é legível sem a `APP_KEY`.

O pedido de vínculo do portal (`portal_link_requests`) é alcançado pela eliminação: tem `clinic_id` e
`client_id` com chave estrangeira em cascata, e o histórico dele está na lista de models da clínica
que a eliminação apaga (`ClinicPurgeRepository::LOGGED_CLINIC_MODELS`). Pedido pendente não expira,
então fica até a equipe decidir, a paciente ser anonimizada ou a clínica ser eliminada. O e-mail de
acesso liberado (`PortalAccessApprovedNotification`) é cifrado na fila.

## Jobs que falham

Job que esgota as tentativas deixa no `failed_jobs` o payload serializado e a exceção. Os dois
levavam dado pessoal, e cada um tem a sua barreira:

- **O payload é cifrado** (`ShouldBeEncrypted`) em todo job e notificação enfileirada que leva dado
  pessoal ou token: o `ProcessClinicRegistration` (nome da clínica, nome e e-mail de quem será o
  owner e o IP do aceite), o `ProcessPortalRegistration` (o CPF) e as notificações
  `InviteUserNotification`, `ClinicOnboardingNotification`,
  `ClinicRegistrationConfirmationNotification`, `PortalRegistrationConfirmationNotification`,
  `PasswordResetNotification`, `LoginLockedNotification`, `EmailChangeConfirmationNotification`,
  `EmailChangeRequestedNotification`, `ClinicRegistrationAccountExistsNotification`,
  `PortalRegistrationAccountExistsNotification`, `PortalAccessApprovedNotification`,
  `PasswordChangedNotification`, `TrialDeletionWarningNotification` e `OperatorAlertNotification`. O token de redefinição de senha,
  de convite ou de confirmação é credencial, e legível no `failed_jobs` daria acesso à conta enquanto
  não vence. O `QueuedNotificationEncryptionArchitectureTest` reprova notificação enfileirada com
  propriedade de destinatário, e-mail ou token sem a cifra. Ficam sem cifra os jobs e as notificações
  que levam só ids, nome de clínica e valores. Job enfileirado sem cifra antes da mudança continua
  sendo lido, porque o Laravel só decifra o payload que foi cifrado.
- **A exceção é filtrada antes de gravar.** Uma `QueryException` traz o SQL com os bindings (nome,
  CPF, telefone, e-mail, observações) e o bloco `DETAIL` do Postgres com o valor conflitante ou a
  linha recusada, que pode ocupar várias linhas. O `PiiScrubbingFailedJobProvider`, que decora o
  `queue.failer`, grava a exceção com a classe, o SQLSTATE, a constraint, a origem e o stack trace,
  sem o SQL depois de `, SQL: `, sem o bloco `DETAIL`/`CONTEXT`/`HINT` inteiro e sem os argumentos
  das chamadas no trace ([documento 15](15-observabilidade.md), "RN 01"). As linhas gravadas antes do
  filtro passam pelo `failed-jobs:scrub-pii`, que o `deploy.sh` roda a cada publicação: ele reescreve
  só a coluna `exception` com o mesmo filtro e não apaga nenhuma linha; o limite dele sobre texto já
  gravado está no documento 15.

O payload das linhas gravadas antes da cifra **não** é reescrito: reescrevê-lo mudaria um job que
ainda pode ser reprocessado. Ele sai do `failed_jobs` quando o job é reprocessado ou apagado. O
`queue:retry` tira a linha da tabela, mas devolve à fila o payload como foi gravado, sem cifra: se o
job falhar de novo, ele volta ao `failed_jobs` em claro.

## Assinatura e cobrança

O billing guarda pouco dado pessoal, e cada um tem prazo ou motivo:

- **O corpo dos eventos do webhook** (`billing_webhook_events.payload`) traz nome, e-mail e documento
  do pagador. A rotina diária `billing:process` o apaga depois de 90 dias
  (`billing.webhook.payload_retention_days`) e mantém só o registro do evento (id, tipo, status e
  datas).
- **A marca de um aviso por e-mail** (`clinic_notice_marks.payload`) guarda o que é preciso para
  remontar o aviso que não saiu; no recibo, o nome, a razão social e o CNPJ da clínica. O `payload` é
  zerado quando o envio é gravado, e a linha do aviso que deixou de ser devido é apagada. O do aviso
  abandonado depois das novas tentativas fica guardado, sem descarte por idade.
- **O cancelamento pelo owner** grava na assinatura quem pediu (`canceled_by_user_id`), o motivo de
  lista fechada e o comentário livre (`cancellation_comment`, até 1000 caracteres). A trilha
  `log_name = billing` (`cancellation_requested`) leva só o id de quem pediu e o motivo, sem o
  comentário: texto livre fica fora do histórico, como na regra de `logOnly()` acima. Os models de
  billing não usam `LogsActivity`; a trilha é gravada à mão pelo `BillingAuditRepository`.
- **O alerta ao operador** sai sem dado pessoal: ids de clínica e do gateway, valores e datas.
- **O cliente no gateway** é criado com o CNPJ, a razão social e o e-mail do owner que abriu o
  checkout. Esse dado vive na AbacatePay, sob o contrato dela.

⚖️ O prazo de guarda dos dados de uma clínica depois do cancelamento da assinatura ainda não foi
definido: hoje nada é apagado por falta de pagamento, e a clínica bloqueada continua com todos os dados.

## Em uma frase

A pergunta que este módulo responde não é "como apagar o cliente", e sim **"como fazer a pessoa
desaparecer sem destruir o histórico clínico que a lei obriga a guardar"**. A anonimização é a
resposta — e cada dado que continua guardado precisa ser algo que não permita reconhecer o
titular.

---

*Referência de implementação (para quem for mexer no código): rotas em `routes/api/privacy.php`,
regra em `app/Services/Privacy/DataSubjectRequestService.php`, anonimização da PII em
`app/Repositories/Eloquent/ClientRepository.php`, evento e expurgo do log em
`app/Repositories/Eloquent/PrivacyAuditRepository.php`, campo `anonymized_at` na migration
`2026_07_17_000002_add_anonymized_at_to_users_table` e testes em
`tests/Feature/Privacy/DataSubjectRequestAnonymizeTest.php` (LUX-139),
`tests/Feature/Privacy/DataSubjectRequestAnonymizeAuditTest.php`,
`tests/Feature/Privacy/DataSubjectRequestAnonymizeExpungeTest.php` e
`tests/Feature/Privacy/ExpungeAnonymizedSubjectsMigrationTest.php`.*
