# User Stories

Uma história por módulo funcional, no formato "Como… quero… para…", com os critérios de aceite e o
histórico datado. Os requisitos funcionais de cada história estão na
[matriz de rastreabilidade](README.md#4-matriz-de-rastreabilidade-us--rf).

**Como ler o histórico:** "Criada em" é a data em que a primeira parte da história foi especificada;
"Concluída em" é a data em que a última parte foi entregue, e só aparece quando a história inteira está
entregue. Os marcos registram o que entrou em cada data.

---

## US-01 — Cadastrar a clínica e começar a usar

**Como** dono de uma clínica de estética, **quero** cadastrar a minha clínica e ser guiado na
configuração inicial, **para** começar a usar o sistema sem depender de suporte e avaliá-lo antes de
contratar.

**Critérios de aceite**

1. A clínica pode nascer pelo provisionamento da operação ou pelo cadastro público; no cadastro público, a
   clínica só é criada depois que o e-mail é confirmado, e a resposta não revela se o e-mail já tem conta.
2. O owner recebe um convite por e-mail e conclui o cadastro em passos: senha, perfil, dados da clínica e
   preferências. CNPJ inválido ou já usado por outra clínica é recusado.
3. Enquanto o onboarding não termina, o restante da API responde `ONBOARDING_INCOMPLETE`.
4. A clínica do cadastro público tem 14 dias de teste gratuito. O owner, ou o administrador na falta de
   owner que receba e-mail, é lembrado do fim 4 dias e 1 dia antes e avisado no dia do fim. Vencido o
   prazo, a clínica perde a escrita (`TRIAL_EXPIRED`) e continua podendo ler; os mesmos destinatários são
   avisados antes da eliminação, e a clínica não convertida é eliminada 90 dias após o fim do teste.
5. O operador converte a clínica em teste para acesso ativo, com uma assinatura manual do plano escolhido.
6. Depois do onboarding, o owner vê o guia de configuração com o progresso de cada passo e pode fazer o
   tour guiado das áreas.
7. O owner contrata a assinatura pelo próprio sistema (checkout), e o pagamento confirmado no gateway
   converte a clínica em teste para acesso ativo, sem ação do operador (o restante da assinatura está na
   US-15).

**Status:** Entregue.

**Histórico**

| Data | Evento |
|---|---|
| 08/04/2026 | Criada: registro e configuração inicial da clínica |
| 22/04/2026 | Registro e configuração inicial da clínica entregues |
| 04/08/2026 | Especificados o provisionamento por convite, o onboarding em passos e o checkout com assinatura |
| 17/08/2026 | Autocadastro público aberto removido; provisionamento transacional da clínica por comando |
| 18/08/2026 | Onboarding em passos a partir do link do convite, na API e na tela |
| 08/10/2026 | Guia de onboarding com o mapa das áreas; fim do teste gratuito e eliminação da conta não convertida |
| 09/10/2026 | Cadastro público de clínica com confirmação de e-mail e teste gratuito de 14 dias |
| 13/10/2026 | Provisionamento e conversão do teste com assinatura manual do plano; aviso de eliminação ao administrador na falta de owner, e clínica retida, com alerta ao operador, quando ninguém recebe o aviso |
| 14/10/2026 | Checkout da assinatura, com a conversão do teste no pagamento confirmado; lembretes do fim do teste |
| Concluída em | 14/10/2026 |

---

## US-02 — Entrar e manter a sessão com segurança

**Como** usuário da clínica, **quero** entrar com e-mail e senha, continuar conectado enquanto trabalho e
recuperar o acesso quando esqueço a senha, **para** usar o sistema sem interrupção e sem expor a conta.

**Critérios de aceite**

1. Login com e-mail e senha devolve sessão de 1 hora, renovável por 7 dias; o segredo do cliente OAuth
   nunca chega ao navegador.
2. Renovações simultâneas do mesmo token dentro da janela de graça recebem o mesmo par; o reuso fora da
   janela invalida a cadeia (`REFRESH_TOKEN_REUSED`).
3. O botão de saída encerra a sessão; o usuário pode listar as sessões abertas e encerrar uma ou todas.
4. "Esqueci minha senha" envia um link de 15 minutos, com intervalo mínimo entre pedidos.
5. Tentativas de login em série são limitadas por e-mail e IP, com um teto mais alto por e-mail somado
   entre IPs, para que errar a senha de outro IP não faça o titular esperar; acima do limiar de travamento, a conta trava e o desbloqueio
   chega por e-mail. O travamento vem desligado por padrão e é ligado por configuração, porque depende de
   e-mail entregue.
6. A troca de e-mail só é efetivada depois da confirmação no endereço novo.
7. Indisponibilidade momentânea da API na renovação leva a uma tela de indisponibilidade, e não à tela de
   senha.

**Status:** Entregue.

**Histórico**

| Data | Evento |
|---|---|
| 09/04/2026 | Criada: autenticação OAuth2 e tela de login |
| 22/04/2026 | Login, renovação e encerramento de sessão, na API e na tela |
| 10/08/2026 | Botão de saída do sistema |
| 17/08/2026 | Validação de sessão nas rotas privadas; renovação concorrente não derruba sessão viva; indisponibilidade na renovação não leva à tela de senha |
| 26/08/2026 | Redefinição de senha por e-mail com link curto e limite de pedidos |
| 27/08/2026 | Proteção do login contra tentativas em série |
| 02/09/2026 | Limpeza dos tokens revogados e expirados; troca de rota com acesso vencido renova uma vez só |
| 07/10/2026 | Troca de e-mail com confirmação no endereço novo |
| 16/11/2026 | Espera do login contada por e-mail e IP, com teto mais alto por e-mail; conta inativa não usa nem renova token |
| 16/11/2026 | Login de e-mail sem conta ou de conta inativa no mesmo tempo da senha errada; troca de senha limitada por usuário |
| Concluída em | 07/10/2026 |

---

## US-03 — Montar a equipe e definir o que cada um pode fazer

**Como** owner ou administrador, **quero** cadastrar a equipe, atribuir papéis e ajustar as permissões de
cada papel, **para** que cada pessoa veja e faça só o que lhe cabe na clínica.

**Critérios de aceite**

1. O gestor convida um usuário por e-mail, com papel; o e-mail diz a clínica e o papel, e o convidado
   define a própria senha pelo link. O convite de quem ainda não ativou a conta pode ser reenviado, e o
   link anterior deixa de valer.
2. Os papéis administrador, profissional e recepcionista vêm com permissões padrão e podem ser ajustados
   pela clínica numa matriz; o owner é fixo com todas as permissões.
3. Cada permissão concedida ou revogada fica registrada com autor e data.
4. Só o owner cria ou altera outro owner, e o papel de um owner não muda.
5. O gestor registra a função, o registro profissional e os procedimentos de cada profissional, e as
   ausências que bloqueiam a agenda dele. Editar o owner, inclusive as ausências dele, exige também gerir
   usuários, e o último admin ativo não é desativado nem rebaixado a recepcionista ou profissional.
6. Desativar um usuário ou profissional encerra todas as sessões dele e devolve para revisão os
   agendamentos futuros dele, com o motivo; reativar não devolve a sessão antiga.
7. Quem atende é quem tem perfil profissional, qualquer que seja o papel; convidar ou promover alguém a
   profissional pela equipe cria o perfil, e o cadastro de profissional escolhe o papel da conta.
8. O membro já desativado pode ser excluído: sai da equipe e da agenda, perde o acesso, e o histórico
   continua com o nome dele.

**Status:** Entregue.

**Histórico**

| Data | Evento |
|---|---|
| 09/04/2026 | Criada: gestão de usuários e papéis, na API e na interface de administração |
| 18/05/2026 | Gestão de usuários e papéis por clínica, na API e na tela |
| 27/07/2026 | Especificada a gestão de profissionais, com atributos e ausências |
| 29/07/2026 | Especificadas as permissões configuráveis por papel |
| 01/10/2026 | Tela de profissionais, atributos do profissional e ausências |
| 06/10/2026 | Matriz de permissões configurável por clínica, com trilha |
| 21/10/2026 | Quem atende decidido pelo perfil profissional; papel escolhido no cadastro de profissional; convite e promoção pela equipe criam o perfil; listagem só com a equipe |
| 22/10/2026 | Convite com a clínica e o papel, reenvio do convite e exclusão de membro inativo |
| 16/11/2026 | Desativar usuário ou profissional encerra todas as sessões dele |
| 16/11/2026 | Editar o owner pelos profissionais, inclusive as ausências dele, exige gerir usuários; o último admin ativo não é desativado nem rebaixado, nem por operações simultâneas |
| 16/11/2026 | Quem edita a matriz só concede ou revoga permissão que tem; teto de 50 convites por dia por clínica |
| Concluída em | 22/10/2026 |

---

## US-04 — Cadastrar salas, equipamentos e procedimentos

**Como** gestor da clínica, **quero** cadastrar as salas, os equipamentos e os procedimentos, com os
vínculos entre eles, **para** que a agenda só ofereça combinações que a clínica consegue atender.

**Critérios de aceite**

1. Salas e equipamentos são cadastrados, editados, ativados e desativados; recurso inativo não é
   oferecido na agenda.
2. O procedimento tem categoria, duração, preço, regra de comissão e indicação de agendamento online.
3. O procedimento é vinculado aos profissionais que o executam, às salas onde pode ocorrer e aos
   equipamentos que exige.
4. Uma janela de manutenção tira a sala ou o equipamento de operação no período, e os agendamentos da sala
   naquele período voltam para revisão.
5. O gestor vê a ocupação do dia das salas e dos equipamentos.

**Status:** Entregue.

**Histórico**

| Data | Evento |
|---|---|
| 09/04/2026 | Criada: recursos físicos, procedimentos e a interface de cadastro |
| 19/05/2026 | Salas e equipamentos na API |
| 20/05/2026 | Tela de recursos físicos e procedimentos |
| 10/06/2026 | Procedimentos na API |
| 23/07/2026 | Vínculos procedimento-profissional e procedimento-sala para filtrar a agenda |
| 20/08/2026 | Validação do formulário de procedimentos corrigida |
| 28/09/2026 | Janelas de manutenção e ocupação das salas |
| 14/10/2026 | Ocupação do dia por equipamento |
| Concluída em | 14/10/2026 |

---

## US-05 — Configurar o funcionamento da clínica

**Como** gestor da clínica, **quero** definir os dados da clínica, os dias e horários de funcionamento, o
fuso e se trabalho com comissão, **para** que a agenda e o financeiro reflitam como a clínica opera.

**Critérios de aceite**

1. Dados cadastrais (nome, razão social, CNPJ, contato e endereço) são editáveis; CNPJ inválido ou de
   outra clínica é recusado.
2. O horário de funcionamento é definido por dia da semana, em intervalos de 30 minutos, com pelo menos um
   dia aberto.
3. Dia fechado não oferece horários, e fechar um dia devolve para revisão os agendamentos futuros dele.
4. A disponibilidade é calculada no fuso da clínica.
5. Com a comissão desligada, o atendimento concluído não gera comissão.

**Status:** Entregue.

**Histórico**

| Data | Evento |
|---|---|
| 23/07/2026 | Criada: janela de funcionamento por clínica com fuso no cálculo de disponibilidade; entregue no mesmo dia |
| 24/07/2026 | Configuração do horário de funcionamento na tela |
| 05/08/2026 | Dias de atuação configuráveis por clínica |
| 07/08/2026 | Grade semanal de dias de atuação na tela |
| 11/08/2026 | Clínica escolhe se trabalha com comissão |
| Concluída em | 11/08/2026 |

---

## US-06 — Cadastrar e acompanhar pacientes

**Como** recepcionista ou profissional, **quero** cadastrar, encontrar e consultar a ficha completa dos
pacientes, **para** atender com o histórico e os cuidados de cada um à mão.

**Critérios de aceite**

1. Pacientes são cadastrados, editados, inativados e buscados por nome, telefone ou CPF; inativar
   encerra as sessões do paciente no portal; o paciente
   inativo, sem agendamento pela frente nem solicitação LGPD pendente, pode ser excluído, e o histórico
   continua com o nome dele; o CPF do paciente excluído pode ser usado numa ficha nova, e o do inativo
   não.
2. A identidade completa só aparece para quem tem a permissão de vê-la, e quem vê o CPF mascarado só
   acha o paciente por CPF digitando os 11 dígitos.
3. A ficha mostra o resumo (atendimentos, "paciente desde"), o histórico de agendamentos, os alertas
   clínicos, as notas e os documentos; notas, documentos e o PDF do prontuário só abrem para quem tem
   acesso total ao prontuário ou atendeu o paciente.
4. O paciente pode ser marcado como VIP.
5. O prontuário do paciente é exportado em PDF, com limite de exportações.
6. Quem tem a permissão exporta a lista de pacientes em CSV; o arquivo é gerado na fila, o aviso de
   pronto chega em tempo real, e o pedido vale 24 horas, inclusive com a clínica bloqueada.

**Status:** Entregue.

**Histórico**

| Data | Evento |
|---|---|
| 09/04/2026 | Criada: cadastro e gestão de pacientes, na API e na tela |
| 10/06/2026 | Cadastro e busca de pacientes, na API e na tela |
| 16/07/2026 | Busca de pacientes no prontuário corrigida |
| 24/09/2026 | Dados da ficha do paciente: alertas, notas, documentos e resumo |
| 25/09/2026 | Números, VIP, "paciente desde" e exportação em PDF na ficha |
| 22/10/2026 | Exclusão de paciente inativo |
| 26/10/2026 | Exportação da lista de pacientes em CSV com aviso em tempo real |
| 16/11/2026 | Inativar o paciente encerra as sessões dele no portal |
| 16/11/2026 | Busca por CPF exato para quem vê o CPF mascarado; notas, documentos e PDF do prontuário pela regra clínica |
| 16/11/2026 | Excluir o paciente libera o CPF para uma ficha nova; o inativo continua ocupando |
| Concluída em | 26/10/2026 |

---

## US-07 — Agendar sem conflito de recursos

**Como** recepcionista, **quero** agendar procedimentos com a garantia de que profissional, sala e
equipamentos estão livres, **para** nunca marcar dois atendimentos no mesmo recurso.

**Critérios de aceite**

1. A criação valida ao mesmo tempo profissional, sala e equipamentos, sob bloqueio pessimista; duas
   reservas simultâneas do mesmo recurso não passam.
2. Em conflito, a resposta é 409 com os 3 próximos horários livres, que a tela oferece.
3. Ao escolher o procedimento, a tela só oferece os profissionais e as salas vinculados, e os horários vêm
   da disponibilidade real.
4. A edição revalida os recursos sob bloqueio; sem permissão de edição, o agendamento abre só para
   leitura.
5. A equipe confirma, cancela, registra a chegada e marca a falta; cada status tem cor própria na grade.
6. Agendamento em revisão aparece identificado na agenda e sai da revisão quando é confirmado, cancelado,
   tem a chegada registrada ou a falta marcada.
7. Toda mudança, inclusive procedimento, sala e preço, fica na trilha de auditoria.
8. A cobertura de testes do módulo é de pelo menos 90%.
9. O profissional lista e abre só os próprios agendamentos, e o preço só aparece para quem gere a agenda
   ou vê o financeiro.
10. Os atendimentos iniciados e não finalizados há mais de uma hora são listados para quem registra o
    prontuário.

**Status:** Entregue.

**Histórico**

| Data | Evento |
|---|---|
| 09/04/2026 | Criada: agendamento com validação simultânea de recursos e agenda visual |
| 01/07/2026 | Agendamento com validação simultânea de recursos e agenda visual |
| 17/07/2026 | Bloqueio pessimista e cobertura de testes de 90% no módulo |
| 23/07/2026 | Sugestão dos 3 próximos horários no conflito; encadeamento procedimento, profissional e sala; falta exibida corretamente |
| 29/07/2026 | Edição com revalidação sob bloqueio e modo somente leitura |
| 10/08/2026 | Confirmar agendamento e marcar falta, na API e na agenda |
| 20/08/2026 | Agendamentos em revisão identificados na agenda e revisão encerrada nas transições que a resolvem |
| 28/08/2026 | Trilha de auditoria completa, com procedimento, sala e preço |
| 07/10/2026 | Reserva de múltiplos equipamentos e resolução de recursos no portal |
| 21/10/2026 | Profissional lista e abre a própria agenda; preço só para quem gere a agenda ou vê o financeiro; lista de atendimentos iniciados e não finalizados |
| Concluída em | 21/10/2026 |

---

## US-08 — Registrar o atendimento no prontuário

**Como** profissional, **quero** registrar a evolução de cada atendimento com produtos e fotos e consultar
as sessões anteriores, **para** acompanhar o resultado do tratamento com segurança jurídica.

**Critérios de aceite**

1. O prontuário nasce em rascunho, vinculado a um atendimento, mesmo antes da evolução, e não pode haver
   dois para o mesmo atendimento.
2. O rascunho é editável; finalizar exige a evolução e conclui o atendimento, e o prontuário finalizado
   fica imutável e só aceita adendos.
3. Os produtos aplicados têm sugestão a partir do vocabulário da própria clínica.
4. Fotos de antes e depois são anexadas e servidas por link temporário.
5. A linha do tempo mostra o conteúdo clínico de cada sessão, e duas fotos podem ser comparadas lado a
   lado.
6. Cada criação, edição, finalização e adendo fica na trilha de auditoria.

**Status:** Entregue.

**Histórico**

| Data | Evento |
|---|---|
| 09/04/2026 | Criada: prontuário digital, linha do tempo e comparação antes e depois |
| 17/07/2026 | Edição do rascunho e respostas com as relações carregadas |
| 23/07/2026 | Registro de evolução clínica na API |
| 27/07/2026 | Linha do tempo e comparação antes e depois na API |
| 30/07/2026 | Edição do rascunho, adendos e sugestão de produtos aplicados na tela |
| 03/08/2026 | Linha do tempo e comparação lado a lado na tela; prontuário duplicado impedido |
| 04/08/2026 | Conteúdo clínico das sessões anteriores na linha do tempo |
| 13/08/2026 | Vocabulário de produtos aplicados da clínica |
| 21/10/2026 | Rascunho aberto sem a evolução, evolução obrigatória ao finalizar, e edição e finalização sob trava |
| 16/11/2026 | Produtos aplicados e observações de pele limitados a listas de até 50 itens |
| Concluída em | 21/10/2026 |

---

## US-09 — Atender os direitos do titular

**Como** cliente da clínica, **quero** pedir uma cópia dos meus dados ou a exclusão deles, **e como**
gestor, quero executar esses pedidos, **para** que a clínica cumpra a LGPD.

**Critérios de aceite**

1. O cliente pede, pelo portal, a exportação ou a exclusão e acompanha o andamento.
2. O gestor vê as solicitações de cada paciente, com a origem, o canal e quem registrou e executou, e
   executa a exportação. O pedido que chega por fora do sistema é registrado pela clínica em nome do
   paciente, com o canal.
3. A exclusão anonimiza o titular, preserva o prontuário exigido por lei e não grava os dados pessoais
   antigos no histórico de alterações.
4. Pedido e execução funcionam mesmo com o teste gratuito vencido e com a assinatura suspensa, cancelada
   ou bloqueada.
5. Só existe uma solicitação pendente por tipo e paciente; a segunda é recusada com `RESOURCE_CONFLICT`.
6. A anonimização apaga também a observação das solicitações do titular.

**Status:** Entregue.

**Histórico**

| Data | Evento |
|---|---|
| 17/07/2026 | Criada: exportação e exclusão de prontuários por solicitação do titular |
| 23/07/2026 | Exportação e exclusão na API; solicitação no portal e execução no painel |
| 01/10/2026 | Anonimização do titular sem os dados pessoais antigos no histórico de alterações |
| 13/10/2026 | Direitos do titular fora dos portões de leitura e de escrita da assinatura |
| 21/10/2026 | Clínica registra a solicitação em nome do paciente, com o canal |
| 22/10/2026 | Recusa da solicitação pendente duplicada, observação apagada na anonimização e visão da clínica na listagem |
| Concluída em | 22/10/2026 |

---

## US-10 — Calcular comissões e acompanhar o faturamento

**Como** gestor, **quero** que as comissões sejam calculadas a cada atendimento e acompanhar a receita da
clínica, **para** pagar a equipe corretamente e saber como a clínica está indo; **e como** profissional,
quero ver o que tenho a receber.

**Critérios de aceite**

1. O atendimento concluído gera comissão percentual ou fixa, conforme o procedimento, se a clínica usa
   comissão.
2. O profissional vê as próprias comissões com os totais do período e exporta o extrato em PDF.
3. O gestor fecha o período, e as comissões fechadas ficam como pagas.
4. O painel mostra resumo, receita diária, por procedimento e por profissional.
5. O relatório financeiro é exportado em CSV e em PDF, também para clínica sem comissão.
6. A cobertura de testes do módulo é de pelo menos 90%.
7. O detalhe do agendamento diz se finalizar o prontuário vai lançar comissão, e a finalização devolve a
   comissão lançada.

**Status:** Entregue.

**Histórico**

| Data | Evento |
|---|---|
| 09/04/2026 | Criada: repasses e comissões, visão de comissões e painel financeiro |
| 11/04/2026 | Comissões e fechamento mensal na API, com cobertura de 90% |
| 07/08/2026 | Comissões acessíveis ao profissional, com totais do período |
| 11/08/2026 | Visão de comissões na tela |
| 13/08/2026 | Fechamento de período na visão do gestor |
| 18/08/2026 | Painel financeiro do administrador |
| 20/08/2026 | Exportação do relatório financeiro em CSV |
| 02/10/2026 | Extrato de comissões e relatório financeiro em PDF |
| 26/10/2026 | Comissão prevista no detalhe do agendamento e devolvida ao finalizar o prontuário |
| Concluída em | 26/10/2026 |

---

## US-11 — Agendar pelo portal do cliente

**Como** cliente, **quero** agendar procedimentos e acompanhar meus horários pela internet, **para** não
depender do horário de atendimento da recepção.

**Critérios de aceite**

1. O portal lista só os procedimentos liberados para agendamento online.
2. Os horários oferecidos vêm da disponibilidade real da clínica.
3. Ao agendar um procedimento que já tem marcado, o cliente é avisado.
4. O cliente vê os próximos agendamentos e o histórico e cancela um agendamento.
5. O cliente consulta e edita o próprio perfil.
6. O cliente cria a própria conta pelo link da clínica, e a conta só nasce depois da confirmação por
   e-mail; pedido não confirmado no prazo é apagado. Quando o CPF já tem ficha na clínica, a
   confirmação não abre a conta: vira um pedido de vínculo, e o acesso só é liberado quando a equipe
   aprova, com aviso por e-mail.

**Status:** Entregue.

**Histórico**

| Data | Evento |
|---|---|
| 09/04/2026 | Criada: autenticação e agendamento self-service do cliente |
| 11/04/2026 | Autenticação e agendamento self-service na API |
| 19/08/2026 | Aplicação web do portal; procedimentos agendáveis, disponibilidade e recusa de procedimento não liberado online |
| 25/08/2026 | Aviso de procedimento repetido |
| 09/10/2026 | Autocadastro do cliente pelo link da clínica com confirmação por e-mail, na API e na tela |
| 16/11/2026 | Cadastro com CPF de ficha existente vira pedido de vínculo que a equipe aprova ou recusa, na API |
| 16/11/2026 | Com uma ficha excluída e uma ativa com o mesmo CPF, o pedido de vínculo vai para a ativa |
| Concluída em | 09/10/2026 |

---

## US-12 — Acompanhar o dia da clínica no painel

**Como** gestor, **quero** abrir o sistema e ver os números do dia e o que mudou na agenda, **e como**
profissional, quero ver o meu dia, **para** decidir rápido sem montar relatório.

**Critérios de aceite**

1. O painel do gestor mostra receita, ocupação e comparação com o período anterior, as faltas do mês com
   o valor perdido e os conflitos de agenda evitados no mês; os valores em reais só aparecem para quem vê
   o financeiro.
2. O painel lista a atividade recente da agenda, com quem fez cada ação.
3. O profissional vê os atendimentos do dia por status, os próximos e os procedimentos concluídos no
   período, e a comissão do dia e a do mês quando a clínica trabalha com comissão.

**Status:** Entregue.

**Histórico**

| Data | Evento |
|---|---|
| 09/04/2026 | Criada: dashboard administrativo |
| 28/08/2026 | Listagem de profissionais e dados do painel na API |
| 01/09/2026 | Dashboard administrativo |
| 23/10/2026 | Conflitos de agenda evitados no mês |
| 27/10/2026 | Comissão do dia e do mês no painel do profissional; faltas do mês em reais e faturamento do dia em valor decimal exato no painel do gestor |
| Concluída em | 27/10/2026 |

---

## US-13 — Receber recomendação de procedimentos

**Como** gestor, **quero** saber quais procedimentos têm mais procura por faixa etária e quais indicar a
um paciente, **para** planejar a oferta e o atendimento com base no histórico da clínica.

**Critérios de aceite**

1. As features são materializadas diariamente, só de pacientes com consentimento e sem usar dado posterior
   à data de referência.
2. O serviço de análise lê as features, o agregado de propensão, as sequências e as unidades de avaliação
   pseudonimizadas por rotas internas protegidas por token de serviço.
3. A tela de análise mostra a recomendação por faixa etária e a recomendação para um paciente, calculadas
   pelo serviço de análise preditiva (`luxclin-ml-service`) a pedido da API.
4. Faixa etária sem dados suficientes é sinalizada como de baixa confiança, e não como recomendação.
5. A tela de análise mostra os próximos procedimentos mais prováveis por faixa etária e para um paciente,
   também calculados pelo serviço de análise preditiva.

**Status:** Entregue.

**Histórico**

| Data | Evento |
|---|---|
| 01/07/2026 | Criada: pipeline de dados, serviço de análise, recomendação por faixa etária e próximos procedimentos |
| 14/09/2026 | Estrutura base, CI e observabilidade do serviço de análise |
| 16/09/2026 | Materialização das features no backend, com consentimento e sem vazamento temporal |
| 18/09/2026 | Recomendação de procedimentos por faixa etária no serviço de análise |
| 21/09/2026 | Agregado de propensão por faixa etária servido pelo backend |
| 23/09/2026 | Sequências de procedimento materializadas; próximos procedimentos por coorte no serviço de análise |
| 29/09/2026 | Painel de recomendação de procedimentos por faixa etária |
| 09/10/2026 | Próximos procedimentos por faixa etária e por paciente, na API e na tela |
| 04/11/2026 | Unidades de avaliação pseudonimizadas para a avaliação offline; faixa etária de cada sugestão do próximo procedimento |
| 05/11/2026 | Nova contagem das sequências de procedimento e rematerialização das features na publicação |
| 06/11/2026 | Próximos procedimentos por paciente pelo modelo treinado por clínica, quando o serviço de ML o serve, com recuo para o modelo de regras |
| 26/11/2026 | Histórico sintético de demonstração gravado pelo operador numa clínica existente, para a análise responder com dado |
| Concluída em | 05/11/2026 |

---

## US-14 — Receber e-mails confiáveis do sistema

**Como** usuário, **quero** receber os e-mails do sistema (convite, senha, confirmação) na caixa de
entrada e com a cara do Luxclin, **para** confiar na mensagem e concluir o que ela pede.

**Critérios de aceite**

1. Os e-mails transacionais saem pela fila, por provedor dedicado.
2. Todos seguem a identidade visual do Luxclin.
3. Devolução e reclamação informadas pelo provedor suspendem o envio para o endereço.
4. Ambiente de desenvolvimento não consegue enviar por provedor real.
5. Com o lembrete ligado pela clínica, a paciente com atendimento pendente amanhã recebe o lembrete na
   véspera, e a agenda mostra se ele saiu ou por que não saiu; o volume respeita um orçamento diário e
   mensal, que nunca barra os e-mails do sistema.
6. Com a confirmação ligada, a paciente confirma a presença pelo link do lembrete, sem login.

**Status:** Entregue.

**Histórico**

| Data | Evento |
|---|---|
| 04/08/2026 | Criada: e-mail transacional por provedor dedicado |
| 19/08/2026 | E-mail transacional pelo provedor dedicado |
| 08/09/2026 | Identidade visual dos e-mails e defesa contra devolução |
| 21/09/2026 | Envio a partir de ambiente de desenvolvimento bloqueado |
| 29/10/2026 | Lembrete e confirmação de presença por e-mail na véspera |
| 16/11/2026 | Nome e texto digitados entram no e-mail como texto, sem virar link nem imagem |
| Concluída em | 29/10/2026 |

---

## US-15 — Assinar um plano e manter a clínica em dia

**Como** owner, **quero** escolher um plano, pagar pelo próprio sistema, trocar de plano e cancelar quando
precisar, **para** continuar usando o Luxclin depois do teste sem depender da operação da plataforma.

**Critérios de aceite**

1. O owner vê os planos à venda (Essencial, Profissional e Premium), com os módulos e os preços mensal
   e anual, e o plano recomendado no fim do teste. Só o owner gerencia a assinatura; os outros papéis
   veem quem é o responsável.
2. A assinatura é paga com cartão no checkout do gateway e só vale depois que o gateway confirma o
   pagamento, pelo webhook, pela verificação na volta do checkout ou pela reconciliação diária.
3. A clínica usa só os módulos pagos do seu plano: fora do plano, a rota responde `PLAN_UPGRADE_REQUIRED`.
4. Sem pagamento, a clínica mantém o acesso total por 7 dias, fica só em consulta por mais 30
   (`SUBSCRIPTION_INACTIVE`) e então é bloqueada (`CLINIC_ACCESS_BLOCKED`); nenhum dado é apagado, e a
   clínica bloqueada ainda alcança a assinatura, as exportações e os direitos do titular.
5. O plano maior vale na hora, com a cobrança da diferença; se a diferença fica abaixo de R$ 5, o plano
   maior fica agendado e vale na próxima cobrança, já pelo preço novo. O plano menor fica agendado para o
   fim do período, com a lista dos módulos que saem, e a troca agendada pode ser desfeita.
6. O cancelamento pede o motivo e mantém o acesso até o fim do período pago; reativar credita os dias
   pagos que faltavam.
7. A clínica recebe por e-mail cada marco da assinatura, com recibo em PDF no pagamento confirmado.
8. O operador concede assinatura manual, dá o preço de fundadora e registra reembolso e contestação, e é
   alertado por e-mail quando a cobrança exige ação manual.

**Status:** Entregue.

**Histórico**

| Data | Evento |
|---|---|
| 04/08/2026 | Criada: checkout com assinatura, especificado com o provisionamento por convite |
| 13/10/2026 | Planos por clínica, assinatura manual pelo operador, plano no perfil e régua de acesso com os portões de leitura e escrita; telas de planos, retorno do checkout, minha assinatura, troca e cancelamento |
| 14/10/2026 | Checkout no gateway, webhook confirmado no gateway, módulos por plano, renovação, falha de cobrança, troca de plano, cancelamento, reativação, reconciliação diária e e-mails com recibo; regularização na tela |
| 27/10/2026 | Premium à venda e catálogo de preços novo, sincronizado com o gateway na própria publicação |
| 13/11/2026 | Troca de plano registrada no gateway conferida contra a pedida pela clínica: a que confere vai para a trilha `billing`, a divergente ou desconhecida alerta o operador, sem mudar a assinatura; a publicação recusa o gateway em Dev Mode em produção |
| Concluída em | 27/10/2026 |
