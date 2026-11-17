# Metodologia de desenvolvimento

Este documento descreve como o Luxclin é desenvolvido: o caminho de uma tarefa do card até a produção, quem decide cada passo e o que fica registrado no histórico. Vale para os três repositórios do projeto (backend, frontend e machine learning); os exemplos são deste.

O trabalho é feito com o Claude Code, assistente de programação da Anthropic, conduzido por um plugin próprio que define os agentes, a sequência e as travas: o `luxclin-workflow-plugin`, repositório privado do autor, hoje na versão 2.10.0. A primeira versão do plugin é de 21/09/2026; antes dela, uma versão do mesmo ritual vivia copiada em cada repositório. A declaração de autoria e do uso do assistente está em [AUTORIA.md](../AUTORIA.md).

O princípio do processo é que nenhum papel faz o trabalho do outro: quem escreve o código não escreve o teste, quem revisa não corrige e quem implementa não commita. Parte disso é garantida por ferramenta: o revisor não tem as ferramentas de edição de arquivo, e um hook nega a edição (`Edit` e `Write`) fora do papel de cada agente. O que essas travas não cobrem, como um comando de shell que escreve arquivo, fica na instrução de cada agente e é pego pela impressão digital do conteúdo: qualquer escrita depois de um gate deixa o gate desatualizado.

## O caminho de uma tarefa

### 1. Card no Jira com critérios de aceite

Toda tarefa começa num card do Jira, escrito e aprovado pelo humano, com contexto, escopo, o que fica de fora e os critérios de aceite. O critério de aceite é o contrato da tarefa: é contra ele que a entrega é validada no fim. Em regra, uma branch corresponde a um card, com a chave no nome; as exceções são a sincronização da `main` com a `develop` e os hotfixes.

### 2. Intake

Antes de qualquer código, a sessão principal do assistente lê o card, confere o estado do git (a branch sai da `develop` atualizada), carrega o contexto do módulo, reafirma o entendimento em poucas linhas e faz as perguntas que mudam o plano: escopo que cresce, decisão que contradiz outra, risco de integração, qualquer coisa que toque isolamento entre clínicas, autorização ou dado pessoal. Divergência entre o pedido e o card é apontada nesse momento.

### 3. Plano aprovado pelo humano

O plano é montado no plan mode do Claude Code, que não deixa editar arquivo. Ele traz o objetivo, o escopo, o contexto verificado, os riscos e a lista de **checkpoints**: cada checkpoint é um comportamento observável, cortado por comportamento e não por camada, com o que entrega e o que fica de fora.

O humano aprova o plano e a lista de checkpoints juntos. Plano aprovado não inicia a implementação: ela começa com o pedido explícito do humano.

**O fluxo express.** Quando a base já tem os padrões de que a tarefa precisa, o plano traz uma tabela de comportamentos no lugar da lista de checkpoints, e a tarefa inteira roda num checkpoint só, com uma rodada de gates sobre a branch inteira. O express é recusado com mais de 8 comportamentos, com refatoração ampla misturada a comportamento novo ou com mudança em mais de um repositório. A **criticidade** declarada no plano (`baixa`, `media`, `alta` ou `critica`), com um piso medido no próprio diff, calibra o rigor do review e do QA.

### 4. Implementação

Para cada checkpoint, a sessão principal despacha um agente implementador novo, com o recorte daquele checkpoint. Ele escreve só código de produção, sonda o sistema real antes de escrever e devolve um relatório curto. Quando o plano não bate com o código, ele para e devolve a pergunta, que vai ao humano.

### 5. Gates de review e QA

Terminado o código do checkpoint, dois agentes rodam ao mesmo tempo:

- **review:** lê uma cópia congelada do diff e confere bugs, desvio de escopo, arquitetura e convenções do repositório. Não tem as ferramentas de edição de arquivo;
- **QA:** escreve os testes a partir dos critérios de aceite e do plano (nunca a partir do código), roda e, quando o comportamento é regra crítica, altera a produção de propósito para ver o teste falhar e desfaz.

Qualquer reprovação volta ao mesmo implementador com os dois relatórios, e os gates rodam de novo. Cada aprovação guarda a impressão digital do conteúdo que aprovou: uma edição depois dela, de quem for, deixa o gate desatualizado. A tarefa só pode ser declarada pronta com os dois gates verdes e atuais; um hook do Claude Code bloqueia a declaração de pronto sem isso.

Ao fim de cada checkpoint, um relatório lista os requisitos atendidos, onde o assistente errou durante o checkpoint (inclusive o que já foi corrigido) e o diff dividido em três faixas de atenção: o que ler linha a linha, o que amostrar e o que é gerado.

### 6. Commit humano

O assistente não roda git de escrita, nem `git add`. Ele entrega um resumo do checkpoint e uma mensagem de commit sugerida; o humano revisa o diff e commita. Sem TDD, cada checkpoint vira um commit, com código e testes. A correção que sai da rodada final de review também vira um commit próprio. As mensagens de commit não levam marca do assistente.

No fim da tarefa, uma rodada final de review lê o diff inteiro da branch, e a conclusão confere cada critério de aceite contra o código.

### 7. Pull request com CI e SonarCloud

O humano faz o push e decide quando abrir o PR para a `develop`; o assistente abre o PR e redige a descrição quando ele pede, e o merge é sempre do humano. No PR, o CI ([.github/workflows/ci.yml](../.github/workflows/ci.yml)) roda:

- `Lint (Pint)`: estilo do código, alerta de segurança high ou critical nas dependências de produção e a spec da API, que não pode estar atrasada em relação ao código;
- `Tests: shard 1/1` e `Tests + Coverage`: a suíte inteira com cobertura e os pisos de 80% no projeto e 90% nos recortes de agendamento e financeiro;
- `SonarCloud Analysis`: análise estática e cobertura no SonarCloud, só no PR para a `main` que não venha da `develop` (hotfix); o PR para a `develop` e, desde 17/11/2026, o PR de release (`develop` → `main`) não rodam o Sonar, pelo limite de 50 mil linhas da organização no plano gratuito do SonarCloud.

PR que só muda Markdown não dispara o CI (`paths-ignore: ['**/*.md']` no `ci.yml`). A proteção da `main` exige `Lint (Pint)`, `Tests + Coverage` e `SonarCloud Analysis`; a da `develop` exige só `Lint (Pint)` e `Tests + Coverage` desde 16/11/2026. No PR de release o `SonarCloud Analysis` reporta pulado, o que conta como aprovado no check obrigatório da `main`. Detalhe em [arquitetura/17-ci-testes.md](arquitetura/17-ci-testes.md).

### 8. Release da develop para a main

A publicação é um PR da `develop` para a `main`, também mergeado pelo humano. O merge na `main` roda o CI de novo e, com ele verde, o [.github/workflows/deploy.yml](../.github/workflows/deploy.yml) constrói a imagem e publica na VPS, com rollback automático se a aplicação não responder. Detalhe em [deploy.md](deploy.md), seção 14.

## Papéis

| Papel | O que decide ou faz | O que não pode |
|---|---|---|
| **Planner** (sessão principal do assistente) | o intake, o plano e o corte em checkpoints; despacha os outros agentes, consolida os vereditos e sugere a mensagem de commit; abre o PR e redige a descrição quando o autor pede | editar código ou teste (o hook nega `Edit` e `Write` fora do estado da tarefa; o resto é instrução, conferida pela impressão digital); rodar git de escrita; começar sem plano aprovado |
| **Implementador** (`luxclin-implementer`) | o código de produção de um checkpoint e a correção dos achados dele | escrever teste (o hook nega `Edit` e `Write`); rodar git; gravar o estado dos gates; puxar trabalho de outro checkpoint; com TDD, escrever produção antes do commit dos testes (o hook nega) |
| **Reviewer** (`luxclin-code-reviewer`) | o veredito sobre o diff, gravado junto da impressão digital do que leu | editar qualquer arquivo (o agente não tem as ferramentas de edição; o resto é instrução, conferida pela impressão digital do gate) |
| **QA** (`luxclin-qa-tester`) | os testes do checkpoint, a execução e o veredito; com TDD, os testes antes do código | escrever código de produção (conferido pela impressão digital; com TDD, na fase dos testes, o hook nega) |
| **Investigador** (`luxclin-investigator`) | responde uma pergunta sobre um recorte do código, com arquivo e linha, para o plano ou uma investigação | editar, testar ou gravar estado; atuar dentro do loop de checkpoints |
| **Humano** (o autor) | escreve e aprova o card e os critérios; aprova o plano; decide produto, escopo e exceções; revisa o diff; faz todo commit e push, decide quando abrir o PR e faz o merge | não há trava sobre ele: ele responde por cada linha |

## Onde fica a decisão humana

- **Antes do código:** o card e os critérios de aceite são dele, e nenhum código é escrito antes de ele aprovar o plano e pedir o início.
- **Durante:** toda pergunta de produto, de contrato com outro repositório ou de segurança sem precedente no código para a implementação e volta a ele.
- **Depois de cada checkpoint:** ele revisa o diff, guiado pelo relatório de faixas, e só ele commita.
- **Na integração:** o push, a decisão de abrir o PR, o merge na `develop` e o release para a `main` são dele.

## TDD

O TDD é **ligável por repositório** desde 05/11/2026 (versão 2.10.0 do plugin). Ligado, cada checkpoint começa pelo QA escrevendo os testes antes do código e vendo-os falhar; o humano commita só os testes (commit `test`); o implementador só consegue escrever produção depois desse commit e leva os testes ao verde sem alterá-los; o humano commita o código num segundo commit. A ordem dos commits é conferida pelas travas do plugin.

Desligado, o QA escreve os testes nos gates, depois do código, sempre a partir dos critérios e não do código, e o checkpoint vai num commit só.

Até a versão 2.10.0, o ritual só tinha o segundo modo: o QA escrevia os testes depois do código.

**Posição do projeto.** Em 09/11/2026, a professora aceitou o projeto como foi desenvolvido, fora do TDD estrito. A prática do projeto é o teste escrito a partir dos critérios de aceite, no mesmo ciclo da implementação, com review e QA por checkpoint e um commit por checkpoint. O TDD ligável do plugin existe, mas não é a prática adotada.

O PR #137, abaixo, é um exemplo pontual de teste antes do código no histórico. Ele mostra a prática, não a trava: o commit dos testes (13:15) é anterior à versão do plugin que passou a conferir essa ordem (13:24 do mesmo dia).

## Evidências

O que pode ser conferido no histórico do GitHub e no Jira:

| O quê | Onde | O que mostra |
|---|---|---|
| Card com critérios de aceite | [LUX-303](https://gabhenkar.atlassian.net/browse/LUX-303) no Jira | o card como ponto de partida: Contexto, Escopo, Fora do escopo, Decisões e 23 critérios de aceite |
| Teste antes do código | [`c3a040e`](https://github.com/GabrielKaring/luxclin-backend/commit/c3a040e6204a4d5a490b58e92b8c91e613fad5f0) e [`306a496`](https://github.com/GabrielKaring/luxclin-backend/commit/306a496d96e3b89a6ada1a9e6535d0fa3b4921e2) | em 05/11/2026, o commit `test(lux-148)` às 13:15, só com os dois arquivos de teste, e o `feat(lux-148)` às 13:32, com o código que os faz passar. A ordem foi seguida pelo processo, antes de o plugin passar a travá-la |
| PR com CI e SonarCloud | [PR #137](https://github.com/GabrielKaring/luxclin-backend/pull/137) | os commits acima e o `docs(lux-148)`, com `Lint (Pint)`, `Tests: shard 1/1`, `Tests + Coverage`, `SonarCloud Analysis` e `SonarCloud Code Analysis` verdes, mergeado na `develop` em 05/11/2026 |
| Um commit por checkpoint | [PR #134](https://github.com/GabrielKaring/luxclin-backend/pull/134) | a importação de pacientes por CSV (LUX-303) em cinco checkpoints, um commit cada, de `fa275bd` a `ccf75bf`, e a correção da rodada final de review em `c65efd7`, todos em 03/11/2026. A base dele é a `v2`, e o CI não roda em PR cuja base não é `main` nem `develop` |
| Release da develop para a main | [PR #128](https://github.com/GabrielKaring/luxclin-backend/pull/128) | o PR da `develop` para a `main` de 27/10/2026, que publicou pelo `deploy.yml` |

**O que não está no histórico.** Os vereditos do review e do QA, o plano aprovado e os relatórios de checkpoint ficam no estado local da tarefa (`.claude/state/`), fora do git, e não podem ser conferidos por quem só tem o repositório. O que o histórico mostra é a consequência deles: a separação dos commits (teste e código, um checkpoint por commit), os checks do CI em cada PR e a análise do SonarCloud em cada PR para a `main`, fora o de release (`develop` → `main`) desde 17/11/2026 (nos PRs para a `develop` até 16/11/2026 também). Os repositórios do backend e do plugin são privados; a conferência pelos links depende de acesso concedido pelo autor.
