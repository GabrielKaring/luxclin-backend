# 12. E-mail transacional e entregabilidade

O sistema não manda e-mail de campanha. Os e-mails são de quatro tipos:

- **por ação de alguém na API:** convites, senha, conta travada, troca de e-mail, cadastro público da
  clínica e do paciente, e o cancelamento da assinatura pedido pelo owner;
- **por evento do gateway ou do operador:** pagamento confirmado com o recibo em PDF, falha de
  cobrança, cancelamento pelo gateway, reembolso, contestação e plano menor aplicado, disparados pelo
  webhook, pela verificação do pagamento, pela reconciliação diária ou pelos comandos `billing:refund`
  e `billing:chargeback`. O que não sai fica pendente e a rotina tenta de novo;
- **por prazo, nas rotinas diárias:** a régua da cobrança (lembrete da tolerância, suspensão, aviso de
  bloqueio, bloqueio e fim do período da cancelada) e os avisos do teste gratuito (D-4, D-1, D0 e aviso
  de eliminação);
- **o alerta ao operador** ([documento 15](15-observabilidade.md)).

Os de cobrança e do teste estão nos documentos [19](19-assinatura-e-cobranca.md), seção "E-mails", e
[18](18-teste-gratuito-ciclo-de-vida.md). Todos são `ShouldQueue`, saem pelo Resend em
produção, e pelo Mailpit no ambiente local.

Este documento cobre três coisas que andam juntas: **como o e-mail se parece**, **o que impede o
sistema de insistir com uma caixa que não recebe mais** e **o que impede um ambiente de
desenvolvimento de falar com o provedor real**.

## A aparência: layout próprio, não o do framework

As views de e-mail do Laravel foram publicadas em `resources/views/vendor/mail` e reescritas com a
identidade do produto. O tema é declarado em `config/mail.php` (`markdown.theme = 'luxclin'`) e
vive em `resources/views/vendor/mail/html/themes/luxclin.css`.

Só permanecem publicados os arquivos que o projeto de fato altera. São sete blades — `html/layout`,
`html/header`, `html/message`, `html/button`, `html/eyebrow`, `text/message` e `text/eyebrow` — mais
o `html/themes/luxclin.css` acima. Todo o resto cai no pacote. Isso é deliberado: cópia idêntica ao
framework é fork congelado, deixa de receber correção no upgrade e não muda nada.

Há ainda um arquivo publicado fora de `vendor/mail`, em outro namespace:
`resources/views/vendor/notifications/email.blade.php`. É a view que o `MailMessage` do canal de
notificação renderiza, e é nela que os três elementos do `LuxMailMessage` (rótulo, resumo e caixa)
viram HTML. Quem reconciliar as views no próximo upgrade do framework precisa incluir essa também, e
não só os blades de `vendor/mail`.

Três elementos vêm da `App\Notifications\Messages\LuxMailMessage`, que estende o `MailMessage` e
grava em `viewData`:

| Método | O que faz | Onde aparece |
|---|---|---|
| `eyebrow()` | rótulo curto acima do título (`Senha`, `Convite de equipe`, `Alerta de segurança`) | só no HTML |
| `preheader()` | resumo de uma linha que o cliente de e-mail mostra ao lado do assunto | oculto no corpo |
| `highlight()` | caixa de destaque com primeiro parágrafo em negrito | HTML e texto puro |

**O rótulo não vai para o texto puro**, e isso é comportamento, não acaso: o componente tem duas
variantes, e `text/eyebrow.blade.php` é vazio de propósito. Sem isso, a palavra do rótulo apareceria
sozinha no topo do corpo em texto, que é conteúdo que ninguém escreveu. O teste que trava isso está
em `tests/Feature/Mail/MailLayoutTest.php`, nas duas pontas (presente no HTML, ausente no texto).

Duas chaves de `config('mail.brand')` variam por ambiente e por isso saem da configuração, não da
view. O endereço de suporte fica no **subcopy**, no convite a responder o e-mail; no rodapé fica só
a linha legal, e só quando preenchida. O nome da marca e o aviso de e-mail transacional estão na
própria view, porque não variam.

O e-mail enviado em nome de uma clínica (`LuxMailMessage::clinicFooter()`, hoje só o lembrete de
atendimento) troca o aviso de e-mail transacional pelo rodapé da clínica e **não** traz o convite a
escrever para o suporte: quem recebe é a paciente, e a dúvida dela é com a clínica. O subcopy só
aparece nele quando há botão. Ver o [documento 21](21-lembrete-e-confirmacao-por-email.md), "O rodapé".

### Texto digitado no corpo do e-mail

As linhas do corpo (`line()`) são Markdown. Um valor que alguém digitou e que entra nelas sem
tratamento vira link ou imagem no e-mail: um nome de clínica `[regularize aqui](https://...)` sai
como link clicável, com a marca do Luxclin em volta. Por isso todo valor digitado passa por
`App\Support\MailMarkdown::escape()` antes de entrar numa linha, que junta as quebras de linha e
escapa os caracteres de Markdown sem apagar nada: o texto aparece literal. A versão em texto puro não
passa pelo Markdown, então o layout de texto (`resources/views/vendor/mail/text/message.blade.php`)
desfaz o escape no corpo com `MailMarkdown::unescape()`: nas duas versões o texto sai como foi digitado,
sem as barras.

Hoje escapam: o nome da clínica em todas as notificações que o citam (as do teste e da assinatura
pelo `ClinicNoticeNotification::clinic()`, e convite de equipe, convite de onboarding, confirmação
do cadastro da clínica, aviso de eliminação do teste, confirmação do portal, acesso aprovado e
lembrete direto pelo `escape`); o nome de quem convidou, no convite; o e-mail pedido, no alerta de
troca de e-mail; a descrição e os valores do contexto, no alerta ao operador.

A caixa de destaque (`highlight()`) também é Markdown, porque a view a imprime dentro do corpo: hoje
ela só leva texto fixo e datas, e texto digitado que entrar nela passa pelo mesmo `escape`. Assunto e
resumo (`preheader()`) ficam fora do Markdown: o resumo sai pelo escape do Blade, no layout. Notificação
nova que leve texto digitado ao corpo segue a mesma regra; o teste que trava isso por notificação está
em `tests/Unit/Notifications/MailMarkdownInjectionTest.php`.

## A entregabilidade: por que insistir custa caro

Endereço digitado errado num convite vira devolução. Devolução acumulada queima a reputação do
domínio verificado no provedor, e a queda de reputação derruba junto os e-mails que **não** podem
falhar: redefinição de senha e aviso de conta travada. Ou seja, insistir com uma caixa morta não é
só desperdício, é risco para o caminho crítico de acesso.

A defesa tem quatro pontas.

### 1. O registro de endereço não entregável

A tabela `undeliverable_addresses` (migration `2026_09_06_000001`) guarda o endereço na forma
canônica, a classificação da devolução e até quando o bloqueio vale.

- `blocked_until` **nulo** é bloqueio sem prazo. É o tratamento da devolução permanente (caixa
  inexistente) e da reclamação de spam.
- `blocked_until` **no futuro** é bloqueio que expira. É o tratamento da devolução transitória
  (caixa cheia, autorresposta) e da indeterminada, com a janela em
  `mail.deliverability.transient_block_hours`, padrão de 72 horas.
- `blocked_until` **no passado** é histórico: o endereço volta a receber, e o registro fica.

A tabela é **global, sem `clinic_id`**, exceção consciente à regra de isolamento do projeto
(documento 2). Endereço que volta é fato do provedor de e-mail, não da clínica, e o mesmo endereço
pode aparecer em duas. Escopar por tenant faria a segunda clínica continuar despachando para uma
caixa que já se sabe morta.

**Escrita nesta tabela é privilégio, não dado operacional.** Uma linha aqui recusa convite para o
endereço e impede que a conta dele seja travada por tentativa em série (ver abaixo). É por isso que
o único produtor é o webhook, e o webhook autentica a origem por assinatura.

### 2. A guarda antes do despacho

`App\Services\Mail\DeliverabilityGuard` responde se um endereço ainda recebe. Quem pergunta é o
`User::notify()` e o `User::notifyNow()`, que apelidam o método do trait `Notifiable` e passam pela
guarda antes de delegar.

Os dois **devolvem `bool`**, e não `void` como no framework: `false` quer dizer que a guarda
descartou. Isso existe porque consultar a guarda antes de agir não basta — o webhook pode bloquear o
endereço entre a consulta e o despacho, e nessa janela o descarte silencioso deixaria estado gravado
sem o aviso que o justificava. O `Notifiable` não declara tipo de retorno, então o override é
válido; quem não se importa com a entrega ignora o valor, e cinco dos seis chamadores fazem isso.

A guarda fica **antes de enfileirar**, e não no envio, de propósito: `NotificationSending` só
dispara dentro do job, ou seja depois de a fila já ter pago o trabalho. O teste que prova isso conta
jobs (`Queue::fake()` sobre `SendQueuedNotifications`), não e-mails.

Nesse mesmo caminho, e **antes** desta consulta, roda a guarda de configuração da ponta 4. A ordem
importa: erro de operador vence estado do destinatário, e assim um ambiente mal configurado não
gasta consulta ao banco por um despacho que não poderia sair de jeito nenhum.

Três consequências que valem saber, porque mudam comportamento de outros módulos:

- **O convite de colaborador recusa** com `VALIDATION_ERROR` no campo `email`, antes de criar o
  usuário. Convite é ação de operador, e silêncio faria o admin acreditar que convidou alguém. O
  esqueci-minha-senha continua silencioso, por anti-enumeração.
- **A conta não trava** quando o endereço está bloqueado (`LoginLockService::lock`). O travamento
  depende de um aviso com link de recuperação, e não existe destravamento independente do e-mail:
  travar sem conseguir avisar deixaria a conta sem via de volta. A camada de espera por IP e por
  e-mail continua valendo.

  Essa guarda tem **duas pontas**. A consulta do topo é caminho rápido: evita a transação, as três
  escritas e o token de 64 caracteres que seriam descartados em seguida, e registra a classificação
  e o prazo do bloqueio. A segunda ponta trata a janela: quando o `notify()` devolve `false`, o
  travamento **já gravado é desfeito** — `login_locked_at` volta a nulo e o convite recém-emitido é
  descartado, porque link que ninguém recebeu não deve continuar de pé. Os dois ramos logam
  mensagens distintas, o que permite medir em produção se a janela acontece de verdade.
- **O reenvio do convite de onboarding recusa antes de emitir**
  (`ClinicOnboardingService::resendInvitation`). A emissão descarta o convite pendente para pôr
  outro no lugar; descartar e não entregar tiraria do owner o link válido que ele ainda tinha, sem
  dar nada em troca. A recusa entra como mais um retorno silencioso, indistinguível dos que já
  existiam na resposta, pela mesma anti-enumeração.

  Há uma **assimetria deliberada** aqui: o `clinic:provision --resend`, que passa pelo
  `ClinicProvisioningService`, reemite mesmo com o endereço bloqueado, porque devolve o link no DTO
  e o comando o imprime — a entrega acontece fora do e-mail. É por isso que a guarda mora nos
  chamadores e não no `OnboardingInvitationIssuer`, cujo desenho é justamente deixar cada chamador
  decidir se a emissão pode acontecer. Existe teste travando essa diferença nos dois lados.

Alcance da guarda: ela cobre `notify()` e `notifyNow()` do `User`, que são os caminhos que o projeto
usa. Despacho pela fachada `Notification::send()` ou por rota anônima **não** passa por ela. Não há
chamador desses hoje; fechar exigiria decorar o dispatcher do framework, que é decisão de
arquitetura própria.

Dentro desses dois caminhos, duas notificações passam de propósito sem consulta ao registro:

- **notificação sem `mail` no `via()`** segue direto, porque caixa devolvida não diz nada sobre o
  canal de banco ou de broadcast, e descartar a notificação inteira perderia o registro que ainda
  seria entregue;
- **rota de e-mail que não é string** também segue, porque o framework aceita a forma
  `[endereço => nome]` e o `User` não sobrescreve o roteamento — o fallback sempre devolve string, e
  a alternativa seria adivinhar o endereço dentro de uma forma que este projeto não produz.

Sobra uma **janela residual**, e ela é conhecida: só o `LoginLockService` consome o retorno do
`notify()`. Os outros dois pontos que consultam a guarda antes de agir seguem no padrão que esse
retorno existe para superar, cada um por um motivo diferente. O `UserService::create` despacha ele
mesmo e **descarta** o `bool`. O `ClinicOnboardingService::resendInvitation` nunca o recebe: quem
despacha é o `OnboardingInvitationIssuer`, e o que ele devolve é a URL do convite. O Issuer, por sua
vez, não consulta a guarda — ele só emite, e é isso que permite aos dois chamadores dele decidirem
diferente. A janela exige o webhook bloquear o endereço exatamente entre a consulta e o despacho,
dentro da mesma requisição, mas as duas consequências não são simétricas:

- **No reenvio de onboarding** o pendente é descartado e o link novo não é entregue. Tem saída: o
  `clinic:provision --resend` reemite e imprime o link, e funciona justamente **porque** esse caminho
  não consulta a guarda.
- **No convite de colaborador** o usuário fica criado sem aviso entregue, e aí **não há saída pelo
  produto**. Um `POST /users` novo morre antes da guarda, em `UserService::create`, com "E-mail já
  está em uso."; não existe rota de reenvio de convite de colaborador; e o esqueci-minha-senha é
  silencioso e também barrado pela guarda. Hoje a saída é manual: apagar a linha de
  `undeliverable_addresses` no banco, que é o mesmo buraco do desbloqueio que ainda não existe.

Fechar as duas pontas pede o desfazimento simétrico ao do travamento, com o cuidado de não desfazer
no caminho por CNPJ, onde a emissão para endereço bloqueado é desejada.

### 3. A recusa antes de existir devolução

`App\Rules\DeliverableEmailDomain` recusa, no ponto de entrada, endereço cujo domínio é reservado
por RFC ou não publica servidor de e-mail. É a metade que falta às duas anteriores: elas só
aprendem **com** a devolução, e devolução acumulada é justamente o que queima a reputação. Aqui o
erro de digitação morre no formulário, com o operador ainda olhando para o campo.

A recusa tem duas camadas, e a ordem entre elas é economia: **domínio reservado morre antes da
consulta de DNS**. As RFC 2606 e 6761 reservam `test`, `example`, `invalid`, `local` e `localhost`
na raiz, mais `example.com`, `example.net` e `example.org` no segundo nível, e nenhum deles existe
no DNS, então consultar MX seria pagar rede para confirmar o que a RFC já garante.
`App\Support\Email::isReservedDomain()` compara o **último label**, e não o pedaço final da
string, para que `mytest.io` não vire falso positivo, e cobre subdomínio por sufixo. O caminho de
recusa por domínio reservado é o único que não toca o resolvedor, e existe teste com um duplo que
estoura se for chamado, justamente para travar isso.

Endereço em domínio reservado é o que o incidente de 17/09/2026 produziu: um teste manual despachou
para `.test` pela API real do provedor, a devolução foi permanente, e a reputação do domínio
verificado pagou a conta.

As três não são redundantes. Domínio válido com caixa inexistente passa pela Rule e só se revela na
devolução; endereço já devolvido nunca chega a ser despachado de novo.

A recusa está em quatro pontos de entrada, que são os lugares onde alguém digita endereço que vai
receber despacho. Três deles usam a Rule: `CreateUserRequest`, `PortalRegisterRequest` e
`ResendInvitationRequest`. O quarto é o `ClinicProvisioningService::provision`, que **não** usa a
Rule: ele repete a checagem por conta própria, na mesma ordem (reservado antes de MX), e recusa com
exceção de domínio em vez de 422, porque comando não tem resposta HTTP. A repetição é deliberada:
ali a validação acontece fora de requisição e precisa recusar antes de abrir a transação que cria
clínica e owner. **O reenvio por CNPJ não tem a guarda**: ali o endereço vem do banco, não do
teclado, e a reemissão é desejada, porque o comando devolve o link fora do e-mail.

Recusar na rota pública de registro tem um custo que não é óbvio: passa a existir consulta de DNS
com domínio escolhido por quem chama, e o `dns_get_record` do PHP **não aceita prazo** — só vale o do
`/etc/resolv.conf`. São dois freios, para dois abusos diferentes, e nenhum dos dois substitui o
outro:

- **O cache fecha a repetição.** Todo resultado é cacheado, inclusive a falha de consulta. Sem
  cachear a falha, um domínio que responde SERVFAIL pagaria o prazo do resolvedor a cada requisição
  e prenderia worker de PHP-FPM. Os prazos diferem pelo custo do erro: uma hora para "tem MX", cinco
  minutos para "não tem" (é a resposta que pode virar boa, e quem publica MX depois de ser recusado
  precisa ser aceito logo), e um minuto para "não deu para consultar".
- **O teto por IP fecha a rajada de domínios distintos**, que o cache não alcança: domínio novo é
  chave nova e paga o prazo integral. É o `throttle:portal-register`, 30 por minuto e 60 por hora por
  IP (mais 3 por hora por endereço, que protege a caixa de quem recebe a confirmação), e
  ele existe pelo mesmo motivo que o do webhook — rota pública sem limite é canal de flood. Sem ele,
  uma sequência de domínios inventados prende um worker por requisição e ainda empurra pressão de
  memória no cache, porque cada domínio inventado grava uma chave. O piso do teto por minuto não é
  arbitrário: o harness de contrato do frontend roda treze casos desta rota em laço sequencial e não
  trata 429, então abaixar o número quebra o harness. O `POST /api/v1/auth/register-clinic` também
  roda a `DeliverableEmailDomain` em rota pública, e o freio dele é o `throttle:clinic-registration`,
  5 por minuto e 20 por hora por IP.

O `bail` na regra do campo é parte da mesma defesa: sem ele o Laravel roda todas as regras do
atributo, e `foo@bar` — que a regra `email` já reprovou — chegaria ao DNS com domínio `bar`.

O resolvedor devolve **três estados**, e a diferença entre os dois últimos é o ponto: `true` tem MX,
`false` respondeu que não tem, `null` a consulta não concluiu. Um booleano forçaria "não sei" a
virar "não tem", e aí instabilidade de rede alheia derrubaria o convite de quem digitou certo. A
decisão deste projeto é **aceitar no `null`**, com registro em log: o custo de aceitar é uma
devolução, que as outras duas pontas já sabem tratar.

Dois detalhes de DNS que o código trata e que não são óbvios:

- **MX nulo (RFC 7505).** Domínio pode publicar um registro cujo alvo é a raiz (`.`) exatamente para
  declarar que não recebe e-mail — o `example.com` faz isso. Contar registros sem olhar o alvo leria
  essa declaração como o contrário do que ela diz, então o alvo vazio ou `.` é filtrado.
- **Não há fallback para A/AAAA.** Pela RFC 5321, domínio sem MX mas com registro A recebe e-mail
  por MX implícito, e esse caso é recusado aqui. É o que o critério de aceite pede, e é a origem
  provável do primeiro falso positivo em cliente de domínio pequeno.

A interface do resolvedor mora em `app/Services/Mail/Contracts/`, e é o primeiro contrato de
serviço do projeto fora de `app/Repositories/Contracts/`. A separação é proposital: aquela pasta é
contrato de repositório, e resolvedor de DNS não é repositório. O padrão para os próximos é
`app/Services/<Domínio>/Contracts/`.

Nenhum teste consulta DNS de verdade: o `TestCase` liga o `Tests\Support\FakeMxResolver` por
padrão, aceitando todo domínio, e quem exercita a recusa declara o domínio.

### 4. A guarda de configuração do ambiente

As três pontas acima cuidam do **destinatário**. Esta cuida de quem **operou o ambiente**, e nasceu
do mesmo incidente: o convite que saiu pela API real do provedor levava
`http://localhost:3000/set-password?token=...`, porque `APP_FRONTEND_URL` não estava definida e o
default de `config/app.php` serve ao desenvolvimento. Nada no sistema impedia isso.

`App\Services\Mail\MailConfigurationGuard` recusa o despacho quando o mailer configurado entrega
de verdade e a URL do frontend não chega a ninguém. Ela roda em `User::notify()` e
`User::notifyNow()`, depois de confirmar que `mail` está no `via()` da notificação e antes da
consulta de entregabilidade.

**Ela lança, e não devolve `false`.** A diferença com a ponta 2 é a natureza do problema: caixa
morta é fato do mundo, e derrubar a operação que originou o e-mail por causa dela seria desproporcional;
variável de ambiente faltando é erro de quem subiu o ambiente, e descarte silencioso faria o convite
sumir sem ninguém notar. Em rota de API a exceção sai como 500 com `MAIL_CONFIGURATION_ERROR`, e o
motivo nomeia o mailer e o valor atual da variável. Também fica no log, com `mailer` e
`frontend_url` como contexto, porque o `LoginLockService` engole `Throwable` para não travar conta
sem conseguir avisar, e ali o log é o único rastro.

**Ela não aborta o boot**, que era a alternativa considerada. A aplicação sobe, serve requisição e
atende quem já tem sessão; só o despacho de e-mail para. Derrubar a aplicação inteira por uma
variável de e-mail faltando troca um problema por outro maior.

A classificação é **fail-closed** em cada uma das decisões:

- **Quem não entrega é lista fechada**: os transportes `log` e `array`. Qualquer outro, inclusive
  transporte de pacote de terceiro que o projeto ainda não usa, conta como entrega real. O contrário
  deixaria a guarda silenciosamente inerte no dia em que alguém trocasse o provedor.
- **O que isenta o SMTP é o host, não o transporte**: o Mailpit do Sail usa o mesmo transporte de um
  SMTP de provedor. Isento é o host local (`mailpit`, `mailhog`, `host.docker.internal`, `0.0.0.0`,
  `::1`, qualquer coisa em `127.`) ou reservado por RFC, e o host sai da chave `url` do mailer quando
  ela existe, porque o `MailManager` sobrepõe host e transporte a partir dela antes de construir o
  transporte. Ler o `host` cru isentaria um SMTP de provedor configurado por URL única num ambiente
  que herdou o `MAIL_HOST=mailpit` do exemplo.
- **URL inalcançável inclui mais que `localhost`**: vazia, relativa (`/app`), ilegível para o
  `parse_url`, host local, e host em domínio reservado pelo mesmo `Email::isReservedDomain()` da
  ponta 3. Frontend em `https://app.luxclin.test` é tão inalcançável quanto `localhost`.

Fica de fora, conscientemente, o IP privado de rede local (`192.168.x.x`, `10.x.x.x`): quem aponta o
frontend para o IP da própria LAN sabe o que está fazendo, e recusar isso atrapalharia teste em
dispositivo na mesma rede.

## O smoke que não toca o provedor real

O incidente não foi falha de código, foi um teste manual batendo na API real do provedor. O
procedimento existe para que o próximo não repita:

1. **Em desenvolvimento, o e-mail morre no Mailpit.** É o que o `.env.example` já traz
   (`MAIL_MAILER=smtp`, `MAIL_HOST=mailpit`), e a inspeção é na porta do dashboard do Mailpit,
   `http://localhost:8025` por padrão, ou a que estiver em `FORWARD_MAILPIT_DASHBOARD_PORT`. Chave
   real do provedor vive só em produção, em secret, e nunca no `.env` da máquina.
2. **Confira o `.env` da máquina antes do smoke**, e não o `.env.example`. O que produziu o
   incidente foi justamente um `.env` local com `MAIL_MAILER=resend` e chave real: o exemplo estava
   certo e o arquivo de verdade, que é o que vale, não estava. `MAIL_MAILER` e `RESEND_API_KEY` são
   as duas linhas a olhar.
3. **Se o smoke precisar tocar a API real**, use os endereços de sandbox do provedor
   (`delivered@resend.dev` e `bounced@resend.dev`), que exercitam entrega e devolução sem contar na
   reputação do domínio verificado. `bounced@resend.dev` é a forma certa de exercitar o webhook de
   devolução de ponta a ponta. Nesse cenário a `APP_FRONTEND_URL` precisa estar pública antes, ou a
   ponta 4 recusa o despacho e o smoke não sai do lugar (ver o passo 5).
4. **Nunca use endereço em domínio reservado** para isso. A ponta 3 já recusa no ponto de entrada,
   mas o que faz esse endereço parecer atraente num teste, o fato de não existir, é exatamente o que
   o transforma em devolução permanente.
5. **Antes de apontar qualquer ambiente para um mailer real, confira `APP_FRONTEND_URL`.** A ponta 4
   recusa o despacho se ela estiver errada, então o sintoma passou a ser e-mail nenhum saindo, com
   `MAIL_CONFIGURATION_ERROR` no log, em vez de link quebrado chegando a quem foi convidado.

O `worker` do Sail é de longa duração e lê o `.env` do repositório: mudança nessas variáveis só vale
para ele depois de reiniciar o container.

## O webhook do provedor

`POST /api/webhooks/resend`, pública e **fora do `/v1`**: o `/v1` versiona o contrato com o cliente
da API, e a versão deste payload quem dita é o provedor. Tem teto próprio (`throttle:mail-webhook`,
60 por minuto por IP), porque rota pública sem limite é canal de flood.

**A autenticação é a assinatura**, no esquema Svix: resumo HMAC-SHA256 sobre
`{svix-id}.{svix-timestamp}.{corpo bruto}`, chave vinda de `services.resend.webhook_secret` (com o
prefixo `whsec_` conferido), comparação em tempo constante e janela de tolerância de 300 segundos
contra repetição. A verificação usa o **corpo bruto**: reserializar o JSON muda bytes e invalida a
assinatura, então os dados lidos depois saem do `json_decode` dos mesmos bytes verificados.

Recusa devolve 401 com `INVALID_SIGNATURE` e registra o motivo, distinguindo casos que têm a mesma
resposta HTTP e significados opostos. Segredo ausente e segredo malformado são erro de operação
(nível `error`); assinatura que não confere é sinal de segurança (nível `warning`). Malformado é
mais que a falta do prefixo: cobre também o segredo cujo corpo não decodifica em base64, ou
decodifica vazio, porque nesses casos a chave usada no HMAC não seria a que o provedor entregou e a
recusa pareceria assinatura errada.

### Duas regras que não são óbvias no código

**Precedência.** Bloqueio sem prazo nunca é rebaixado por evento com prazo, e prazo só é estendido,
nunca encurtado. Sem isso, uma devolução por caixa cheia apagaria o bloqueio de quem reclamou de
spam, e o endereço voltaria a receber depois do prazo. A decisão é serializada por endereço, com
`SELECT ... FOR UPDATE` dentro de transação (documento 6), porque dois eventos em rajada para o
mesmo endereço não são deduplicados pela marca de idempotência, que é por evento.

**Idempotência com marca reivindicada antes do efeito e devolvida na falha.** O provedor reentrega o evento que não
recebeu 200. A marca do `svix-id` é reivindicada antes de gravar e **devolvida** quando a gravação
falha: sem isso, uma falha de banco transformaria o evento em "já visto" sem nunca ter bloqueado
nada, e a reentrega seria descartada como duplicata.

### O que degrada em vez de recusar

Evento de tipo não tratado responde 200 e é ignorado. Destinatário que não dá para ler também
responde 200, com a forma registrada no log (`type`, `length` e uma amostra). O motivo é o mesmo nos
dois: 4xx em evento legítimo faz o provedor reentregar em laço, e o laço não conserta a forma do
payload. Recusa por 422 fica só para corpo que não pode ser um evento, ou seja sem `type`.

O campo `data.to` é lido em quatro formas, porque a forma é imposta de fora: lista, string única,
`Nome <endereço>`, e vários endereços numa string só, separados por vírgula ou combinados com nome.

## Pendências conhecidas

- **Não existe caminho de desbloqueio.** Um bloqueio permanente hoje é definitivo: não há tela nem
  comando artisan para desfazer. Enquanto isso não existir, um endereço marcado por engano fica sem
  saída.
- **A classificação da devolução ainda não foi confirmada contra payload real.** O caminho
  `data.bounce.type` vem da documentação do provedor; campo ausente ou desconhecido cai em
  indeterminado, que bloqueia com prazo em vez de para sempre, então a suposição errada degrada em
  vez de quebrar.
- **A guarda de configuração cobre o link, não o remetente.** Ela recusa quando a URL do frontend
  não chega a ninguém, mas não confere se o `MAIL_FROM_ADDRESS` está no domínio verificado do
  provedor: quem recusa esse caso é o próprio provedor, no momento do envio.
