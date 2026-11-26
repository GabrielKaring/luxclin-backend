# Especificação de Requisitos do Luxclin

Especificação de requisitos de software do Luxclin, no formato inspirado na IEEE 830 e na ISO/IEC/IEEE
29148. Reúne o propósito e o escopo do sistema, os atores, os requisitos funcionais por módulo, as user
stories com critérios de aceite e histórico, os requisitos não funcionais e a matriz de rastreabilidade.

## Documentos

| Documento | Conteúdo |
|---|---|
| Este arquivo | Introdução, atores, convenções, controle de versões e matriz de rastreabilidade |
| [01-requisitos-funcionais.md](01-requisitos-funcionais.md) | Requisitos funcionais (RF) por módulo, com prioridade, status e onde estão no sistema |
| [02-user-stories.md](02-user-stories.md) | User stories por módulo, com critérios de aceite e histórico datado |
| [03-requisitos-nao-funcionais.md](03-requisitos-nao-funcionais.md) | Requisitos não funcionais (RNF): segurança, LGPD, multi-tenancy, desempenho, testes, observabilidade, CI/CD e deploy, e os do serviço de análise preditiva |

## Controle de versões

As versões acompanham os marcos datados do projeto: cada uma registra o que passou a fazer parte da
especificação ou foi entregue até aquela data.

| Versão | Data | Descrição |
|---|---|---|
| 0.1 | 08/04/2026 | Primeira definição de escopo: cadastro e configuração inicial da clínica |
| 0.2 | 09/04/2026 | Levantamento inicial dos módulos: autenticação, equipe e papéis, recursos, procedimentos, pacientes, agendamento, prontuário, financeiro, portal do cliente, dashboard, qualidade e infraestrutura |
| 0.3 | 22/04/2026 | Cadastro inicial da clínica, login, renovação e encerramento de sessão entregues |
| 0.4 | 10/06/2026 | Usuários e papéis, salas, equipamentos, procedimentos e cadastro de pacientes entregues |
| 0.5 | 01/07/2026 | Agendamento com validação simultânea de recursos entregue; inclusão do módulo de análise preditiva |
| 0.6 | 23/07/2026 | Prontuário digital, privacidade e LGPD, horário de funcionamento e sugestão de horários no conflito |
| 0.7 | 19/08/2026 | Provisionamento e onboarding por convite no lugar do autocadastro; painel financeiro, portal do cliente e e-mail transacional |
| 0.8 | 11/09/2026 | Dashboard administrativo, recuperação de senha, proteção do login, fila supervisionada e observabilidade |
| 0.9 | 29/09/2026 | Análise preditiva, identidade visual nova das telas e ficha completa do paciente |
| 0.10 | 08/10/2026 | Permissões configuráveis por clínica, troca de e-mail, guia de onboarding e ciclo de vida do teste gratuito |
| 1.0 | 09/10/2026 | Cadastro público de clínica com teste gratuito; especificação consolidada no repositório |
| 1.1 | 16/10/2026 | Especificação alinhada ao código depois da LUX-260 (autocadastro no portal, próximos procedimentos na tela e teto por usuário nas rotas de sessões), da LUX-200 (módulo 15, assinatura e cobrança, com os portões de plano e de acesso nos módulos afetados) e da LUX-99 (publicação na VPS, health, trava de configuração e backup) |
| 1.2 | 16/10/2026 | Serviço de análise preditiva (`luxclin-ml-service`, FastAPI) descrito como parte do sistema: as rotas dele que calculam cada recomendação no módulo 13 e os requisitos não funcionais já entregues por ele (RNF-26 a RNF-30); o RNF-21 passa a cobrir os três repositórios |
| 1.3 | 05/11/2026 | Especificação alinhada ao código entregue desde a 1.2: perfil profissional decidindo quem atende, reenvio de convite e exclusão de membro inativo e de paciente inativo; exportação da lista de pacientes em CSV com aviso em tempo real; agenda própria do profissional, preço por permissão e atendimentos não finalizados; prontuário aberto antes da evolução; solicitação LGPD registrada pela clínica e recusa da pendente duplicada; comissão prevista e lançada na finalização; faltas do mês em reais, comissão do dia e do mês e conflitos evitados nos painéis; lembrete e confirmação de presença por e-mail na véspera; Premium à venda; barreira de isolamento do usuário, monitor de cron e produção publicada desde 19/10/2026 |
| 1.4 | 05/11/2026 | RNF-09 estendido ao registro de jobs que falharam e aos frames do stack trace no Sentry, que saem sem argumentos: exceção gravada sem os valores do SQL, sem o bloco de detalhe do banco nem os argumentos do trace, filtro das linhas antigas a cada publicação e payload cifrado nos jobs e nas notificações com dado pessoal ou token; RNF-25 com o filtro no deploy |
| 1.5 | 05/11/2026 | RNF-31: a rota interna das unidades de avaliação responde sem depender das estatísticas do planner do PostgreSQL, e o histórico sintético do ML deixa de rodar `ANALYZE` depois da carga |
| 1.6 | 06/11/2026 | RF-13.05: a rota de próximos procedimentos por paciente repassa a versão do modelo treinado por clínica quando o serviço de ML a serve, com recuo para o modelo de regras |
| 1.7 | 13/11/2026 | RNF-25: a trava de configuração de produção recusa o gateway de pagamento em Dev Mode; RF-15.05 e RF-15.13: o evento `subscription.plan_changed` do gateway é conferido contra a troca pedida pela clínica e só registrado na trilha `billing`, com alerta ao operador na divergência (LUX-330) |
| 1.8 | 16/11/2026 | RF-02.07: espera do login contada por e-mail e IP, com teto mais alto só por e-mail (`AUTH_LOGIN_EMAIL_MAX_ATTEMPTS`); RF-03.07 e RF-06.01: desativar usuário, profissional ou paciente encerra todas as sessões dele, e conta inativa não usa nem renova token |
| 1.9 | 16/11/2026 | RF-06.02: quem vê o CPF mascarado só acha o paciente por CPF completo; RF-06.06, RF-06.07 e RF-06.09: notas, documentos e PDF do prontuário só para quem tem acesso total ao prontuário ou atendeu o paciente; RF-03.05 e RF-03.06: editar o owner pelos profissionais, inclusive as ausências dele, exige `users.manage`, e o último admin ativo não é desativado nem rebaixado a recepcionista ou profissional (422 em `is_active` ou em `role`; promovê-lo a owner é permitido), nem por duas operações simultâneas; RF-06.07: a URL assinada do documento fica fora da regra clínica |
| 1.10 | 16/11/2026 | RF-11.01: o cadastro do portal com CPF de ficha existente vira pedido de vínculo (`202`, sem sessão e sem tocar a ficha), que quem edita pacientes aprova, liberando a ficha com o e-mail e a senha do cadastro, ou recusa; RF-03.05: a desativação e o rebaixamento do último admin apontam também a edição do usuário (`PUT /users/{user}`) |
| 1.11 | 16/11/2026 | RF-14.01: nome e texto digitados entram no e-mail como texto; RF-02.06 e RF-03.01: troca de senha limitada por usuário e convites limitados a 50 por dia por clínica; RF-02.07: login de e-mail sem conta ou de conta inativa no mesmo tempo da senha errada; RF-03.03: quem edita a matriz só concede ou revoga permissão que tem; RF-08.04: listas do prontuário com até 50 itens; RNF-03, RNF-07, RNF-11 e RNF-25: tetos por conta, identificador não-UUID com `NOT_FOUND`, portões de clínica recusando usuário sem clínica, trava de configuração exigindo os módulos por plano e imagem que só sobe com `APP_ENV=production` |
| 1.12 | 16/11/2026 | RF-06.01: excluir o paciente libera o CPF para uma ficha nova na clínica, e o paciente inativo continua ocupando o CPF; RF-11.01: o cadastro do portal com CPF de ficha ativa e de ficha excluída vira pedido de vínculo para a ativa, e a recusa continua quando a excluída é a única; RF-14.01: a versão em texto puro do e-mail mostra o texto digitado sem as barras do escape |
| 1.13 | 16/11/2026 | RNF-01: sem as rotas `oauth/*` do Passport; RNF-03: o teto das rotas internas da feature store conta só a requisição com token válido; RNF-18: portas do ambiente de desenvolvimento só no loopback; RNF-25: rede de borda separada da rede do backend, php-fpm aceitando só o nginx, listener interno restrito à API versionada, à interna e ao health, publicação que sobe a pilha inteira quando o compose muda e actions fixadas por SHA |
| 1.14 | 16/11/2026 | RNF-32: o CI audita as dependências PHP de produção pelo `composer.lock` e reprova alerta de severidade alta, crítica ou sem severidade e pacote abandonado; Laravel, Symfony, Guzzle, CommonMark, phpseclib, sodium_compat e Flysystem atualizados até o audit sair limpo |
| 1.15 | 17/11/2026 | RNF-21: no backend, o portão do SonarCloud sai do PR de release (`develop` → `main`), pelo limite de 50 mil linhas da organização no plano gratuito do SonarCloud; continua no PR para a `main` vindo de outra branch (hotfix) |
| 1.16 | 26/11/2026 | RF-13.06: histórico sintético de demonstração da análise preditiva, gravado pelo operador numa clínica existente com o comando `demo:seed-ml-history` |

## 1. Introdução

### 1.1 Propósito

Este documento descreve o que o Luxclin faz e com que qualidade deve fazê-lo. Serve de referência para
quem avalia, mantém ou evolui o sistema, e liga cada requisito ao artefato que o implementa (rota da API,
tela ou comando), de modo que a especificação possa ser conferida contra o código.

### 1.2 Escopo

O Luxclin é um sistema de gestão para clínicas de estética, oferecido como software multiclínica
(cada clínica é um inquilino isolado). Cobre:

- cadastro da clínica, teste gratuito de 14 dias e onboarding guiado;
- assinatura e cobrança: planos, checkout, módulos pagos por plano e régua de acesso por pagamento;
- equipe, papéis e permissões configuráveis por clínica;
- salas, equipamentos e procedimentos;
- pacientes, a ficha do paciente e a exportação da lista de pacientes;
- agenda com validação simultânea de profissional, sala e equipamentos, e lembrete e confirmação de presença por e-mail;
- prontuário digital com fotos, linha do tempo e comparação antes e depois;
- privacidade e direitos do titular (LGPD);
- comissões e relatórios financeiros;
- portal do cliente para agendamento self-service;
- dashboards e análise preditiva de procedimentos por faixa etária.

O sistema é composto por três partes, cada uma com repositório, CI e publicação próprios, todas na
mesma VPS:

- **API** (Laravel, este repositório): regra de negócio, banco transacional e as rotas `/api/v1`;
- **aplicação web** (Next.js, repositório `luxclin-frontend`), que é o único ponto exposto ao navegador;
- **serviço de análise preditiva** (FastAPI, repositório
  [`luxclin-ml-service`](https://github.com/GabrielKaring/luxclin-ml-service)), que calcula as
  recomendações do módulo 13. Ele não acessa o banco transacional: lê as features que a API materializa
  e expõe por rotas internas, e fica na rede interna da VPS, sem porta publicada. Quem pede as
  recomendações a ele é a API; o front nunca fala com ele.

A página pública de apresentação do produto fica em site separado e não faz parte desta especificação.

**Fora do escopo atual:** pagamento de procedimentos pelo paciente, emissão de nota fiscal, aplicativo
móvel nativo e integração com agendas externas.

### 1.3 Definições

| Termo | Significado |
|---|---|
| Clínica | Inquilino do sistema. Todos os dados de negócio pertencem a uma clínica |
| Owner | Dono da clínica, com acesso integral e fixo |
| Paciente / cliente | Pessoa atendida pela clínica. "Cliente" é o termo usado no portal |
| Teste gratuito | Período de 14 dias de uso pleno de uma clínica nova, antes da conversão |
| Assinatura | Contrato da clínica com um plano (Essencial, Profissional ou Premium), pago pelo checkout do gateway ou concedido manualmente pelo operador |
| Módulo pago | Parte do sistema que depende do plano: financeiro (`financial`), portal do cliente (`client_portal`) e análise preditiva (`predictive_analytics`) |
| Régua de acesso | Sequência de estados da clínica sem pagamento: acesso total por 7 dias, só consulta por 30 dias e bloqueio |
| Prontuário | Registro clínico de um atendimento: evolução, produtos aplicados, fotos e adendos |
| Revisão | Situação de um agendamento que perdeu uma condição (profissional, sala, dia de atuação) e voltou a pendente com o motivo |
| Titular | A pessoa a quem os dados pessoais se referem, no sentido da LGPD |

### 1.4 Convenções deste documento

- **Identificadores:** `RF-MM.NN` (módulo e número), `US-NN` e `RNF-NN`.
- **Prioridade:** **Essencial** (sem ele o sistema não cumpre o propósito), **Importante** (necessário
  para uso real, mas o núcleo funciona sem ele) e **Desejável** (agrega valor, pode ser adiado).
- **Status:** **Entregue** (implementado e com artefato na `develop`), **Em andamento** (iniciado ou
  parcialmente disponível) e **Planejado** (especificado, ainda não iniciado).
- Datas no formato DD/MM/AAAA.

## 2. Atores

| Ator | Descrição | Como acessa |
|---|---|---|
| Owner | Dono da clínica. Conclui o onboarding, tem a matriz inteira de permissões, é o único que cria ou altera outro owner e o único que gerencia a assinatura (`billing.manage`) | Aplicação web |
| Administrador | Gestor da clínica. Permissões padrão de gestão, editáveis pela clínica | Aplicação web |
| Profissional | Quem executa os procedimentos. Vê a própria agenda, registra prontuário e consulta as próprias comissões | Aplicação web |
| Recepcionista | Opera a agenda e o cadastro de pacientes | Aplicação web |
| Cliente | Paciente com conta no portal. Agenda, acompanha o histórico e exerce os direitos de titular | Portal do cliente |
| Visitante | Pessoa sem conta que cadastra uma clínica nova em teste gratuito | Página de cadastro |
| Operador da plataforma | Equipe que opera o Luxclin. Provisiona clínicas em teste gratuito ou com assinatura manual, converte o teste em acesso ativo, concede ou revoga assinatura manual, dá o preço de fundadora, registra reembolso e contestação e recebe os alertas de cobrança | Comandos de linha de comando; e-mail de alerta |
| Serviço de análise preditiva | Componente do próprio sistema (seção 1.2), não pessoa nem sistema de terceiros. Para a API, é quem lê as features pelas rotas internas e quem responde às consultas de recomendação | Rotas internas com token de serviço |
| Provedor de e-mail | Entrega o e-mail transacional e informa devoluções e reclamações | Webhook assinado |
| Gateway de pagamento (AbacatePay) | Processa o checkout e as cobranças da assinatura e informa os eventos de pagamento, que só têm efeito depois de conferidos no próprio gateway | Webhook com segredo e assinatura do corpo |

## 3. Visão geral dos requisitos

| Módulo | RF | User stories |
|---|---|---|
| 01. Cadastro da clínica, teste gratuito e onboarding | 10 | US-01 |
| 02. Autenticação e sessão | 11 | US-02 |
| 03. Equipe, papéis e permissões | 10 | US-03 |
| 04. Recursos e procedimentos | 6 | US-04 |
| 05. Configurações da clínica | 5 | US-05 |
| 06. Pacientes | 10 | US-06 |
| 07. Agendamento | 11 | US-07 |
| 08. Prontuário digital | 8 | US-08 |
| 09. Privacidade e LGPD | 6 | US-09 |
| 10. Financeiro e comissões | 7 | US-10 |
| 11. Portal do cliente | 6 | US-11 |
| 12. Dashboard e métricas | 4 | US-12 |
| 13. Análise preditiva | 6 | US-13 |
| 14. Comunicação por e-mail | 6 | US-14 |
| 15. Assinatura e cobrança | 13 | US-15 |
| **Total** | **119** | **15** |

Situação das user stories: 15 Entregue.

Requisitos não funcionais: 32, em [03-requisitos-nao-funcionais.md](03-requisitos-nao-funcionais.md): 30
Entregue e 2 Em andamento (RNF-05, IP real do cliente provado na produção publicada; e RNF-25, destino
do backup ligado e restauração provada na VPS).

Situação dos RF: 119 Entregue.

## 4. Matriz de rastreabilidade US ↔ RF

Cada user story cobre os requisitos funcionais do seu módulo. As linhas abaixo listam os RF por história;
um RF pode aparecer em mais de uma quando a história o exercita.

| User story | Requisitos funcionais |
|---|---|
| US-01 Cadastrar a clínica e começar a usar | RF-01.01, RF-01.02, RF-01.03, RF-01.04, RF-01.05, RF-01.06, RF-01.07, RF-01.08, RF-01.09, RF-01.10, RF-14.01 |
| US-02 Entrar e manter a sessão com segurança | RF-02.01, RF-02.02, RF-02.03, RF-02.04, RF-02.05, RF-02.06, RF-02.07, RF-02.08, RF-02.09, RF-02.10, RF-02.11 |
| US-03 Montar a equipe e definir o que cada um pode fazer | RF-03.01, RF-03.02, RF-03.03, RF-03.04, RF-03.05, RF-03.06, RF-03.07, RF-03.08, RF-03.09, RF-03.10, RF-02.05 |
| US-04 Cadastrar salas, equipamentos e procedimentos | RF-04.01, RF-04.02, RF-04.03, RF-04.04, RF-04.05, RF-04.06 |
| US-05 Configurar o funcionamento da clínica | RF-05.01, RF-05.02, RF-05.03, RF-05.04, RF-05.05 |
| US-06 Cadastrar e acompanhar pacientes | RF-06.01, RF-06.02, RF-06.03, RF-06.04, RF-06.05, RF-06.06, RF-06.07, RF-06.08, RF-06.09, RF-06.10 |
| US-07 Agendar sem conflito de recursos | RF-07.01, RF-07.02, RF-07.03, RF-07.04, RF-07.05, RF-07.06, RF-07.07, RF-07.08, RF-07.09, RF-07.10, RF-07.11, RF-03.07, RF-04.05 |
| US-08 Registrar o atendimento no prontuário | RF-08.01, RF-08.02, RF-08.03, RF-08.04, RF-08.05, RF-08.06, RF-08.07, RF-08.08 |
| US-09 Atender os direitos do titular | RF-09.01, RF-09.02, RF-09.03, RF-09.04, RF-09.05, RF-09.06 |
| US-10 Calcular comissões e acompanhar o faturamento | RF-10.01, RF-10.02, RF-10.03, RF-10.04, RF-10.05, RF-10.06, RF-10.07, RF-05.05 |
| US-11 Agendar pelo portal do cliente | RF-11.01, RF-11.02, RF-11.03, RF-11.04, RF-11.05, RF-11.06 |
| US-12 Acompanhar o dia da clínica no painel | RF-12.01, RF-12.02, RF-12.03, RF-12.04 |
| US-13 Receber recomendação de procedimentos | RF-13.01, RF-13.02, RF-13.03, RF-13.04, RF-13.05, RF-13.06 |
| US-14 Receber e-mails confiáveis do sistema | RF-14.01, RF-14.02, RF-14.03, RF-14.04, RF-14.05, RF-14.06 |
| US-15 Assinar um plano e manter a clínica em dia | RF-15.01, RF-15.02, RF-15.03, RF-15.04, RF-15.05, RF-15.06, RF-15.07, RF-15.08, RF-15.09, RF-15.10, RF-15.11, RF-15.12, RF-15.13, RF-01.09, RF-02.10, RF-09.04 |

Leitura inversa, do RF para a história: o prefixo do RF indica o módulo, e o módulo `MM` corresponde à
`US-MM`. As exceções, RF exercitados também por outra história, são RF-02.05 (US-03), RF-03.07 e
RF-04.05 (US-07), RF-05.05 (US-10), RF-14.01 (US-01) e RF-01.09, RF-02.10 e RF-09.04 (US-15).

## Referências

- Arquitetura do backend: [`docs/arquitetura/`](../arquitetura/README.md)
- Serviço de análise preditiva: [`luxclin-ml-service`](https://github.com/GabrielKaring/luxclin-ml-service), com as decisões em `docs/adr/` e os padrões em `docs/arquitetura/`
- Especificação da API (OpenAPI): [`docs/api/openapi.yaml`](../api/openapi.yaml)
- Guia de deploy: [`docs/deploy.md`](../deploy.md)
- IEEE Std 830-1998, *Recommended Practice for Software Requirements Specifications*
- ISO/IEC/IEEE 29148:2018, *Systems and software engineering — Life cycle processes — Requirements engineering*
