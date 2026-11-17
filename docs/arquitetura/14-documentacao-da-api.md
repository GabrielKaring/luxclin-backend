# Documentação da API: a spec versionada

O repositório versiona **um único artefato de documentação**: `docs/api/openapi.yaml`. A página
HTML navegável, a coleção do Postman e os assets do tema são gerados por quem precisar deles, e no
CI como artefato de build, mas não entram no git.

A escolha é o inverso da anterior. Até a LUX-212 o Scribe rodava com `'type' => 'laravel'`, e o
resultado era versionar o que ninguém consome e descartar o que alguém consome:

| Artefato | Antes | Agora |
|---|---|---|
| `resources/views/scribe/index.blade.php` (14.554 linhas de HTML gerado) | versionado | fora do git |
| `public/vendor/scribe/*` (assets do tema) | versionado | fora do git |
| `.scribe/*` (fonte intermediária do gerador) | versionado | fora do git |
| `openapi.yaml` | descartado em `storage/` | **versionado** |

O frontend vive em outro repositório, e o que ele (ou qualquer cliente da API) consome é a spec.
Ela precisa estar acessível sem clonar nem rodar este projeto, e é isso que estar no git resolve.

## Onde vive

| Arquivo | Papel |
|---|---|
| `config/scribe.php` | `type => 'static'`, saída em `docs/api`, chamada viva desligada, gerador extra da spec |
| `app/Support/Scribe/NullObjectResponseFields.php` | Gerador que corrige o tipo do campo que sai `null` no exemplo (seção "O gerador próprio") |
| `docs/api/openapi.yaml` | A spec, único artefato versionado |
| `.gitignore` | Allow-list: `/docs/api/*` com exceção da spec |
| `.github/workflows/ci.yml`, job `lint` (`Lint (Pint)`) | Depois do Pint, dois gates: falha se a spec estiver atrasada e se for inválida |
| `config/app.php` | `locale` com default `pt_BR`, para a descrição não variar com o locale de quem gera |
| `tests/Unit/Config/ScribeConfigTest.php` | Trava a config: tipo, caminho, chamada viva e o default do `base_url` |
| `tests/Unit/Config/AppLocaleConfigTest.php` | Trava o default do locale |
| `tests/Feature/Documentation/OpenApiSpecTest.php` | Trava a spec: todo path `api/*` **público**, `operationId` único, sem vazamento |

## Por que a spec tem que sair igual em toda máquina

O gate de deriva compara a spec regenerada com a commitada. Se a geração depender do ambiente de
quem gerou, o gate acusa mudança que não existe no contrato, e um gate que acusa à toa é pior que
gate nenhum: ele treina todo mundo a ignorar job vermelho.

Quatro dependências de ambiente foram fechadas. Três delas não divergiam de fato, porque o
`.env.example` já trazia o valor certo: foram fechadas para o acerto deixar de ser acidente.

- **`base_url`** vinha de `config('app.url')`. Hoje é `env('SCRIBE_BASE_URL') ?: 'http://localhost'`.
  O `?:` em vez do segundo argumento do `env()` cobre a variável **declarada vazia**, que é como ela
  chega do `.env.example`: o `env()` devolve string vazia para variável definida, não o default.
  Sem o `?:`, a spec gerada no CI sairia com `servers[0].url: ''` e o gate falharia sempre.
- **`title`** vinha de `config('app.name')`. Hoje é literal.
- **Exemplo de parâmetro com `Rule::in`** era sorteado a cada geração, fora da semente do Faker
  (`Arr::random` usa o RNG global). O trait `InteractsWithListingQuery` fixa o exemplo em
  `listingQueryParameters()`, que os três FormRequests de listagem usam no `queryParameters()`.
- **`app.locale`** define o idioma das mensagens de validação que o Laravel traduz, e boa parte
  das descrições sai delas (o resto é texto do Scribe, em inglês, que não reage ao locale). O
  default em `config/app.php` passou de `en` para `pt_BR`, e o job do CI fixa `APP_LOCALE=pt_BR`.

A quinta dependência **continua aberta**, e é a que mais produz churn: o exemplo de path parameter
sai de `Model::first()` no banco de quem gera (`GetFromLaravelAPI` do Scribe). Dos 27 path
parameters da spec, 26 dependem disso. Com banco vazio a leitura falha e cada um cai no fallback do
Faker (`architecto`, num parâmetro que é UUID); com banco semeado saem IDs reais, que é o que a
versão anterior tinha versionado.

O CI gera contra sqlite em memória sem migrations, então a spec commitada é a variante de banco
vazio, e regenerar com o banco de desenvolvimento diverge em até 26 pontos, um por parâmetro cujo
model tenha linha. São 26 parâmetros sobre 8 models, então uma única linha move vários pontos: uma
em `users` move 6, uma em `appointments` move 8.

O 27º, o `variant` da foto clínica, não drifta porque nenhum model resolve para ele. Fechar os
outros 26 exige exemplo explícito, via `#[UrlParam]`, que é o caminho do projeto: a estratégia do
atributo roda depois da que consulta o Eloquent e vence o valor vindo do banco, enquanto restrição
de rota só é consultada quando o exemplo ainda está vazio. Ainda não foi feito.

A **geração canônica é a do CI**, com o locale fixado. Geração local é conveniência, e o gate
arbitra. Não vale supor que quem define variável de ambiente sabe o efeito: `APP_LOCALE=pt-BR` com
hífen, ou `pt`, produzem a mesma divergência que o inglês, porque `lang/` só tem `pt_BR` e
qualquer outro valor cai no `fallback_locale`. É typo com efeito invisível, não decisão.

## A chamada viva está desligada, e o desligamento tem uma pegadinha

A estratégia `ResponseCalls` do Scribe fazia requisição real em `GET *` para colher exemplo de
resposta. Ela está desligada porque resposta obtida do banco muda a cada geração, e porque com ela
ligada a spec vira função do estado do banco de quem gerou.

O desligamento correto é `except: ['*']`. **`only: []` não desliga**: o Scribe só aplica o filtro
de inclusão quando o array não está vazio, então `only: []` significa "sem filtro" e a chamada viva
passa a rodar em **todos** os verbos, não só no `GET`. Numa geração durante a LUX-212 foi assim
que stack trace, SQL da consulta de convite e nomes de classes internas entraram na spec, antes de
ela ser commitada. A pegadinha e o que reativar exige estão registrados no comentário do próprio
`config/scribe.php`, que é onde o próximo leitor tropeça nisso.

Consequência aceita: o exemplo de resposta passa a vir só dos atributos `#[Response]` dos
controllers. Hoje 9 operações não têm atributo e publicam o bloco `responses` vazio, sem nenhum
status, e isso é dívida de contrato conhecida.

## Os 403 transversais

Quatro recusas valem para quase toda rota autenticada, vêm de middleware de grupo e **não** são
declaradas operação por operação na spec. O cliente da API precisa tratá-las em qualquer chamada:

| Código | Quando | Metadado no topo |
|---|---|---|
| `ONBOARDING_INCOMPLETE` | Clínica com o cadastro inicial pendente, em toda rota de negócio | `onboarding_step` |
| `TRIAL_EXPIRED` | Teste gratuito vencido, em toda escrita (método que não é GET, HEAD ou OPTIONS) | `deletion_at` |
| `SUBSCRIPTION_INACTIVE` | Assinatura `suspended` ou `canceled`, em toda escrita | `status`, `blocked_at` |
| `CLINIC_ACCESS_BLOCKED` | Clínica `blocked`, em toda requisição fora da lista de exceções | `status` |

Há uma quinta, de rota de módulo pago: `PLAN_UPGRADE_REQUIRED`, com `module` e `required_plan`, em
`/commissions`, `/financial/*`, `/analytics/*`, `/portal-link-requests` e nas rotas autenticadas do
portal, quando o plano da clínica não tem o módulo.

As rotas que escapam de cada uma, a ordem na cadeia de middleware e os textos estão no
[documento 8](08-provisionamento-clinica.md) (`ONBOARDING_INCOMPLETE`), no
[documento 18](18-teste-gratuito-ciclo-de-vida.md) (`TRIAL_EXPIRED`) e no
[documento 19](19-assinatura-e-cobranca.md) (os outros três). Declarar essas respostas em cada
`#[Response]` repetiria o mesmo bloco em dezenas de controllers, e a lista de exceções mudaria em
todos eles a cada rota nova; a decisão foi documentá-las aqui, num lugar só.

## O gerador próprio

O Scribe tipa cada campo da resposta pelo valor do exemplo. Campo de objeto que sai `null` no exemplo,
como o `scheduled_change` da assinatura e do `/me`, ia para a spec como `type: string`, mesmo com o
`#[ResponseField]` dizendo `object`. O `App\Support\Scribe\NullObjectResponseFields`, registrado em
`openapi.generators` do `config/scribe.php`, percorre o schema de cada resposta, inclusive os itens de
lista, e põe no campo cujo exemplo é `null` o tipo que o `#[ResponseField]` declara (`object`, `number`,
`integer`, `boolean` ou `array`). O caminho de um campo dentro de lista não leva `[]`: o `lift` de cada
sugestão do próximo procedimento por paciente é `data.suggestions.lift`.

Ele estende o `OpenApiGenerator` do Scribe e lê estruturas internas dele: o array do `pathItem` e o
`responseFields` do `OutputEndpointData`, indexado pelo caminho do campo com ponto. Nada disso é API
pública do pacote. **A cada atualização do `knuckleswtf/scribe`** (hoje 5.9.0), regenere a spec e
confira se o `scheduled_change` continua `object`: se o Scribe mudar esses internos, o gerador deixa de
agir sem erro nenhum, e o gate de deriva só acusa a mudança de tipo, sem dizer a causa.

## Os dois gates do CI

Os gates rodam no job `Lint (Pint)`, depois do Pint, e são dois, de eixos diferentes: o primeiro
cobra que a spec esteja **em dia** com as rotas, o segundo que ela seja **válida**. Spec atualizada
pode ser spec inválida, e cliente gerado a partir dela quebra. Os passos da spec rodam mesmo com o
Pint reprovado, desde que o `composer install` tenha passado, então um erro de estilo não esconde a
deriva. Antes eles viviam num job próprio, que repetia o preparo de PHP do lint (ver o
[documento 17](17-ci-testes.md#o-lint)).

**Deriva.** Regenera a spec e falha se `git diff --quiet -- docs/api/openapi.yaml` acusar diferença,
imprimindo o diff e a instrução de correção. Roda em paralelo com as fatias de teste e dispensa
Postgres, mas não por não tocar o banco: a leitura descrita acima falha e o Scribe engole
a exceção, caindo no exemplo do Faker. É isso que faz a variante de banco vazio ser a canônica.

**Validade.** `redocly lint` sobre a spec, depois do gate de deriva, para o linter analisar o
arquivo canônico: com a deriva verde, o regenerado e o commitado são o mesmo arquivo. Lintar antes
apontaria linhas que não existem no arquivo do PR. A versão do linter e a do Node estão fixadas no
workflow de propósito, senão regra nova ou bump da imagem do runner deixariam o build vermelho sem
ninguém ter tocado no repositório, que é o jeito mais rápido de ensinar todo mundo a ignorar um
gate.

Só erro falha o job. Hoje a spec passa com zero erro e 81 avisos, assim distribuídos:

| Regra | Avisos | O que é |
|---|---|---|
| `operation-4xx-response` | 67 | Operação sem resposta de erro declarada |
| `operation-2xx-response` | 9 | As 9 sem `#[Response]` registradas acima, subconjunto das 67 |
| `no-ambiguous-paths` | 2 | Desenho de rota em `privacy/requests` |
| `info-license` | 1 | Metadado ausente |
| `no-server-example.com` | 1 | O `servers[0].url` é `http://localhost` |
| `no-illogical-composition-keywords` | 1 | Composição de schema |

Os dois primeiros se sobrepõem: são 67 operações distintas sem 4xx, das quais 58 têm 2xx e 9 não
têm resposta nenhuma. Somar 67 e 9 superestima a dívida.

Com `redocly.yaml` estrito (`extends: [recommended-strict]`) os 81 viram erro e o build quebra sem
nenhuma mudança de código. Antes de apertar o ruleset, note que a dívida não é toda de conteúdo: o
`no-server-example.com` dispara justamente pelo `base_url` fixo em `http://localhost`, que é decisão
deliberada desta task, e não se paga escrevendo documentação. Ou se abre mão do `localhost` fixo, ou
se configura exceção para essa regra.

O `operationId` da spec vem do título do `#[Endpoint]`, e OpenAPI exige que ele seja único. O gate
de validade expôs 2 erros de `operation-operationId-unique` logo ao ser ligado: 'Cancelar
agendamento' do `PortalAppointmentController` colidia com o do `AppointmentController` (recepção), e
'Definir senha' do `OnboardingStepController` com o do `SetPasswordController`. Os títulos do portal
e do onboarding foram qualificados ('Cancelar meu agendamento' e 'Definir senha do owner'). Título
repetido entre grupos volta a produzir esse erro.

Antes do CI, a config é defendida por teste: reverter para `only: []`, para `config('app.url')` ou
para outro `output_path` quebra `ScribeConfigTest` na suíte, e o `OpenApiSpecTest` falha se a spec
deixar de cobrir algum path público ou voltar a carregar stack trace. A ressalva de "público" são as
rotas internas da feature store, excluídas do Scribe por serem contrato serviço-a-serviço e
documentadas em [Feature store de ML](16-feature-store-ml.md); o teste ignora `api/internal/*` e
segue cobrando todo o resto. O gate pega a deriva do conteúdo; os testes pegam a volta atrás na
decisão. Duas lacunas conhecidas: o `title` não tem teste que o
prenda ao literal, e a cobertura de path não distingue verbo, então método novo em path já
documentado passa pelo teste (mas não pelo gate, que compara o arquivo inteiro).

O que o gate de deriva pega: rota nova, rota removida, mensagem de validação alterada, qualquer
mudança de contrato que não tenha vindo acompanhada da regeneração. É o que impede o custo de
regenerar de crescer com o tempo em que ninguém regenera, que era o ciclo que garantia que
ninguém regenerasse: o `POST /api/webhooks/resend` existia no código e não aparecia na
documentação versionada, e regenerar passou a despejar num diff alheio a deriva acumulada de
outras entregas.

Para regenerar localmente, com o `SCRIBE_BASE_URL` vazio nos dois casos:

```bash
# Banco de desenvolvimento sem dados:
sail artisan scribe:generate

# Banco semeado: gere como o CI, contra um banco sem tabela nenhuma, senão o
# exemplo de path parameter vem dos seus registros. A variável precisa ser
# definida DENTRO do container: o `sail artisan` não repassa env do host.
sail bash -c 'DB_CONNECTION=sqlite DB_DATABASE=:memory: php artisan scribe:generate'
```

## Detalhes que economizam tempo

- Antes de mandar o PR, o lint local evita descobrir o erro no CI:
  `npx --yes @redocly/cli@2.51.2 lint docs/api/openapi.yaml`, o mesmo comando que o CI roda.
- Nada em `.scribe/` era escrito à mão quando ele saiu do git: `intro.md` e `auth.md` derivam de
  `intro_text`/`auth` do config, e `endpoints/custom.0.yaml` era o exemplo de fábrica, todo
  comentado. Mas o `.gitignore` ignora a pasta inteira, e o `endpoints/custom.*.yaml` é o mecanismo
  do Scribe para documentar endpoint que ele não enxerga. Quem escrever um vai gerar a spec com ele
  localmente e ver o CI regenerar sem ele: gate vermelho com causa invisível, porque o arquivo não
  aparece no `git status`. Nesse dia, desversionar o `.scribe/` precisa ser revisto.
- Quem gerou documentação antes desta mudança tem um `public/docs/` local que deixou de ser
  ignorado. Apague: a saída agora é `docs/api/`.
- O bloco `laravel` de `config/scribe.php` fica inerte com `type => 'static'`, e a rota `/docs`
  deixa de existir na aplicação. Ele permanece no arquivo porque é template do vendor e voltaria a
  valer se o tipo mudasse.
- `'prefixes' => ['api/*']` é mais largo que `api/v1`: pega também rotas fora do prefixo
  versionado (`/api/health`, por exemplo), e qualquer rota que um pacote registre sob `api/` entra
  na spec sozinha. A única subtração é o `exclude` com `api/internal/*`: rota de serviço a serviço
  não é documentação de frontend, e o contrato dessas vive em
  [Feature store de ML](16-feature-store-ml.md).
- Exemplo derivado do Faker não depende da ordem de extração: o `ParamHelpers::getFaker()` cria um
  gerador novo e re-semeia com `faker_seed => 1234` a cada valor. É por isso que os 26 parâmetros
  acima recebem todos o mesmo `architecto`. O churn que sobra é de posição de chave no YAML, não de
  valor de exemplo.
