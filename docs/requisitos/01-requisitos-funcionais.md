# Requisitos Funcionais

Requisitos funcionais do Luxclin, numerados por módulo (`RF-MM.NN`). Prioridade e status seguem as
convenções do [README](README.md#14-convenções-deste-documento). A coluna **Onde está** aponta o artefato
que comprova o status: rota da API (prefixo `/api/v1` omitido, salvo indicação), tela da aplicação web
(caminho da URL) ou comando de linha de comando.

## Módulo 01 — Cadastro da clínica, teste gratuito e onboarding

| ID | Requisito | Prioridade | Status | Onde está |
|---|---|---|---|---|
| RF-01.01 | O operador da plataforma deve provisionar uma clínica nova, criando os papéis padrão da clínica e o owner, e convidar o owner por e-mail a concluir o cadastro; a clínica nasce em teste gratuito ou com uma assinatura manual do plano escolhido | Essencial | Entregue | comando `clinic:provision` (`--trial`, ou `--plan` com `--until` ou `--indefinite`) |
| RF-01.02 | O owner deve concluir o cadastro em passos a partir do link do convite: definir senha, completar o perfil, informar os dados da clínica (com CNPJ válido e único) e escolher as preferências | Essencial | Entregue | `POST /onboarding/session`, `POST /onboarding/password`, `/profile`, `/clinic`, `/preferences`; tela `/onboarding` |
| RF-01.03 | O sistema deve permitir reenviar o convite de onboarding vencido ou extraviado, com limite de solicitações | Importante | Entregue | `POST /onboarding/resend` |
| RF-01.04 | O sistema deve recusar o uso da API por clínica que ainda não concluiu o onboarding, com o código `ONBOARDING_INCOMPLETE` | Essencial | Entregue | middleware `onboarding.completed` em `routes/api.php` |
| RF-01.05 | Um visitante deve poder cadastrar uma clínica nova pela página pública de cadastro, confirmando o e-mail antes de a clínica ser criada, e a clínica deve nascer em teste gratuito de 14 dias. A resposta não deve revelar se o e-mail já tem conta | Importante | Entregue | `POST /auth/register-clinic`; tela `/register` |
| RF-01.06 | O sistema deve apagar os pedidos de cadastro público não confirmados dentro do prazo de 48 horas | Desejável | Entregue | comando agendado `clinic:discard-expired-registrations` |
| RF-01.07 | O owner, ou, sem owner que receba e-mail, o administrador, deve ser lembrado do fim do teste gratuito 4 dias e 1 dia antes e avisado no dia do fim. Vencido o teste, a clínica deve perder a escrita (código `TRIAL_EXPIRED`), os mesmos destinatários devem ser avisados 7 dias antes da eliminação, e a clínica não convertida deve ser eliminada 90 dias após o fim do teste. A clínica sem owner nem administrador que receba o aviso fica retida, sem eliminação, e o operador é alertado | Importante | Entregue | middleware `clinic.writable`; comando agendado `clinic:process-trials`; `config/trial.php`; `TrialEndingNotification`, `TrialEndedNotification` e `TrialDeletionWarningNotification`; comando `clinic:retained-trials` |
| RF-01.08 | O operador da plataforma deve converter uma clínica em teste para acesso ativo, com uma assinatura manual do plano escolhido | Importante | Entregue | comando `clinic:convert-trial` (`--plan` com `--until` ou `--indefinite`) |
| RF-01.09 | A clínica em teste gratuito deve poder contratar uma assinatura pelo próprio sistema (checkout), e o pagamento confirmado no gateway deve convertê-la para acesso ativo sem ação do operador, com os dias que faltavam do teste somados ao primeiro período | Importante | Entregue | `POST /billing/checkout`; telas `/billing/plans` e `/billing/return`; conversão no `SubscriptionActivator` (módulo 15) |
| RF-01.10 | O sistema deve apresentar ao owner um guia de configuração com o progresso de cada passo (clínica, equipe, salas, procedimentos, pacientes e agendamentos) e um tour guiado pelas áreas do sistema | Desejável | Entregue | `GET /clinic/setup-guide`, `POST /me/setup-tour/complete`; tour na aplicação web |

## Módulo 02 — Autenticação e sessão

| ID | Requisito | Prioridade | Status | Onde está |
|---|---|---|---|---|
| RF-02.01 | O usuário deve entrar com e-mail e senha e receber um token de acesso de 1 hora e um token de renovação de 7 dias, sem que as credenciais do cliente OAuth sejam expostas ao navegador | Essencial | Entregue | `POST /auth/login`; tela `/login` |
| RF-02.02 | O sistema deve renovar a sessão com rotação do token de renovação, aceitando reapresentação do mesmo token numa janela curta (renovações concorrentes) e invalidando a cadeia no reuso fora dela | Essencial | Entregue | `POST /auth/refresh` |
| RF-02.03 | O usuário deve poder sair do sistema, revogando a sessão atual | Essencial | Entregue | `POST /auth/logout`; botão de saída na aplicação web |
| RF-02.04 | O usuário deve poder redefinir a senha por e-mail, com link de curta duração e limite de solicitações | Essencial | Entregue | `POST /auth/forgot-password`, `POST /auth/reset-password`; telas `/forgot-password` e `/reset-password` |
| RF-02.05 | O usuário convidado deve definir a própria senha pelo link do convite | Essencial | Entregue | `POST /auth/set-password`; tela `/set-password` |
| RF-02.06 | O usuário autenticado deve poder trocar a própria senha, com no máximo 5 tentativas por minuto e 10 por hora (`TOO_MANY_REQUESTS` acima disso) | Importante | Entregue | `POST /auth/change-password`, limiter `password-change`; seção de segurança em `/settings` |
| RF-02.07 | O sistema deve limitar as tentativas de login em série, com espera contada por e-mail e IP (quem erra de outro IP não faz o titular esperar) e um teto mais alto só por e-mail, somado entre IPs, e, a partir de um limiar maior, travar a conta (código `ACCOUNT_LOCKED`) com desbloqueio por link enviado ao e-mail; o travamento é ligado por configuração, porque depende de e-mail entregue. E-mail sem conta e conta inativa respondem como a senha errada, também no tempo de resposta | Essencial | Entregue | limiter `login` em `POST /auth/login`; `LoginThrottleService` e `LoginLockService`; `User::findForPassport` e `User::validateForPassportPasswordGrant` |
| RF-02.08 | O usuário deve poder listar as próprias sessões ativas e encerrar uma ou todas | Importante | Entregue | `GET /auth/sessions`, `DELETE /auth/sessions`, `DELETE /auth/sessions/{id}`; seção de segurança em `/settings` |
| RF-02.09 | O usuário deve poder trocar o e-mail de acesso, com a troca efetivada só após a confirmação no endereço novo | Importante | Entregue | `POST /me/email-change`, `POST /me/email-change/resend`, `POST /auth/email-change/confirm`; tela `/confirm-email-change` |
| RF-02.10 | O usuário autenticado deve consultar o próprio perfil, papel e permissões, que orientam o que a interface exibe, com o acesso efetivo da clínica e, para a equipe, o plano e quem gerencia a assinatura | Essencial | Entregue | `GET /me` (`data.clinic.access`, `data.clinic.plan` e `data.clinic.billing`) |
| RF-02.11 | A indisponibilidade momentânea da renovação não deve mandar o usuário de volta para a tela de senha, e a navegação com acesso vencido deve renovar a sessão uma única vez | Importante | Entregue | tela `/session-unavailable`; proxy da aplicação web |

## Módulo 03 — Equipe, papéis e permissões

| ID | Requisito | Prioridade | Status | Onde está |
|---|---|---|---|---|
| RF-03.01 | O gestor deve listar (só a equipe, sem os clientes do portal), cadastrar por convite e editar os usuários da equipe, com papel e status ativo ou inativo; o e-mail do convite diz a clínica e o papel de quem é convidado. A clínica envia até 50 convites por dia, somados os cadastros pela equipe e pelos profissionais (`TOO_MANY_REQUESTS` acima disso, sem criar a conta) | Essencial | Entregue | `GET /users`, `POST /users`, `PUT /users/{user}`; `InviteSendLimiter`, que conta só o convite que passou da validação, em `POST /users` e `POST /professionals`; seção de equipe em `/settings` |
| RF-03.02 | Cada clínica deve ter os papéis owner, administrador, profissional e recepcionista, criados com permissões padrão; o papel de cliente é global | Essencial | Entregue | enum `ClinicRole`; criação no provisionamento da clínica |
| RF-03.03 | Quem tem a permissão de gerir a equipe deve editar a matriz de permissões dos papéis administrador, profissional e recepcionista da própria clínica; o owner é fixo com todas as permissões, e cada concessão ou revogação fica registrada. Quem edita só concede ou revoga permissão que ele mesmo tem, e pode manter no papel a que não tem | Importante | Entregue | `GET /settings/permissions`, `PUT /settings/permissions/{role}`, `PermissionMatrixService`; seção de permissões em `/settings` |
| RF-03.04 | Só o owner pode criar ou alterar outro owner, e o papel de um owner não pode ser alterado | Essencial | Entregue | Policies de usuário; `PUT /users/{user}` |
| RF-03.05 | O gestor deve gerir os profissionais: função, registro profissional, procedimentos que executa e status; o cadastro de profissional escolhe o papel da conta (profissional quando omitido). Editar o owner exige também a gestão de usuários (`users.manage`), e o último admin ativo da clínica não pode ser desativado, aqui ou na edição do usuário, nem rebaixado a recepcionista ou profissional, o que só a edição do usuário faz, nem por duas operações simultâneas (promovê-lo a owner é permitido) | Essencial | Entregue | `GET /professionals`, `POST /professionals` (`role`), `PUT /professionals/{professional}`; `PUT /users/{user}` (RF-03.04), por onde se desativa ou troca o papel do último admin; tela `/professionals` |
| RF-03.06 | O gestor deve registrar, editar e remover ausências do profissional, que bloqueiam a agenda dele no período; quando o profissional é o owner, isso exige também a gestão de usuários (`users.manage`) | Importante | Entregue | `/professionals/{professional}/absences`; tela `/professionals` |
| RF-03.07 | Desativar um usuário ou profissional deve encerrar todas as sessões dele e devolver para revisão os agendamentos futuros dele, com o motivo; conta inativa não usa nem renova token, e reativar não devolve a sessão antiga; trocar o papel de quem atende não devolve nada | Importante | Entregue | `PUT /users/{user}`, `PUT /professionals/{professional}` |
| RF-03.08 | Quem atende deve ser decidido pelo perfil profissional, e não pelo papel: qualquer papel com perfil aparece em profissionais, na agenda e nos procedimentos, com as permissões do próprio papel. Convidar alguém como profissional, ou promovê-lo a profissional pela equipe, cria o perfil na mesma operação; o owner também pode ganhar o perfil | Importante | Entregue | `POST /users` e `PUT /users/{user}` (`job_title`, `is_professional`); `GET /professionals`; `GET /procedures/{procedure}/professionals`; seção de equipe em `/settings` |
| RF-03.09 | O gestor deve reenviar o convite a quem ainda não ativou a conta; o link anterior deixa de valer, e cada reenvio fica na trilha de auditoria do convidado | Importante | Entregue | `POST /users/{user}/resend-invite`; seção de equipe em `/settings` |
| RF-03.10 | O gestor deve excluir o membro da equipe já desativado: ele sai da equipe, dos profissionais, da agenda e dos seletores, perde o acesso e as sessões, e agendamentos, comissões, prontuários e a trilha de auditoria continuam com o nome dele. Owner e o próprio usuário não são excluídos | Importante | Entregue | `DELETE /users/{user}`; seção de equipe em `/settings` |

## Módulo 04 — Recursos e procedimentos

| ID | Requisito | Prioridade | Status | Onde está |
|---|---|---|---|---|
| RF-04.01 | O gestor deve cadastrar, editar, remover, ativar e desativar salas | Essencial | Entregue | `/rooms`, `/rooms/{room}/activate`, `/rooms/{room}/deactivate`; tela `/rooms` |
| RF-04.02 | O gestor deve cadastrar, editar, remover, ativar e desativar equipamentos | Essencial | Entregue | `/equipment`, `/equipment/lookup`; aba de equipamentos da tela `/rooms` (`/equipment` redireciona para ela) |
| RF-04.03 | O gestor deve cadastrar procedimentos com categoria, duração, preço, regra de comissão e se podem ser agendados pelo portal, e ativá-los ou desativá-los | Essencial | Entregue | `/procedures`, `/procedures/{procedure}/activate`, `/deactivate`; tela `/procedures` |
| RF-04.04 | O procedimento deve ser vinculado aos profissionais que o executam, às salas onde pode ocorrer e aos equipamentos que exige, e a agenda deve oferecer só as combinações válidas | Essencial | Entregue | `GET /procedures/{procedure}/professionals`, `GET /procedures/{procedure}/rooms` |
| RF-04.05 | O gestor deve agendar manutenção de sala ou equipamento; durante a janela o recurso não pode ser agendado, e os agendamentos da sala no período voltam para revisão | Importante | Entregue | `/maintenance-windows` |
| RF-04.06 | O gestor deve consultar a ocupação do dia das salas e dos equipamentos | Desejável | Entregue | `GET /rooms/occupancy`, `GET /equipment/occupancy`; tela `/rooms` |

## Módulo 05 — Configurações da clínica

| ID | Requisito | Prioridade | Status | Onde está |
|---|---|---|---|---|
| RF-05.01 | O gestor deve consultar e editar os dados cadastrais da clínica: nome, razão social, CNPJ (válido e único), contato e endereço | Essencial | Entregue | `GET /clinic/settings`, `PUT /clinic/settings`; tela `/settings` |
| RF-05.02 | O gestor deve definir o horário de funcionamento por dia da semana, em intervalos de 30 minutos | Essencial | Entregue | `PUT /clinic/settings` (`business_hours`); tela `/settings` |
| RF-05.03 | O gestor deve definir os dias de atuação da clínica, com ao menos um dia aberto; a agenda não oferece horários em dia fechado, e fechar um dia devolve para revisão os agendamentos futuros dele | Essencial | Entregue | `PUT /clinic/settings`; tela `/settings` |
| RF-05.04 | A clínica deve ter um fuso horário próprio, usado no cálculo de disponibilidade e de períodos | Importante | Entregue | `PUT /clinic/settings` (`timezone`) |
| RF-05.05 | A clínica deve definir se trabalha com comissão por procedimento; desligada, o atendimento concluído não gera comissão | Importante | Entregue | `PUT /clinic/settings` (`uses_commission`); tela `/settings` |

## Módulo 06 — Pacientes

| ID | Requisito | Prioridade | Status | Onde está |
|---|---|---|---|---|
| RF-06.01 | A equipe deve cadastrar, editar, inativar e excluir pacientes da clínica. Inativar encerra as sessões do paciente no portal. A exclusão vale só para o paciente já inativo, sem agendamento pendente ou confirmado pela frente e sem solicitação LGPD pendente; ele perde o acesso ao portal, e agendamentos, prontuário e comissões continuam com o nome dele. O CPF é único entre os pacientes não excluídos da clínica: o do paciente inativo continua ocupado (409), e o do excluído fica livre para uma ficha nova, que nasce sem o histórico da excluída | Essencial | Entregue | `POST /clients`, `PUT /clients/{client}`, `DELETE /clients/{client}` (inativa), `DELETE /clients/{client}/account` (exclui); tela `/patients` |
| RF-06.02 | A equipe deve buscar e listar pacientes por nome, telefone ou CPF; quem vê o CPF mascarado só acha o paciente por CPF digitando os 11 dígitos | Essencial | Entregue | `GET /clients`; tela `/patients` |
| RF-06.03 | A identidade completa do paciente só deve ser exibida a quem tem a permissão correspondente | Importante | Entregue | permissão `patients.view-identity` |
| RF-06.04 | A ficha do paciente deve mostrar o resumo (números de atendimento, "paciente desde") e o histórico de agendamentos | Importante | Entregue | `GET /clients/{client}/summary`, `GET /clients/{client}/appointments`; tela `/patients/{id}` |
| RF-06.05 | A equipe deve registrar alertas clínicos do paciente, como alergia e cuidado | Essencial | Entregue | `/clients/{client}/alerts` |
| RF-06.06 | A equipe clínica deve registrar notas sobre o paciente; o conteúdo clínico do paciente só abre para quem tem acesso total ao prontuário (`medical-records.full-access`) ou atendeu o paciente, e o cadastro (`patients.view`) não amplia esse alcance | Importante | Entregue | `/clients/{client}/notes`; `ClinicalAccess` |
| RF-06.07 | A equipe clínica deve anexar documentos ao paciente (consentimento, exame, receita e outros), servidos por link assinado; o conteúdo clínico do paciente só abre para quem tem acesso total ao prontuário (`medical-records.full-access`) ou atendeu o paciente, e o cadastro (`patients.view`) não amplia esse alcance. A URL assinada que serve o arquivo (`GET /clinical/documents/{document}`) fica fora dessa regra: o link só é emitido pela listagem e pelo envio, que passam por ela, e vale pela assinatura | Importante | Entregue | `/clients/{client}/documents`; `GET /clinical/documents/{document}`; `ClinicalAccess` |
| RF-06.08 | A equipe deve marcar o paciente como VIP | Desejável | Entregue | `PUT /clients/{client}` (`is_vip`) |
| RF-06.09 | A equipe clínica deve exportar o prontuário do paciente em PDF; o conteúdo clínico do paciente só abre para quem tem acesso total ao prontuário (`medical-records.full-access`) ou atendeu o paciente, e o cadastro (`patients.view`) não amplia esse alcance | Importante | Entregue | `GET /clients/{client}/medical-record.pdf`; `ClinicalAccess` |
| RF-06.10 | Quem tem a permissão de exportar pacientes deve exportar a lista de pacientes da clínica em CSV, ativos e inativos, fora os anonimizados e os excluídos. O arquivo é gerado na fila, quem pediu é avisado em tempo real quando ele fica pronto, o download é por link temporário e o pedido vale 24 horas; a exportação funciona também com a clínica bloqueada, suspensa ou com o teste vencido | Importante | Entregue | `POST /clients/export`, `GET /clients/exports/latest`, `GET /clients/exports/{id}`; permissão `patients.export`; aviso pelo canal privado do usuário (`POST /broadcasting/auth`); comando agendado `clients:expire-exports`; tela `/patients` |

## Módulo 07 — Agendamento

| ID | Requisito | Prioridade | Status | Onde está |
|---|---|---|---|---|
| RF-07.01 | A equipe deve criar agendamentos validando ao mesmo tempo profissional, sala e equipamentos, com bloqueio pessimista contra reservas simultâneas; conflito responde `RESOURCE_CONFLICT` (409) | Essencial | Entregue | `POST /appointments` |
| RF-07.02 | Em caso de conflito, o sistema deve sugerir os 3 próximos horários livres | Importante | Entregue | corpo da resposta 409 de `POST /appointments`; modal de agendamento em `/appointments` |
| RF-07.03 | O sistema deve calcular a disponibilidade por procedimento, profissional e sala, respeitando funcionamento, dias de atuação, fuso, ausências e manutenções | Essencial | Entregue | `GET /appointments/availability` |
| RF-07.04 | A equipe deve ver a agenda em grade, com o status visual de cada agendamento | Essencial | Entregue | `GET /appointments`; tela `/appointments` |
| RF-07.05 | A equipe deve editar o agendamento com revalidação dos recursos sob bloqueio; sem permissão de edição, o agendamento abre somente para leitura | Essencial | Entregue | `PUT /appointments/{id}`; tela `/appointments` |
| RF-07.06 | A equipe deve confirmar, cancelar, registrar a chegada (check-in) e marcar a falta do paciente | Essencial | Entregue | `PATCH /appointments/{id}/confirm`, `/cancel`, `/check-in`, `/no-show` |
| RF-07.07 | Agendamentos afetados por mudança de profissional, sala ou dia de atuação devem voltar para pendente com o motivo, ser identificados na agenda e sair da revisão na transição que a resolve | Importante | Entregue | campo `review_reason`; tela `/appointments` |
| RF-07.08 | Toda mudança no agendamento, inclusive procedimento, sala e preço, deve ficar registrada na trilha de auditoria | Importante | Entregue | trilha de atividades do agendamento (`AppointmentActivity`) |
| RF-07.09 | O profissional deve listar e abrir os próprios agendamentos, em qualquer status, sem ver os dos colegas | Essencial | Entregue | permissão `appointments.view-own` em `GET /appointments` e `GET /appointments/{id}`; `GET /dashboard/professional`; tela `/appointments` |
| RF-07.10 | Na equipe, o preço do agendamento só deve ser exibido a quem gere a agenda ou vê o financeiro; para os outros, como o profissional pelos padrões do papel, ele sai nulo | Importante | Entregue | `price` em `GET /appointments`, `GET /appointments/{id}`, `GET /appointments/unfinished` e `GET /clients/{client}/appointments`, e `total_investment` em `GET /clients/{client}/summary`, só com `appointments.view-all` ou `financial.view-reports` |
| RF-07.11 | O sistema deve listar os atendimentos iniciados cujo término passou há mais de uma hora sem o prontuário finalizado: a clínica inteira para quem tem acesso total ao prontuário, e só os próprios para o profissional | Importante | Entregue | `GET /appointments/unfinished`; aviso na tela `/dashboard` |

## Módulo 08 — Prontuário digital

| ID | Requisito | Prioridade | Status | Onde está |
|---|---|---|---|---|
| RF-08.01 | O profissional deve abrir o prontuário de um atendimento como rascunho, mesmo antes de escrever a evolução clínica, com no máximo um prontuário por atendimento | Essencial | Entregue | `POST /appointments/{appointment}/records`; telas `/appointments/{id}/session` e `/patients/{id}/records` |
| RF-08.02 | O profissional deve editar o prontuário enquanto ele estiver em rascunho | Essencial | Entregue | `PUT /records/{record}` |
| RF-08.03 | O profissional deve finalizar o prontuário, o que exige a evolução clínica e conclui o atendimento; finalizado, ele passa a ser imutável e só aceita adendos | Essencial | Entregue | `POST /records/{record}/finalize`, `POST /records/{record}/addenda`; tela `/appointments/{id}/session` |
| RF-08.04 | O prontuário deve registrar os produtos aplicados, com sugestão a partir do vocabulário da própria clínica; produtos aplicados e observações de pele são listas de até 50 itens | Importante | Entregue | `GET /clinical/applied-products`; `StoreClinicalRecordRequest` |
| RF-08.05 | O profissional deve anexar fotos de antes e depois ao prontuário, servidas por link temporário | Essencial | Entregue | `POST /appointments/{appointment}/records/{record}/photos`; `GET /clinical/photos/{photo}/{variant}` |
| RF-08.06 | A equipe clínica deve ver a linha do tempo do paciente com o conteúdo de cada sessão | Essencial | Entregue | `GET /clients/{client}/timeline`; tela `/patients/{id}/records` |
| RF-08.07 | A equipe clínica deve comparar fotos de antes e depois lado a lado | Importante | Entregue | `GET /clients/{client}/compare` |
| RF-08.08 | Criação, edição, finalização e adendos do prontuário devem ficar registrados na trilha de auditoria | Essencial | Entregue | trilha de atividades do prontuário (`MedicalRecordActivity`) |

## Módulo 09 — Privacidade e LGPD

| ID | Requisito | Prioridade | Status | Onde está |
|---|---|---|---|---|
| RF-09.01 | O cliente deve solicitar pelo portal a exportação ou a exclusão dos próprios dados e acompanhar as solicitações | Essencial | Entregue | `GET /privacy/requests`, `POST /privacy/requests`; tela `/portal/privacy` |
| RF-09.02 | A clínica deve listar as solicitações de um paciente, com a origem, o canal, quem registrou e quem executou cada uma, e executar a exportação (portabilidade) | Essencial | Entregue | `GET /privacy/requests/clients/{client}`, `POST /privacy/requests/{dataSubjectRequest}/export`; tela `/patients/{id}/records` |
| RF-09.03 | A clínica deve executar a exclusão por anonimização do titular, preservando o prontuário exigido por lei e sem gravar os dados pessoais antigos no histórico de alterações; a anonimização remove as fotos, encerra as sessões do titular e apaga a observação das solicitações LGPD dele | Essencial | Entregue | `POST /privacy/requests/{dataSubjectRequest}/anonymize` |
| RF-09.04 | A solicitação e a execução dos direitos do titular devem continuar disponíveis mesmo com o teste gratuito vencido e com a assinatura da clínica suspensa, cancelada ou bloqueada | Importante | Entregue | `routes/api/privacy.php` inteiro fora de `clinic.readable` e `clinic.writable` |
| RF-09.05 | A clínica deve registrar em nome do paciente a solicitação que chegou por fora do sistema, informando o canal (presencial, telefone, e-mail, WhatsApp ou outro) e, se quiser, uma observação; paciente já anonimizado não recebe solicitação nova | Importante | Entregue | `POST /privacy/requests/clients/{client}`; tela `/patients/{id}/records` |
| RF-09.06 | O sistema deve aceitar só uma solicitação pendente por tipo e paciente, venha ela do titular ou da clínica, e recusar a segunda com `RESOURCE_CONFLICT` | Importante | Entregue | `POST /privacy/requests`, `POST /privacy/requests/clients/{client}` |

## Módulo 10 — Financeiro e comissões

O módulo inteiro é o módulo pago `financial` do plano (RF-15.02): `plan.module:financial` antes do `permission:`
em `routes/api/financial.php`.

| ID | Requisito | Prioridade | Status | Onde está |
|---|---|---|---|---|
| RF-10.01 | O atendimento concluído deve gerar a comissão do profissional, percentual ou de valor fixo conforme o procedimento, quando a clínica trabalha com comissão | Essencial | Entregue | enums `CommissionType` e `CommissionStatus` |
| RF-10.02 | O profissional deve consultar as próprias comissões com os totais do período | Importante | Entregue | `GET /commissions`; tela `/financial` |
| RF-10.03 | O gestor deve fechar um período de comissões, marcando-as como pagas | Importante | Entregue | `POST /commissions/close`; tela `/financial` |
| RF-10.04 | O gestor deve acompanhar o painel financeiro: resumo, receita diária, receita por procedimento e por profissional | Importante | Entregue | `GET /financial/summary`, `/financial/revenue-daily`, `/financial/revenue-by-procedure`, `/financial/revenue-by-professional`; tela `/financial` |
| RF-10.05 | O gestor deve exportar o relatório financeiro em CSV e em PDF, inclusive para clínica sem comissão e para clínica bloqueada | Importante | Entregue | `GET /financial/export`, fora de `clinic.readable` |
| RF-10.06 | O profissional deve exportar o extrato das próprias comissões em PDF, inclusive com a clínica bloqueada | Desejável | Entregue | `GET /commissions/export`, fora de `clinic.readable` |
| RF-10.07 | O detalhe do agendamento deve prever se finalizar o prontuário vai lançar comissão, e a finalização deve devolver a comissão lançada, com a profissional e o valor; o valor só aparece para quem vê o relatório financeiro ou para a própria profissional com acesso às suas comissões | Desejável | Entregue | `GET /appointments/{id}` (`generates_commission`); `POST /records/{record}/finalize` (`commission`); tela `/appointments/{id}/session` |

## Módulo 11 — Portal do cliente

As rotas autenticadas do portal são o módulo pago `client_portal` do plano (RF-15.02) e passam pelos
portões de acesso da clínica: `clinic.readable`, `clinic.writable` e `plan.module:client_portal` antes do
`permission:` em `routes/api/portal.php`.

| ID | Requisito | Prioridade | Status | Onde está |
|---|---|---|---|---|
| RF-11.01 | O cliente deve criar a própria conta no portal pelo link da clínica, com a conta criada só depois da confirmação por e-mail; os pedidos não confirmados no prazo são apagados. Quando o CPF já tem ficha na clínica, ativa e ainda sem acesso, a confirmação não abre sessão nem muda a ficha: vira um pedido de vínculo, e quem edita pacientes (`patients.edit`) o aprova, liberando a ficha com o e-mail e a senha do cadastro e avisando a paciente por e-mail, ou o recusa. Com uma ficha excluída e outra não excluída com o mesmo CPF, vale a não excluída; a excluída sozinha não aceita vínculo | Importante | Entregue | `POST /portal/register`, `POST /portal/register/confirm` (`202` no pedido de vínculo); `GET /portal-link-requests`, `POST /portal-link-requests/{id}/approve`, `POST /portal-link-requests/{id}/reject`; telas `/register/patient` e `/register/patient/confirm`; comando agendado `portal:discard-expired-registrations` |
| RF-11.02 | O cliente deve consultar e editar o próprio perfil | Importante | Entregue | `GET /portal/profile`, `PATCH /portal/profile`; tela `/portal/profile` |
| RF-11.03 | O portal deve listar só os procedimentos que a clínica liberou para agendamento online | Essencial | Entregue | `GET /portal/procedures`; tela `/portal/booking` |
| RF-11.04 | O portal deve exibir os horários disponíveis para o procedimento escolhido | Essencial | Entregue | `GET /portal/availability`; tela `/portal/booking` |
| RF-11.05 | O cliente deve agendar pelo portal, com aviso quando já tem o mesmo procedimento agendado | Essencial | Entregue | `POST /portal/appointments`; tela `/portal/booking` |
| RF-11.06 | O cliente deve ver os próximos agendamentos e o histórico, e cancelar um agendamento | Importante | Entregue | `GET /portal/appointments`, `PATCH /portal/appointments/{id}/cancel`; telas `/portal/appointments` e `/portal/history` |

## Módulo 12 — Dashboard e métricas

| ID | Requisito | Prioridade | Status | Onde está |
|---|---|---|---|---|
| RF-12.01 | O gestor deve ver o painel do dia com receita, ocupação e comparação com o período anterior, e as faltas do mês com o valor dos atendimentos perdidos; os valores em reais só aparecem para quem vê o relatório financeiro, com o módulo `financial` no plano | Importante | Entregue | `GET /dashboard` (`today.revenue`, `month.no_show`); tela `/dashboard` |
| RF-12.02 | O painel deve mostrar a atividade recente da agenda, com quem fez cada ação | Desejável | Entregue | `GET /dashboard/activity`; tela `/dashboard` |
| RF-12.03 | O profissional deve ter um painel próprio com a agenda e os números dele, inclusive a comissão do dia e a do mês quando a clínica trabalha com comissão, o plano tem o módulo `financial` e ele pode ver as próprias comissões | Importante | Entregue | `GET /dashboard/professional` (`today.commission_amount`, `month.commission_amount`); tela `/dashboard` |
| RF-12.04 | O painel do gestor deve contar os conflitos de agenda evitados no mês: cada criação ou edição recusada por profissional, sala ou equipamento já ocupado fica registrada, e a mesma tentativa repetida conta uma vez | Desejável | Entregue | registro em `conflict_blocked_events`; `GET /dashboard` (`month.conflicts_blocked`); tela `/dashboard` |

## Módulo 13 — Análise preditiva

As rotas de `/analytics` são o módulo pago `predictive_analytics` do plano (RF-15.02):
`plan.module:predictive_analytics` antes do `permission:` em `routes/api/analytics.php`.

Quem calcula a recomendação é o serviço de análise preditiva
([`luxclin-ml-service`](https://github.com/GabrielKaring/luxclin-ml-service), seção 1.2 do
[README](README.md#12-escopo)). As rotas `/analytics` da API consultam as rotas `/api/ml` dele, com o
token de serviço e a clínica do usuário no `X-Tenant-Id` (`HttpPropensityClient` e
`HttpNextProcedureClient`), e ele lê as features pelas rotas internas do RF-13.02. Na coluna **Onde
está**, as rotas `/api/ml` e os ADR citados são do repositório do serviço de ML.

| ID | Requisito | Prioridade | Status | Onde está |
|---|---|---|---|---|
| RF-13.01 | O sistema deve materializar diariamente as features dos pacientes para a análise, respeitando o consentimento e sem usar dado posterior à data de referência, e rematerializar na publicação a clínica cuja data vigente ficou numa versão anterior da definição das features | Importante | Entregue | comando agendado `ml:build-features`; `ml:build-features --stale-only` no `deploy/deploy.sh` |
| RF-13.02 | A API deve servir ao serviço de análise as features por paciente, o agregado de propensão por faixa etária, as sequências de procedimento e as unidades de avaliação pseudonimizadas, por rotas internas autenticadas por token de serviço | Importante | Entregue | `GET /api/internal/feature-store/clients/{client}`, `/procedure-propensity`, `/procedure-sequences`, lidas no serviço de ML por `app/gateways/feature_store.py` (ADR 0002); `/evaluation-units`, lida só pelo script offline de avaliação do serviço de ML, não pelo gateway |
| RF-13.03 | O gestor deve ver a recomendação de procedimentos por faixa etária da clínica | Desejável | Entregue | `GET /analytics/age-bands`, `GET /analytics/procedure-propensity`, que consulta `GET /api/ml/procedure-propensity?age_band=` no serviço de ML (ADR 0015); tela `/analytics` |
| RF-13.04 | O gestor deve ver a recomendação de procedimentos para um paciente específico | Desejável | Entregue | `GET /analytics/procedure-propensity/clients/{client}`, que consulta `GET /api/ml/procedure-propensity/{client_id}` no serviço de ML (ADR 0015); tela `/analytics` |
| RF-13.05 | O gestor deve ver os próximos procedimentos mais prováveis após um procedimento, por coorte etária, e os indicados para um paciente específico, com a faixa etária que sustenta cada sugestão | Desejável | Entregue | `GET /analytics/next-procedure` e `GET /analytics/next-procedure/clients/{client}`, que consultam `GET /api/ml/next-procedure?procedure_id=&age_band=` e `GET /api/ml/next-procedure/{client_id}` no serviço de ML (ADR 0020), e a rota por paciente repassa a versão do modelo treinado por clínica (`trained-next-procedure-0.4.0+<sha8>`) quando o ML a serve; tela `/analytics` |
| RF-13.06 | O operador deve gravar numa clínica de demonstração, já com a análise preditiva no plano e acesso de leitura, um histórico sintético de atendimentos que alcance os mínimos da análise, com nomes e e-mails marcados como sintéticos, equipe sem login, nada daqui para a frente e uma única vez por banco | Desejável | Entregue | comando `demo:seed-ml-history`, com confirmação fora do `--force`; `MlDemoHistorySeeder` |

## Módulo 14 — Comunicação por e-mail

| ID | Requisito | Prioridade | Status | Onde está |
|---|---|---|---|---|
| RF-14.01 | O sistema deve enviar por fila os e-mails transacionais: convite, onboarding, confirmação do cadastro público da clínica e do autocadastro no portal (e o aviso de conta já existente), redefinição e troca de senha, troca de e-mail, conta travada, lembrete do atendimento (RF-14.05), lembretes e fim do teste gratuito, aviso de eliminação do teste, avisos da assinatura (pagamento confirmado com recibo, falha de cobrança, tolerância, suspensão, aviso de bloqueio, bloqueio, cancelamento agendado e efetivado, plano menor aplicado) e o alerta ao operador. Nome e texto digitados por alguém entram no e-mail como texto, sem virar link nem imagem | Essencial | Entregue | notificações em `app/Notifications/` (`Subscription*Notification`, `PortalRegistration*Notification`, `ClinicRegistration*Notification`, `TrialEndingNotification`, `TrialEndedNotification`, `ClinicNoticeNotification`, `OperatorAlertNotification`, `AppointmentReminderNotification`); `MailMarkdown::escape` |
| RF-14.02 | Os e-mails devem seguir a identidade visual do Luxclin | Desejável | Entregue | layout dos e-mails transacionais |
| RF-14.03 | O sistema deve receber do provedor os avisos de devolução e reclamação e deixar de enviar para o endereço afetado | Importante | Entregue | `POST /api/webhooks/resend` (assinado) |
| RF-14.04 | O sistema deve recusar o envio por provedor real quando o endereço da aplicação web é local, para que um ambiente de desenvolvimento não prejudique a reputação do domínio de envio (código `MAIL_CONFIGURATION_ERROR`) | Importante | Entregue | `MailConfigurationGuard` |
| RF-14.05 | Com o lembrete ligado pela clínica (nasce desligado), o sistema deve enviar na véspera, às 10h de Brasília, um lembrete por e-mail de cada atendimento pendente de amanhã, fora os em revisão e os das clínicas sem escrita, um por atendimento, e marcar na agenda se ele saiu ou por que não saiu. O lembrete só sai dentro do orçamento diário e mensal de e-mails, que nunca barra os e-mails do sistema | Importante | Entregue | comando agendado `appointments:send-reminders`; marca em `appointment_reminders` (`reminder` no agendamento); `PUT /clinic/settings` (`notifications.appointment_reminder`); `MAIL_REMINDER_DAILY_LIMIT` e `MAIL_REMINDER_MONTHLY_LIMIT`; telas `/appointments` e `/settings` |
| RF-14.06 | Com a confirmação ligada pela clínica, o lembrete deve levar um link com token opaco pelo qual a paciente, sem login, vê o resumo do atendimento e confirma a presença; atendimento cancelado, em revisão, com o horário já começado, iniciado, concluído ou com falta recusa a confirmação | Importante | Entregue | `GET /appointment-confirmation`, `POST /appointment-confirmation`; `PUT /clinic/settings` (`notifications.appointment_confirmation`); tela `/confirm-appointment` |

## Módulo 15 — Assinatura e cobrança

A fonte de verdade do módulo é o [documento 19 da arquitetura](../arquitetura/19-assinatura-e-cobranca.md).
As rotas de `/billing` exigem `permission:billing.manage`, que só o owner tem, e ficam fora dos portões de
acesso da clínica (`routes/api/billing.php`).

| ID | Requisito | Prioridade | Status | Onde está |
|---|---|---|---|---|
| RF-15.01 | O owner deve consultar os planos à venda (Essencial, Profissional e Premium), com os módulos e os preços mensal e anual de cada um e o plano recomendado no fim do teste | Importante | Entregue | `GET /billing/plans`; enums `PlanCode` e `PlanModule`; tela `/billing/plans` |
| RF-15.02 | Os módulos pagos `financial`, `client_portal` e `predictive_analytics` devem valer só para a clínica cujo plano efetivo os inclui, e a rota de módulo fora do plano deve responder `PLAN_UPGRADE_REQUIRED` antes da verificação de permissão. Durante o teste gratuito a clínica tem o plano Profissional; sem assinatura, o Essencial. A cobrança dos módulos é ligada pela chave `billing.enforce_modules`, ligada por padrão em produção | Essencial | Entregue | middleware `plan.module:<módulo>` em `routes/api/financial.php`, `routes/api/analytics.php` e `routes/api/portal.php`; `EntitlementService`; `config/billing.php` |
| RF-15.03 | O owner deve contratar a assinatura pelo checkout do gateway, pago com cartão, e a assinatura só deve valer depois que o gateway confirma o pagamento, pelo webhook, pela verificação pedida na volta do checkout ou pela reconciliação diária | Essencial | Entregue | `POST /billing/checkout`, `POST /billing/checkout/verify`; telas `/billing/plans` e `/billing/return` |
| RF-15.04 | O owner deve consultar a assinatura: plano, ciclo, situação, fim do período pago, troca agendada e pagamentos | Importante | Entregue | `GET /billing/subscription`; tela `/billing` |
| RF-15.05 | O sistema deve receber os eventos do gateway autenticados pelo segredo do webhook e pela assinatura do corpo, e nenhum evento deve ter efeito sem confirmação no gateway; o mesmo pagamento tem efeito uma única vez. A troca de plano registrada no gateway não tem efeito: é conferida contra a troca que a clínica pediu e só registrada | Essencial | Entregue | `POST /api/webhooks/abacatepay` (fora do `/v1`); `AbacatePayWebhookService`; `GatewayPlanChangeConfirmationService` (`subscription.plan_changed`) |
| RF-15.06 | A renovação paga deve estender o período a partir do fim anterior; a falha de cobrança deve ficar registrada e avisar a clínica por e-mail, sem mudar o acesso | Essencial | Entregue | `SubscriptionLifecycleService`, `SubscriptionPaymentFailureService` |
| RF-15.07 | Sem pagamento ao fim do período, a clínica deve manter o acesso total por 7 dias (`past_due`), ficar só em consulta por mais 30 dias (`suspended`, código `SUBSCRIPTION_INACTIVE`) e então ser bloqueada (`blocked`, código `CLINIC_ACCESS_BLOCKED`); a assinatura cancelada fica em consulta (`canceled`) por 30 dias depois do fim do período pago e então é bloqueada. Nenhum dado é apagado por falta de pagamento, e a clínica bloqueada ainda alcança a assinatura, as exportações e os direitos do titular. O owner regulariza com um checkout novo | Essencial | Entregue | enum `ClinicAccessStatus`; `config/billing.php`; middlewares `clinic.readable` e `clinic.writable` em `routes/api.php`; comando agendado `billing:process` |
| RF-15.08 | O owner deve trocar de plano: o plano maior vale na hora, com a cobrança da diferença proporcional, salvo quando essa diferença fica abaixo de R$ 5: aí o plano maior fica agendado para a próxima cobrança e vale nela, já pelo preço novo; o plano menor fica agendado para o fim do período, com a lista dos módulos que saem; o mensal pode passar a anual; e a troca agendada pode ser desfeita até a véspera da cobrança | Importante | Entregue | `POST /billing/subscription/change`, `DELETE /billing/subscription/scheduled-change`; tela `/billing` |
| RF-15.09 | O owner deve cancelar a assinatura informando o motivo, mantendo o acesso total até o fim do período pago, e reativá-la por um checkout novo, com os dias pagos que faltavam creditados | Importante | Entregue | `POST /billing/subscription/cancel`; enum `CancellationReason`; tela `/billing` |
| RF-15.10 | O sistema deve conferir diariamente com o gateway os checkouts pendentes e as assinaturas vigentes, ativando o pagamento sem webhook, gravando o cancelamento feito lá, aplicando a renovação perdida e pedindo ao gateway a troca de plano agendada | Importante | Entregue | comando agendado `billing:reconcile` |
| RF-15.11 | O operador da plataforma deve conceder e revogar assinatura manual, dar e tirar o preço de fundadora, registrar o reembolso e a contestação feitos no painel do gateway, listar o plano efetivo de cada clínica e sincronizar o catálogo de preços com o gateway, o que a publicação do backend também faz | Importante | Entregue | comandos `billing:grant`, `billing:revoke`, `billing:founder`, `billing:refund`, `billing:chargeback`, `billing:status` e `billing:catalog-sync`; `billing:catalog-sync` no `deploy/deploy.sh` |
| RF-15.12 | A clínica deve ser avisada por e-mail de cada marco da assinatura (pagamento confirmado, com recibo em PDF; falha de cobrança; tolerância; suspensão; aviso de bloqueio; bloqueio; cancelamento agendado e efetivado; plano menor aplicado), uma vez por marco, com nova tentativa diária do aviso que não saiu | Importante | Entregue | `Subscription*Notification` em `app/Notifications/`; `ClinicNoticeService`; comando agendado `billing:process` |
| RF-15.13 | A situação de cobrança que exige ação manual deve alertar o operador por e-mail e no log, e as mudanças da assinatura e do acesso devem ficar na trilha de auditoria `billing`, assim como a troca de plano confirmada pelo gateway; a troca que não confere com a pedida alerta o operador | Importante | Entregue | `OperatorAlerter` e `OperatorAlertNotification` (`OPERATOR_ALERT_EMAIL`); `BillingAuditRepository`; enums `OperatorAlertType` e `BillingActivity` |
