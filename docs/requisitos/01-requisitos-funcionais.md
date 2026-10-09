# Requisitos Funcionais

Requisitos funcionais do Luxclin, numerados por módulo (`RF-MM.NN`). Prioridade e status seguem as
convenções do [README](README.md#14-convenções-deste-documento). A coluna **Onde está** aponta o artefato
que comprova o status: rota da API (prefixo `/api/v1` omitido, salvo indicação), tela da aplicação web
(caminho da URL) ou comando de linha de comando.

## Módulo 01 — Cadastro da clínica, teste gratuito e onboarding

| ID | Requisito | Prioridade | Status | Onde está |
|---|---|---|---|---|
| RF-01.01 | O operador da plataforma deve provisionar uma clínica nova, criando os papéis padrão da clínica e o owner, e convidar o owner por e-mail a concluir o cadastro, com a opção de iniciar em teste gratuito | Essencial | Entregue | comando `clinic:provision` |
| RF-01.02 | O owner deve concluir o cadastro em passos a partir do link do convite: definir senha, completar o perfil, informar os dados da clínica (com CNPJ válido e único) e escolher as preferências | Essencial | Entregue | `POST /onboarding/session`, `POST /onboarding/password`, `/profile`, `/clinic`, `/preferences`; tela `/onboarding` |
| RF-01.03 | O sistema deve permitir reenviar o convite de onboarding vencido ou extraviado, com limite de solicitações | Importante | Entregue | `POST /onboarding/resend` |
| RF-01.04 | O sistema deve recusar o uso da API por clínica que ainda não concluiu o onboarding, com o código `ONBOARDING_INCOMPLETE` | Essencial | Entregue | middleware `onboarding.completed` em `routes/api.php` |
| RF-01.05 | Um visitante deve poder cadastrar uma clínica nova pela página pública de cadastro, confirmando o e-mail antes de a clínica ser criada, e a clínica deve nascer em teste gratuito de 14 dias. A resposta não deve revelar se o e-mail já tem conta | Importante | Entregue | `POST /auth/register-clinic`; tela `/register` |
| RF-01.06 | O sistema deve apagar os pedidos de cadastro público não confirmados dentro do prazo de 48 horas | Desejável | Entregue | comando agendado `clinic:discard-expired-registrations` |
| RF-01.07 | Vencido o teste gratuito, a clínica deve perder a escrita (código `TRIAL_EXPIRED`), o owner deve ser avisado 7 dias antes da eliminação, e a clínica não convertida deve ser eliminada 90 dias após o fim do teste | Importante | Entregue | middleware `clinic.writable`; comando agendado `clinic:process-trials` |
| RF-01.08 | O operador da plataforma deve converter uma clínica em teste para acesso ativo | Importante | Entregue | comando `clinic:convert-trial` |
| RF-01.09 | A clínica deve poder contratar uma assinatura pelo próprio sistema (checkout), com conversão e provisionamento automáticos | Importante | Planejado | — |
| RF-01.10 | O sistema deve apresentar ao owner um guia de configuração com o progresso de cada passo (clínica, equipe, salas, procedimentos, pacientes e agendamentos) e um tour guiado pelas áreas do sistema | Desejável | Entregue | `GET /clinic/setup-guide`, `POST /me/setup-tour/complete`; tour na aplicação web |

## Módulo 02 — Autenticação e sessão

| ID | Requisito | Prioridade | Status | Onde está |
|---|---|---|---|---|
| RF-02.01 | O usuário deve entrar com e-mail e senha e receber um token de acesso de 1 hora e um token de renovação de 7 dias, sem que as credenciais do cliente OAuth sejam expostas ao navegador | Essencial | Entregue | `POST /auth/login`; tela `/login` |
| RF-02.02 | O sistema deve renovar a sessão com rotação do token de renovação, aceitando reapresentação do mesmo token numa janela curta (renovações concorrentes) e invalidando a cadeia no reuso fora dela | Essencial | Entregue | `POST /auth/refresh` |
| RF-02.03 | O usuário deve poder sair do sistema, revogando a sessão atual | Essencial | Entregue | `POST /auth/logout`; botão de saída na aplicação web |
| RF-02.04 | O usuário deve poder redefinir a senha por e-mail, com link de curta duração e limite de solicitações | Essencial | Entregue | `POST /auth/forgot-password`, `POST /auth/reset-password`; telas `/forgot-password` e `/reset-password` |
| RF-02.05 | O usuário convidado deve definir a própria senha pelo link do convite | Essencial | Entregue | `POST /auth/set-password`; tela `/set-password` |
| RF-02.06 | O usuário autenticado deve poder trocar a própria senha | Importante | Entregue | `POST /auth/change-password`; seção de segurança em `/settings` |
| RF-02.07 | O sistema deve limitar as tentativas de login em série e, a partir de um limiar maior, travar a conta (código `ACCOUNT_LOCKED`) com desbloqueio por link enviado ao e-mail; o travamento é ligado por configuração, porque depende de e-mail entregue | Essencial | Entregue | limiter `login` em `POST /auth/login`; `LoginThrottleService` e `LoginLockService` |
| RF-02.08 | O usuário deve poder listar as próprias sessões ativas e encerrar uma ou todas | Importante | Entregue | `GET /auth/sessions`, `DELETE /auth/sessions`, `DELETE /auth/sessions/{id}`; seção de segurança em `/settings` |
| RF-02.09 | O usuário deve poder trocar o e-mail de acesso, com a troca efetivada só após a confirmação no endereço novo | Importante | Entregue | `POST /me/email-change`, `POST /me/email-change/resend`, `POST /auth/email-change/confirm`; tela `/confirm-email-change` |
| RF-02.10 | O usuário autenticado deve consultar o próprio perfil, papel e permissões, que orientam o que a interface exibe | Essencial | Entregue | `GET /me` |
| RF-02.11 | A indisponibilidade momentânea da renovação não deve mandar o usuário de volta para a tela de senha, e a navegação com acesso vencido deve renovar a sessão uma única vez | Importante | Entregue | tela `/session-unavailable`; proxy da aplicação web |

## Módulo 03 — Equipe, papéis e permissões

| ID | Requisito | Prioridade | Status | Onde está |
|---|---|---|---|---|
| RF-03.01 | O gestor deve listar, cadastrar (por convite) e editar os usuários da equipe, com papel e status ativo ou inativo | Essencial | Entregue | `GET /users`, `POST /users`, `PUT /users/{user}`; seção de equipe em `/settings` |
| RF-03.02 | Cada clínica deve ter os papéis owner, administrador, profissional e recepcionista, criados com permissões padrão; o papel de cliente é global | Essencial | Entregue | enum `ClinicRole`; criação no provisionamento da clínica |
| RF-03.03 | Quem tem a permissão de gerir a equipe deve editar a matriz de permissões dos papéis administrador, profissional e recepcionista da própria clínica; o owner é fixo com todas as permissões, e cada concessão ou revogação fica registrada | Importante | Entregue | `GET /settings/permissions`, `PUT /settings/permissions/{role}`; seção de permissões em `/settings` |
| RF-03.04 | Só o owner pode criar ou alterar outro owner, e o papel de um owner não pode ser alterado | Essencial | Entregue | Policies de usuário; `PUT /users/{user}` |
| RF-03.05 | O gestor deve gerir os profissionais: função, registro profissional, procedimentos que executa e status | Essencial | Entregue | `GET /professionals`, `POST /professionals`, `PUT /professionals/{professional}`; tela `/professionals` |
| RF-03.06 | O gestor deve registrar, editar e remover ausências do profissional, que bloqueiam a agenda dele no período | Importante | Entregue | `/professionals/{professional}/absences`; tela `/professionals` |
| RF-03.07 | Desativar um usuário ou profissional, ou retirar dele o papel de profissional, deve devolver para revisão os agendamentos futuros dele, com o motivo | Importante | Entregue | `PUT /users/{user}`, `PUT /professionals/{professional}` |

## Módulo 04 — Recursos e procedimentos

| ID | Requisito | Prioridade | Status | Onde está |
|---|---|---|---|---|
| RF-04.01 | O gestor deve cadastrar, editar, remover, ativar e desativar salas | Essencial | Entregue | `/rooms`, `/rooms/{room}/activate`, `/rooms/{room}/deactivate`; tela `/rooms` |
| RF-04.02 | O gestor deve cadastrar, editar, remover, ativar e desativar equipamentos | Essencial | Entregue | `/equipment`, `/equipment/lookup`; tela `/equipment` |
| RF-04.03 | O gestor deve cadastrar procedimentos com categoria, duração, preço, regra de comissão e se podem ser agendados pelo portal, e ativá-los ou desativá-los | Essencial | Entregue | `/procedures`, `/procedures/{procedure}/activate`, `/deactivate`; tela `/procedures` |
| RF-04.04 | O procedimento deve ser vinculado aos profissionais que o executam, às salas onde pode ocorrer e aos equipamentos que exige, e a agenda deve oferecer só as combinações válidas | Essencial | Entregue | `GET /procedures/{procedure}/professionals`, `GET /procedures/{procedure}/rooms` |
| RF-04.05 | O gestor deve agendar manutenção de sala ou equipamento; durante a janela o recurso não pode ser agendado, e os agendamentos da sala no período voltam para revisão | Importante | Entregue | `/maintenance-windows` |
| RF-04.06 | O gestor deve consultar a ocupação das salas | Desejável | Entregue | `GET /rooms/occupancy`; tela `/rooms` |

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
| RF-06.01 | A equipe deve cadastrar, editar e excluir pacientes da clínica | Essencial | Entregue | `POST /clients`, `PUT /clients/{client}`, `DELETE /clients/{client}`; tela `/patients` |
| RF-06.02 | A equipe deve buscar e listar pacientes | Essencial | Entregue | `GET /clients`; tela `/patients` |
| RF-06.03 | A identidade completa do paciente só deve ser exibida a quem tem a permissão correspondente | Importante | Entregue | permissão `patients.view-identity` |
| RF-06.04 | A ficha do paciente deve mostrar o resumo (números de atendimento, "paciente desde") e o histórico de agendamentos | Importante | Entregue | `GET /clients/{client}/summary`, `GET /clients/{client}/appointments`; tela `/patients/{id}` |
| RF-06.05 | A equipe deve registrar alertas clínicos do paciente, como alergia e cuidado | Essencial | Entregue | `/clients/{client}/alerts` |
| RF-06.06 | A equipe clínica deve registrar notas sobre o paciente | Importante | Entregue | `/clients/{client}/notes` |
| RF-06.07 | A equipe clínica deve anexar documentos ao paciente (consentimento, exame, receita e outros), servidos por link assinado | Importante | Entregue | `/clients/{client}/documents`; `GET /clinical/documents/{document}` |
| RF-06.08 | A equipe deve marcar o paciente como VIP | Desejável | Entregue | `PUT /clients/{client}` (`is_vip`) |
| RF-06.09 | A equipe clínica deve exportar o prontuário do paciente em PDF | Importante | Entregue | `GET /clients/{client}/medical-record.pdf` |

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
| RF-07.09 | O profissional deve ver os próprios agendamentos | Essencial | Entregue | permissão `appointments.view-own`; `GET /dashboard/professional` |

## Módulo 08 — Prontuário digital

| ID | Requisito | Prioridade | Status | Onde está |
|---|---|---|---|---|
| RF-08.01 | O profissional deve registrar a evolução clínica de um atendimento como rascunho, com no máximo um prontuário por atendimento | Essencial | Entregue | `POST /appointments/{appointment}/records`; tela `/patients/{id}/records` |
| RF-08.02 | O profissional deve editar o prontuário enquanto ele estiver em rascunho | Essencial | Entregue | `PUT /records/{record}` |
| RF-08.03 | O profissional deve finalizar o prontuário, que passa a ser imutável e só aceita adendos | Essencial | Entregue | `POST /records/{record}/finalize`, `POST /records/{record}/addenda` |
| RF-08.04 | O prontuário deve registrar os produtos aplicados, com sugestão a partir do vocabulário da própria clínica | Importante | Entregue | `GET /clinical/applied-products` |
| RF-08.05 | O profissional deve anexar fotos de antes e depois ao prontuário, servidas por link temporário | Essencial | Entregue | `POST /appointments/{appointment}/records/{record}/photos`; `GET /clinical/photos/{photo}/{variant}` |
| RF-08.06 | A equipe clínica deve ver a linha do tempo do paciente com o conteúdo de cada sessão | Essencial | Entregue | `GET /clients/{client}/timeline`; tela `/patients/{id}/records` |
| RF-08.07 | A equipe clínica deve comparar fotos de antes e depois lado a lado | Importante | Entregue | `GET /clients/{client}/compare` |
| RF-08.08 | Criação, edição, finalização e adendos do prontuário devem ficar registrados na trilha de auditoria | Essencial | Entregue | trilha de atividades do prontuário (`MedicalRecordActivity`) |

## Módulo 09 — Privacidade e LGPD

| ID | Requisito | Prioridade | Status | Onde está |
|---|---|---|---|---|
| RF-09.01 | O cliente deve solicitar pelo portal a exportação ou a exclusão dos próprios dados e acompanhar as solicitações | Essencial | Entregue | `GET /privacy/requests`, `POST /privacy/requests`; tela `/portal/privacy` |
| RF-09.02 | A clínica deve listar as solicitações de um paciente e executar a exportação (portabilidade) | Essencial | Entregue | `GET /privacy/requests/clients/{client}`, `POST /privacy/requests/{dataSubjectRequest}/export` |
| RF-09.03 | A clínica deve executar a exclusão por anonimização do titular, preservando o prontuário exigido por lei e sem gravar os dados pessoais antigos no histórico de alterações | Essencial | Entregue | `POST /privacy/requests/{dataSubjectRequest}/anonymize` |
| RF-09.04 | A solicitação e a execução dos direitos do titular devem continuar disponíveis mesmo com o teste gratuito da clínica vencido | Importante | Entregue | rotas de privacidade fora do bloqueio `clinic.writable` |

## Módulo 10 — Financeiro e comissões

| ID | Requisito | Prioridade | Status | Onde está |
|---|---|---|---|---|
| RF-10.01 | O atendimento concluído deve gerar a comissão do profissional, percentual ou de valor fixo conforme o procedimento, quando a clínica trabalha com comissão | Essencial | Entregue | enums `CommissionType` e `CommissionStatus` |
| RF-10.02 | O profissional deve consultar as próprias comissões com os totais do período | Importante | Entregue | `GET /commissions`; tela `/financial` |
| RF-10.03 | O gestor deve fechar um período de comissões, marcando-as como pagas | Importante | Entregue | `POST /commissions/close`; tela `/financial` |
| RF-10.04 | O gestor deve acompanhar o painel financeiro: resumo, receita diária, receita por procedimento e por profissional | Importante | Entregue | `GET /financial/summary`, `/financial/revenue-daily`, `/financial/revenue-by-procedure`, `/financial/revenue-by-professional`; tela `/financial` |
| RF-10.05 | O gestor deve exportar o relatório financeiro em CSV e em PDF, inclusive para clínica sem comissão | Importante | Entregue | `GET /financial/export` |
| RF-10.06 | O profissional deve exportar o extrato das próprias comissões em PDF | Desejável | Entregue | `GET /commissions/export` |

## Módulo 11 — Portal do cliente

| ID | Requisito | Prioridade | Status | Onde está |
|---|---|---|---|---|
| RF-11.01 | O cliente deve criar a própria conta no portal | Importante | Em andamento | `POST /portal/register` existe; a tela de cadastro no portal ainda não |
| RF-11.02 | O cliente deve consultar e editar o próprio perfil | Importante | Entregue | `GET /portal/profile`, `PATCH /portal/profile`; tela `/portal/profile` |
| RF-11.03 | O portal deve listar só os procedimentos que a clínica liberou para agendamento online | Essencial | Entregue | `GET /portal/procedures`; tela `/portal/booking` |
| RF-11.04 | O portal deve exibir os horários disponíveis para o procedimento escolhido | Essencial | Entregue | `GET /portal/availability`; tela `/portal/booking` |
| RF-11.05 | O cliente deve agendar pelo portal, com aviso quando já tem o mesmo procedimento agendado | Essencial | Entregue | `POST /portal/appointments`; tela `/portal/booking` |
| RF-11.06 | O cliente deve ver os próximos agendamentos e o histórico, e cancelar um agendamento | Importante | Entregue | `GET /portal/appointments`, `PATCH /portal/appointments/{id}/cancel`; telas `/portal/appointments` e `/portal/history` |

## Módulo 12 — Dashboard e métricas

| ID | Requisito | Prioridade | Status | Onde está |
|---|---|---|---|---|
| RF-12.01 | O gestor deve ver o painel do dia com receita, ocupação e comparação com o período anterior | Importante | Entregue | `GET /dashboard`; tela `/dashboard` |
| RF-12.02 | O painel deve mostrar a atividade recente da agenda, com quem fez cada ação | Desejável | Entregue | `GET /dashboard/activity`; tela `/dashboard` |
| RF-12.03 | O profissional deve ter um painel próprio com a agenda e os números dele | Importante | Entregue | `GET /dashboard/professional`; tela `/dashboard` |

## Módulo 13 — Análise preditiva

| ID | Requisito | Prioridade | Status | Onde está |
|---|---|---|---|---|
| RF-13.01 | O sistema deve materializar diariamente as features dos pacientes para a análise, respeitando o consentimento e sem usar dado posterior à data de referência | Importante | Entregue | comando agendado `ml:build-features` |
| RF-13.02 | A API deve servir ao serviço de análise as features por paciente, o agregado de propensão por faixa etária e as sequências de procedimento, por rotas internas autenticadas por token de serviço | Importante | Entregue | `GET /api/internal/feature-store/clients/{client}`, `/procedure-propensity`, `/procedure-sequences` |
| RF-13.03 | O gestor deve ver a recomendação de procedimentos por faixa etária da clínica | Desejável | Entregue | `GET /analytics/age-bands`, `GET /analytics/procedure-propensity`; tela `/analytics` |
| RF-13.04 | O gestor deve ver a recomendação de procedimentos para um paciente específico | Desejável | Entregue | `GET /analytics/procedure-propensity/clients/{client}`; tela `/analytics` |
| RF-13.05 | O gestor deve ver os próximos procedimentos mais prováveis após um procedimento, por coorte etária | Desejável | Em andamento | sequências servidas ao serviço de análise (RF-13.02); a exibição na tela da clínica ainda não existe |

## Módulo 14 — Comunicação por e-mail

| ID | Requisito | Prioridade | Status | Onde está |
|---|---|---|---|---|
| RF-14.01 | O sistema deve enviar por fila os e-mails transacionais: convite, onboarding, confirmação de cadastro, redefinição e troca de senha, troca de e-mail, conta travada e aviso de eliminação do teste | Essencial | Entregue | notificações em `app/Notifications/` |
| RF-14.02 | Os e-mails devem seguir a identidade visual do Luxclin | Desejável | Entregue | layout dos e-mails transacionais |
| RF-14.03 | O sistema deve receber do provedor os avisos de devolução e reclamação e deixar de enviar para o endereço afetado | Importante | Entregue | `POST /api/webhooks/resend` (assinado) |
| RF-14.04 | O sistema deve recusar o envio por provedor real quando o endereço da aplicação web é local, para que um ambiente de desenvolvimento não prejudique a reputação do domínio de envio (código `MAIL_CONFIGURATION_ERROR`) | Importante | Entregue | `MailConfigurationGuard` |
