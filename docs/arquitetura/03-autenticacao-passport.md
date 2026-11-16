# 3. Autenticação: Passport OAuth2 via proxy PSR-7

## O problema

O frontend precisa de login com e-mail/senha retornando um token de API. O Laravel Passport
implementa OAuth2, e o fluxo adequado para "primeira parte" (nosso próprio frontend) é o
**Password Grant**: troca credenciais do usuário por `access_token` + `refresh_token`.

O Password Grant, porém, exige `client_id` e `client_secret` na requisição ao endpoint
`/oauth/token`. Expor esses valores ao navegador seria entregar a chave do cofre: qualquer um
poderia forjar requisições de token.

## A decisão: o backend é o "proxy" do OAuth

O frontend chama `POST /api/v1/auth/login` só com e-mail e senha. Quem completa a requisição
OAuth é o `AuthService` (`app/Services/Auth/AuthService.php`), injetando as credenciais do client
que ficam **apenas no servidor** (`PASSPORT_PROXY_CLIENT_ID` / `PASSPORT_PROXY_CLIENT_SECRET`,
lidas via `config('services.passport.proxy_client_id')` — nunca `env()` fora de `config/`):

```php
public function login(string $email, string $password): array
{
    $psrRequest = (new Psr7Request('POST', '/oauth/token'))
        ->withParsedBody([
            'grant_type'    => 'password',
            'client_id'     => config('services.passport.proxy_client_id'),
            'client_secret' => config('services.passport.proxy_client_secret'),
            'username'      => $email,
            'password'      => $password,
            'scope'         => '*',
        ]);

    $response = app(AccessTokenController::class)->issueToken($psrRequest, new Psr7Response);
    // ...
}
```

## Por que PSR-7 direto, e não uma requisição HTTP interna?

A alternativa comum é o backend fazer `Http::post('http://localhost/oauth/token', ...)` para si
mesmo. Dentro do Docker/Sail isso quebra com frequência: o hostname que o container enxerga não é
o mesmo que o navegador usa, e a requisição interna abre uma segunda conexão HTTP à toa.

A solução do projeto chama o `AccessTokenController` do Passport **em memória**, montando uma
requisição PSR-7 (`GuzzleHttp\Psr7\ServerRequest`) e invocando `issueToken()` diretamente. Sem
rede, sem DNS, sem segundo ciclo de request — e o mesmo código do Passport processa o pedido.

### As rotas `oauth/*` do Passport não existem

O `AppServiceProvider::register()` chama `Passport::ignoreRoutes()`: o Passport não registra
`oauth/token`, `oauth/token/refresh`, `oauth/authorize` nem `oauth/device*`, e `POST /oauth/token`
responde `404 NOT_FOUND`. A troca de credencial por sessão passa só pela API versionada
(`/api/v1/auth/*`, `/api/v1/onboarding/session` e `/api/v1/portal/register/confirm`), com os tetos
de cada rota; o `issueToken()` em memória não depende de rota registrada. Com isso some também a
chave `middleware` de `config/passport.php`, que só valia para o grupo dessas rotas. No nginx de
produção, o listener interno 8080 também devolve `404` a qualquer caminho fora de `/api/v1/`,
`/api/internal/` e `/api/health` ([`../deploy.md`](../deploy.md), seção 14.5).

Pontos do fluxo no `AuthService`:

- `OAuthServerException` e status ≠ 200 são convertidos em erro padronizado de credenciais
  inválidas (nunca vaza o motivo específico — evita enumeração de usuários).
- `refresh(string $refreshToken)` repete o mesmo padrão com `grant_type=refresh_token`, mas **sem
  reenviar `scope`**: a rotação não preserva o `*` concedido no login, e pedi-lo de novo faria o
  grant comparar o `*` contra um token que já não tem o que conceder. Sem o parâmetro, o league
  herda os escopos do token anterior — que é o correto para uma renovação.
- A resposta agrega a expiração do refresh token para o frontend saber quando renovar.

## Grant próprio: `clinic_onboarding`

O owner de uma clínica recém-provisionada precisa de sessão **antes de ter senha** — ele chega pelo
link do convite, e a senha é justamente o primeiro passo do cadastro. O password grant não serve:
não há credencial a apresentar.

A troca é um grant próprio (`App\OAuth\Grants\ClinicOnboardingGrant`, sobre o `AbstractGrant` do
league), registrado em `AppServiceProvider::boot` por `extend(AuthorizationServer::class)`. O
convite é a credencial, e a sessão emitida é **indistinguível** da de um login: mesmo par de access
e refresh, mesma rotação, mesma expiração.

Duas alternativas foram descartadas. Personal access token não emite refresh token, e o owner cairia
no login ao expirar o access — já dentro do dashboard. Gravar uma senha temporária para passar pelo
password grant faria o serviço cunhar credencial internamente.

A confirmação do cadastro público passa pelo mesmo grant. O token do e-mail de cadastro não é um
convite; o `ClinicOnboardingService::openInvitation` o reconhece, cria a clínica com o owner, emite
um convite de onboarding **sem e-mail** e o troca aqui, na mesma transação. Por isso o grant continua
aceitando um único tipo de credencial, o convite: o token de cadastro nunca chega até ele
([documento 8](08-provisionamento-clinica.md), seção "Cadastro público", descreve a confirmação).

Pontos do grant:

- O `context` gravado na linha do convite entra na consulta, então convite emitido para outro fim
  não abre esta porta. A separação não depende de quem escreveu o endpoint.
- O consumo é atômico: `UPDATE ... WHERE token_hash = ? AND used_at IS NULL AND expires_at > now()`
  decidido pelo número de linhas alteradas. Duas aberturas simultâneas do mesmo link não produzem
  duas sessões.
- Conta desativada é recusada **antes** do consumo — recusar depois queimaria um convite que ela não
  chegou a usar. É a mesma checagem que o login faz em `validateForPassportPasswordGrant`; um
  caminho novo de sessão não pode ser a porta que a ignora.
- O cliente proxy precisa declarar o grant em `oauth_clients.grant_types`. O `PassportSeeder` cuida
  disso, e inclui a coluna nas atualizações do `upsert` — sem isso, ambiente com o cliente já criado
  nunca receberia um grant novo.

## Configuração de tempo de vida (AppServiceProvider::boot)

```php
Passport::enablePasswordGrant();
Passport::tokensExpireIn(now()->addHour());          // access token: 1 hora
Passport::refreshTokensExpireIn(now()->addDays(7));  // refresh token: 7 dias
```

Access token curto limita a janela de abuso de um token vazado; o refresh token mais longo
mantém a sessão do usuário sem re-login constante. O frontend (BFF proxy) guarda os tokens em
cookie de sessão criptografado — nunca em `localStorage`.

## Rotação do refresh token e renovação concorrente

O grant de refresh **revoga o token apresentado** e emite um par novo. A rotação é o que protege
contra roubo — um token vazado só serve até o dono legítimo renovar —, mas ela tem um efeito
colateral: duas renovações com o mesmo token não empatam. A segunda encontra um token já morto,
recebe `401`, e o frontend interpreta isso como sessão expirada e desloga alguém que estava
navegando normalmente.

O risco deixou de ser teórico quando a renovação a partir do servidor virou o caminho primário: ela
dispara em qualquer navegação de rota privada com access token vencido, e basta coincidir com um
refetch de query — troca de aba, foco de janela, segunda aba — para as duas saírem com o mesmo
token. Serializar no frontend não resolveria: duas abas em navegadores diferentes não compartilham
trava nenhuma.

### O bloco replica-ou-rotaciona

`AuthService::refresh` serializa a renovação **por token** com `Cache::lock` e, dentro do lock,
decide entre duas saídas:

1. **Par já emitido no cache** → devolve ele. Nada rotaciona, nada é revogado.
2. **Nada no cache** → rotaciona no Passport, registra a rotação, e guarda o par emitido
   (cifrado, TTL igual à janela) para quem chegar atrasado.

O lock é o que faz a corrida real funcionar. Sem ele, duas chamadas simultâneas dão miss no cache
juntas e ambas tentam rotacionar — a perdedora leva `401` antes de existir resposta para replicar.
A janela sozinha só cobriria chamadas sequenciais.

Os ids da sessão vivem **dentro** do refresh token, cifrados; `App\Support\RefreshTokenPayload` os
abre antes de chamar o grant. Sem isso não haveria como reconhecer duas renovações como sendo a
mesma: o grant só revela o id depois de já ter revogado o token, tarde demais para decidir.

### Reuso tardio é sinal de roubo

Reapresentar um token **depois** da janela é o sinal clássico de comprometimento: quem tem a cópia
legítima já seguiu com o par novo. Aí a cadeia inteira daquela sessão cai — e só ela, porque
derrubar as outras sessões do usuário contradiria a decisão de que sair num dispositivo não derruba
os demais. A resposta é `401 REFRESH_TOKEN_REUSED`.

O Passport não liga uma rotação à anterior, então a cadeia é rastreada em
`oauth_refresh_token_rotations` (`refresh_token_id → family_id → access_token_id`). A tabela também
responde a uma pergunta que as tabelas do Passport não respondem: se um refresh token revogado
morreu por **rotação** (roubo) ou por **logout** (sessão encerrada de propósito). Sem essa
distinção, todo logout viraria falso positivo de comprometimento.

As linhas sobrevivem de propósito à revogação dos tokens que descrevem — é justamente isso que
permite reconhecer o reuso. Elas são descartadas por **idade**, na renovação, usando como corte a
validade configurada do refresh token. Apagá-las no uso destruiria a detecção, e o descarte
nasceu na renovação porque o projeto ainda não tinha scheduler (ver "Por que não há scheduler").

Dentro da janela mas **sem o par guardado** (um `cache:clear` no meio, por exemplo) não há prova de
nada: a chamada é recusada com `INVALID_CREDENTIALS`, mas a sessão continua de pé.

O expurgo dos tokens vencidos, descrito adiante, descarta as linhas do Passport por outro corte, e a
diferença entre os dois tem consequência aqui: a linha de rotação morre em `rotated_at + 7d`,
enquanto a do refresh token só sai em `expires_at + 168h`, ou seja emissão + 14 dias. A prova da
cadeia some **antes** do token. Um token roubado muito antigo já não dispara `revokeFamily` — ele
apenas apanha do grant, por estar revogado.

### A janela

```php
'refresh_grace_seconds' => (int) env('AUTH_REFRESH_GRACE_SECONDS', 10),   // config/auth.php
```

O padrão de **10 segundos** cobre uma navegação coincidindo com um refetch de query sem manter um
token roubado utilizável por tempo relevante.

## Expurgo dos tokens vencidos

O Passport grava uma linha a cada login e outra a cada renovação, e nunca remove nenhuma. Com
access token de 1 hora e refresh de 7 dias, uma sessão ativa produz uma linha nova por hora em
`oauth_access_tokens` e outra em `oauth_refresh_tokens` — crescimento sem teto de tabelas que
ninguém consulta depois do vencimento.

```php
'oauth_purge' => [
    'retention_hours' => (int) env('AUTH_OAUTH_PURGE_RETENTION_HOURS', 168),
    'min_interval_minutes' => (int) env('AUTH_OAUTH_PURGE_MIN_INTERVAL_MINUTES', 60),
],
```

O padrão de **168 horas** acompanha a validade do refresh token: passada ela, nada mais no sistema
tem o que perguntar àquela linha. Baixar o valor não é só economia de disco — é encurtar essa
garantia.

### O corte é o vencimento, nunca a revogação

Esta é a decisão que mais importa aqui, e ela é contraintuitiva: o `passport:purge`, rodado sem
flag, apaga revogados **ou** vencidos — e o ramo da revogação quebraria a detecção de reuso descrita
acima.

A rotação revoga o token apresentado **antes** de a herança de família consultá-lo — a linha
revogada é lida um instante depois, para que a rotação nova saiba a que cadeia pertence. Um expurgo
que apagasse revogados com idade zero poderia remover essa linha exatamente nessa janela: a
herança devolveria nada, a rotação seguinte abriria uma família nova, e num roubo o `revokeFamily`
derrubaria só o rabo da cadeia em vez da sessão inteira.

Filtrar por vencimento fecha esse risco por construção. Um refresh token recém-revogado tem
`expires_at` até sete dias no futuro, então nunca é candidato. Todo token revogado acaba varrido do
mesmo jeito, só que depois de passar da validade natural mais a retenção — na prática, é o
subconjunto seguro do `passport:purge`, o `--expired --hours=N` sem o `--revoked`.

Some-se a isso que, das quatro tabelas varridas, **só `oauth_access_tokens` tem `timestamps()`**:
`oauth_refresh_tokens`, `oauth_auth_codes` e `oauth_device_codes` não têm `created_at`, então
"apagar revogado com mais de X horas" nem seria expressável nelas, por falta de coluna de idade. O
que as quatro têm é `expires_at`.

`oauth_device_codes` também é varrida. Nenhum client do projeto tem `device_code` em `grant_types`,
então na prática a tabela fica vazia — mas o grant **está ligado** no Passport, que o habilita por
padrão e que nada aqui desliga, ainda que as rotas `oauth/device*` não estejam registradas. Varrer a tabela desde
já custa uma linha e não depende de alguém lembrar disso no dia em que o grant for usado.

Linha com `expires_at` nulo nunca é candidata: ela não expira por definição.

### Por que não há scheduler

Quando o expurgo foi desenhado o projeto não rodava scheduler, e criar um parecia exigir container
novo no Compose e mudança nas instruções de deploy. Hoje o scheduler roda pelo cron do host
([documento 9](09-fila-e-worker.md), decisão 7), mas o expurgo não foi movido para ele e segue como
descrito aqui. O expurgo pega carona na renovação, ao lado do descarte das linhas de
`oauth_refresh_token_rotations` descrito na seção anterior. **As duas rodam sob a mesma trava e com
o mesmo teto de lotes** (LUX-194): a poda tinha nascido sem nenhum dos dois, rodando um
`delete ... where rotated_at < ?` sem limite em toda renovação. Enquanto o volume era pequeno isso
era inofensivo; num passivo acumulado seria um delete sem teto dentro do request de quem só queria
renovar a sessão, que é exatamente o modo de falha que o teto do expurgo existe para evitar.

Só a renovação limpa. `login()` e a troca do convite de onboarding não disparam nada, então uma
instância que só receba logins não faz faxina nenhuma.

O `min_interval_minutes` é a validade de uma trava de cache que é adquirida e **não** devolvida no
caminho feliz: quem a encontra tomada segue direto, então a renovação de ninguém espera pela
limpeza. Piso de um minuto, porque intervalo zero não faz o expurgo rodar sempre — sem validade
explícita a trava deixa de expirar (permanente na maioria dos drivers, um dia no `database`) e a
faxina para de vez.

**Na falha, a trava é trocada por uma curta** (`failure_backoff_minutes`, cinco minutos, e nunca
maior que o próprio intervalo). Manter
a longa faria um erro transitório de banco custar o intervalo inteiro — uma hora, no padrão — sem
faxina nenhuma, e o `catch` seria o lugar mais silencioso possível para isso acontecer. Soltar a
trava sem tomar outra teria o problema oposto: falha permanente passaria a registrar aviso em toda
renovação, inundando o log. O backoff curto fica no meio: a próxima renovação depois dele tenta de
novo, e uma falha que não passa gera um aviso a cada cinco minutos, não a cada request.

As duas rodam **depois** de a trava do refresh token ter sido solta e o par novo já estar guardado
na janela de graça, e é a posição que importa. Dentro dessa seção crítica, uma faxina demorada
estouraria o TTL da trava com o token antigo já revogado e a graça ainda vazia, e a renovação
concorrente leria isso como reuso e derrubaria a família inteira; uma faxina que **falhasse** ali
devolveria 500 com o token antigo já morto, a rotação já gravada e a graça vazia, e a retentativa do
usuário seria lida como reuso — a cadeia inteira cairia, com falso positivo de roubo no registro.
Por isso a falha das duas vira `Log::warning` em vez de subir: limpeza acessória não pode custar a
sessão de quem estava só renovando. Cada uma tem o **seu** `try`, e não um compartilhado: a poda é
o componente mais novo, e deixá-la interromper o expurgo faria as tabelas do Passport voltarem a
crescer sem limite por causa de um erro que só acontece na outra. Basta uma delas falhar para o
backoff entrar. O próprio backoff também é protegido — exceção vinda dele subiria no mesmo ponto
crítico e derrubaria a cadeia; falhando, a trava longa fica de pé e o efeito é o comportamento
anterior, de esperar o intervalo cheio.

O trabalho por execução é limitado a lotes de 500 linhas, com teto de 10 lotes por tabela — 20 mil
linhas no pior caso de uma execução, com as quatro tabelas cheias, mais 5 mil da poda das
rotações, que segue os mesmos números. O que passar do teto fica para a
primeira renovação **depois do intervalo**, não para a renovação seguinte, então o passivo drena em
horas ou em dias, conforme o tamanho, em vez de cair sobre uma única sessão.

### O sinal de faxina parada

As duas faxinas capturam a própria falha, então uma falha permanente — coluna renomeada, permissão
revogada, índice corrompido — só apareceria no log, e ninguém lê log de aviso todo dia. O
`/api/health` expõe o campo `oauth_cleanup`, com `consecutive_failures` e `failing_since`: o
contador sobe a cada janela que termina em falha, e some assim que uma faxina completa.

Ele é informativo e fica **fora** de `services`, pela mesma razão do campo `queue`: faxina parada
não é indisponibilidade, e a LUX-99 faz rollback quando o health check falha. Um deploy que
derrubasse por causa de limpeza acessória trocaria um problema que cresce em disco por um que
derruba o login.

O registro do sinal é acessório como as faxinas: ele roda pelo mesmo caminho protegido, então
falha de cache ali vira aviso e não interrompe a renovação. A leitura tem a mesma proteção pelo
motivo oposto: cache fora do ar não pode transformar um campo informativo em 500, que seria a
faxina derrubando o deploy pela porta dos fundos. Nesse caso o campo devolve
`consecutive_failures: null` — contagem **desconhecida**, que não é a mesma coisa que zero.

O contador é escrito com `add` mais `increment`, e não lendo para reescrever: o registro acontece
depois de o backoff ter soltado a trava, então duas janelas podem se sobrepor e um
read-modify-write perderia incremento justamente na falha permanente que o sinal existe para
detectar.

Duas consequências da forma escolhida, para quem for ler o campo em monitoramento. A retenção de
sete dias conta da **primeira** falha, e não da última, porque o `add` não estende validade: numa
falha que dura mais que isso, as duas chaves vencem juntas e a leitura seguinte mostra zero por
uma janela antes de recomeçar em um, com `failing_since` novo — o campo continua acusando a falha,
mas perde a antiguidade. E o sucesso apaga as duas chaves em duas operações, então existe um
instante em que a leitura pega `consecutive_failures: 0` com o `failing_since` ainda preenchido.
Nenhuma das duas é corrigível sem transação no cache, e nenhuma esconde falha: no pior caso o
sinal reaparece uma janela depois.

E, como o contador vive no cache, ele herda a ressalva da seção seguinte — com store que não
atravessa o processo, cada worker tem o seu.

### Duas coisas a conferir no ambiente

O intervalo mínimo é global **por store de cache**. Com `CACHE_STORE` compartilhado (`redis`,
`database`) a garantia vale para o deploy inteiro. Com store que não atravessa o processo (`octane`,
ou `array`, que é o dos testes) cada worker mantém a própria trava e a faxina roda com frequência
multiplicada pelo número de workers; com `file`, a trava é por host, e a multiplicação é pelo número
de máquinas.

A migration que cria o índice de `expires_at` usa `CREATE INDEX` comum, que bloqueia **escritas**
(lock `SHARE`) sem bloquear leituras: durante ela, toda escrita nessas tabelas espera — login,
renovação, logout —, enquanto requisição autenticada validando token continua passando. Como o
Laravel envolve a migration numa transação no Postgres, os quatro índices são construídos com os
quatro locks segurados até o commit. É
deliberado: `CONCURRENTLY` exigiria migration fora de transação e, falhando no meio, deixa um índice
inválido que um `IF NOT EXISTS` posterior pula em silêncio. Em base já inchada, rode a migration em
janela de baixo tráfego.

## Proteção da rota de login

Antes de existir token há a rota que o emite, e ela é o alvo óbvio de quem tenta senha em série.
São três camadas, da mais grossa para a mais fina, e cada uma existe porque a anterior não resolve:

1. **Teto bruto por volume** — o limiter `login` (`AppServiceProvider`), 60 requisições por minuto por
   origem e 30 por minuto contra o mesmo e-mail alvo. Roda antes de qualquer consulta ao banco ou
   comparação de hash, e estoura `429 TOO_MANY_REQUESTS` com `Retry-After`. Os dois baldes porque
   limitar só por origem deixaria endereços rotativos martelarem a mesma conta, e limitar só por
   e-mail faria uma clínica atrás de NAT gastar a cota coletivamente. A chave por e-mail some quando
   o corpo não traz `email` — hashear string vazia jogaria toda requisição malformada no mesmo balde,
   e enchê-lo barraria o login de contas sem relação nenhuma.

2. **Espera crescente por e-mail e IP** (`LoginThrottleService`) — a política de verdade. Conta os
   erros de um e-mail vindos do mesmo IP dentro de uma janela (`attempt_window_seconds`, 15 min); ao
   bater o limiar (`max_attempts`, 5) o contador é zerado e uma espera é aberta **para aquele IP**. O
   intervalo dobra **a cada espera aberta**, não a cada erro: começa em `initial_backoff_seconds`
   (60s) e vai até `max_backoff_seconds` (900s). Com os padrões, o 5º erro abre 60s, o 10º abre 120s,
   o 15º abre 240s e o 20º abre 480s — e o 20º erro cai por volta dos 420s de espera acumulada, dentro
   da janela de 900s. Enquanto a espera corre, a tentativa é recusada com `429` antes de ser contada,
   então errar durante a espera não acelera nada. E-mail inexistente e senha errada contam igual e
   respondem igual: distinguir os dois entregaria quais e-mails existem. Respondem também no mesmo
   tempo: `User::findForPassport` faz uma conferência de senha de fachada (`Hash::check` contra um
   hash descartável, gerado uma vez com o custo do bcrypt configurado e guardado no cache) quando o
   e-mail não tem conta, e `validateForPassportPasswordGrant` confere a senha antes do `is_active`,
   então a conta inativa paga a mesma conferência que a senha errada.

   A espera é do par e-mail e IP para que quem conhece um e-mail não faça o titular esperar errando a
   senha de propósito: o titular entra por outro IP. Contra o ataque espalhado por muitos IPs há um
   teto só por e-mail, bem mais alto: `email_max_attempts` (50, `AUTH_LOGIN_EMAIL_MAX_ATTEMPTS`) erros
   na mesma janela, somados entre todos os IPs, abrem a espera da conta em qualquer IP, com o mesmo
   intervalo dobrando. O IP é o da requisição (`request()->ip()`): o `X-Forwarded-For` mandado pelo
   BFF só vale quando vem de um proxy confiável (`TrustProxies`, `app.trusted_proxies`).

   Login bem-sucedido, nova senha e desbloqueio limpam tudo daquele e-mail, em todos os IPs. Como o
   cache não lista chaves, as chaves por IP levam uma geração do e-mail, e limpar troca a geração: as
   chaves antigas ficam órfãs e expiram sozinhas.

3. **Travamento da conta** (`LoginLockService`) — depois de `lock_after_attempts` (20) erros, grava
   `login_locked_at` e manda ao dono um link de contexto próprio (`InvitationContext::LOGIN_LOCK`)
   para definir nova senha. A partir daí o login responde `401 ACCOUNT_LOCKED` sem comparar hash, e
   só a nova senha destrava (`PasswordResetService`). O travamento é serializado por `Cache::lock`
   com dupla verificação em banco, para que requisições simultâneas não travem duas vezes; o aviso
   que não consegue sair desfaz o travamento inteiro, porque conta travada sem caminho de volta é
   porta sem chave.

`lock_enabled` nasce **desligado**. A camada 3 depende de e-mail efetivamente entregue — sem worker
de fila o aviso não sai e o travamento seria irreversível — e é abusável por desenho: quem conhece um
e-mail cadastrado consegue travar aquela conta de propósito. É trade-off consciente, ligado por
ambiente. As camadas 1 e 2 valem sempre.

A trilha no log de atividade (`LoginAuditLog`) registra três eventos: `login.failed` a cada erro
contado, `login.wait_opened` quando uma espera é aberta (com o `backoff_seconds`) e `login.locked` no
travamento. As recusas que acontecem **antes** da contagem não geram linha — o 429 do limiter da rota,
o 429 da espera vigente e o 401 da conta já travada — porque nelas nada de novo aconteceu além de
repetir o que a linha anterior já registrou. A gravação é best-effort: falha ao gravar loga warning e
não derruba o login, a espera nem o travamento.

A troca de senha autenticada (`POST /api/v1/auth/change-password`) confere a senha atual e por isso
também é alvo de tentativa em série com um token roubado: o limiter `password-change` a limita a 5
por minuto e 10 por hora por usuário, com `429 TOO_MANY_REQUESTS` e `Retry-After`, além do teto
`authenticated`.

## `email_verified_at` e a troca de e-mail

`email_verified_at` registra que o dono da conta **provou a posse do endereço** abrindo um link
mandado a ele: o convite (`SetPasswordService`), o cadastro da clínica (`ClinicOnboardingService`) ou
a redefinição de senha (`PasswordResetService`). Conta criada por convite nasce com o campo nulo, e é
isso que o `UserResource` expõe como `pending_activation`. O projeto não usa `MustVerifyEmail`: o
campo não barra rota nenhuma.

A troca de e-mail não toca nesse campo. O endereço novo fica em `users.pending_email` até a
confirmação, e o link de confirmação vai **só** para ele, então efetivar a troca já é a prova de
posse do endereço novo.

O fluxo tem três passos:

1. **Pedido** (`POST /api/v1/me/email-change`, autenticado, com a senha atual). O
   `EmailChangeService::request` trava a linha do usuário, descarta o link pendente anterior, grava
   um token `InvitationContext::EMAIL_CHANGE` e o `pending_email`. Depois do commit, manda o link ao
   endereço novo e um aviso ao antigo. A resposta é a mesma quando o endereço já é de outra conta:
   dizer o contrário revelaria quem tem conta.
2. **Reenvio** (`POST /api/v1/me/email-change/resend`, autenticado, sem corpo). O
   `EmailChangeService::resend` trava o usuário, troca o token pendente por um novo e, depois do
   commit, manda o link de novo ao endereço pendente. O link anterior deixa de valer e o endereço
   antigo não é avisado outra vez, porque já foi no pedido. Sem troca pendente, responde `409
   RESOURCE_CONFLICT`.
3. **Confirmação** (`POST /api/v1/auth/email-change/confirm`, pública, só com o token). O
   `EmailChangeService::confirm` trava o usuário antes de consumir o token, na mesma ordem do
   pedido e da redefinição de senha, para que os fluxos não se travem um ao outro. Conta inativa é
   recusada como link expirado, sem consumir o token. Em seguida troca `email` por `pending_email`,
   revoga **todas** as sessões e descarta os links pendentes que foram para o endereço antigo e que o
   `PasswordResetService` aceita: o de redefinição (`PASSWORD_RESET`) e o de conta travada
   (`LOGIN_LOCK`). A unicidade é decidida pelo unique de `users.email`, que vale também para conta excluída,
   numa transação aninhada (savepoint) para que o pendente ainda possa ser limpo.

Pedido e reenvio dividem o limiter `email-change`: 5 por minuto por IP e 3 por hora por usuário,
no mesmo balde. Os dois disparam e-mail para um endereço escolhido por quem pede, e o pedido ainda
confere a senha atual. Toda chamada conta, inclusive a recusada por `422` ou `409`. O estouro
responde `429 TOO_MANY_REQUESTS` com `Retry-After`.

Recusas da confirmação, todas `422`:

| code | quando |
|---|---|
| `EMAIL_CHANGE_LINK_EXPIRED` | token vencido, desconhecido, substituído por pedido mais novo, conta sem troca pendente ou conta inativa |
| `EMAIL_CHANGE_LINK_USED` | token já consumido, vencido ou não |
| `EMAIL_ADDRESS_TAKEN` | o endereço passou a ser de outra conta: o link é consumido, o `pending_email` é limpo e o e-mail atual continua |

A redefinição de senha derruba a troca pendente (descarta o token e limpa `pending_email`). O
aviso mandado ao endereço antigo orienta quem não pediu a troca a redefinir a senha, e o link já
enviado ao endereço novo não pode sobreviver a isso.

Das travas do login (seção anterior), só a espera e o contador de erros são chaveados pelo e-mail
(a espera de origem, pelo e-mail com o IP):
depois da troca, o que se acumulou no endereço antigo não acompanha o novo. O travamento é da conta
(`users.login_locked_at`) e continua depois da troca. Como a confirmação descarta o link de
desbloqueio, a saída de uma conta travada é o `/forgot-password` pelo endereço novo: a redefinição
limpa a trava.

## Como o token protege as rotas

As rotas autenticadas usam `auth:api` (guard do Passport). O middleware valida o Bearer token e
resolve `$request->user('api')` — que é exatamente o usuário que o `HasTenantScope` (documento 2)
e o `SetPermissionTeamId` (documento 4) consultam. Autenticação, tenancy e autorização se
encaixam nessa ordem.

### Conta desativada não tem sessão

O provider `users` usa o driver `active-eloquent` (`App\OAuth\ActiveUserProvider`, registrado no
`AppServiceProvider`): o guard só resolve o dono do token se a conta estiver ativa. Token de conta
inativa responde `401 UNAUTHENTICATED` em qualquer rota `auth:api`, mesmo sem revogação. A busca por
credencial, usada pelos links de convite e de senha, continua a do Eloquent. O nome do provider
continua `users` porque é ele que os clients do Passport declaram em `oauth_clients.provider`.

A renovação confere a mesma coisa antes de chamar o grant: o id do dono vem de dentro do refresh
token (`RefreshTokenPayload`), e conta inativa ou excluída recebe `401 INVALID_CREDENTIALS`, como o
token revogado.

Desativar revoga todas as sessões da conta (`TokenRepositoryInterface::revokeAllSessions`) na mesma
transação da desativação, nos três caminhos: `PUT /users/{user}` e os dois do
`PUT /professionals/{professional}`, pelo `UserService::updateWithActivation`, e
`DELETE /clients/{client}`, pelo `ClientService::deactivate`, que derruba a sessão do portal. Se a
revogação falha, a desativação é desfeita e a resposta é erro do servidor. Reativar não devolve
token antigo: quem foi reativado entra de novo pelo login.
