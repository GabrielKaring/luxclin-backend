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
| `config/scribe.php` | `type => 'static'`, saída em `docs/api`, chamada viva desligada |
| `docs/api/openapi.yaml` | A spec, único artefato versionado |
| `.gitignore` | Allow-list: `/docs/api/*` com exceção da spec |
| `.github/workflows/ci.yml`, job `docs` | Regenera e falha se a spec commitada estiver atrasada |
| `tests/Unit/Config/ScribeConfigTest.php` | Trava a config: tipo, caminho, chamada viva e o default do `base_url` |
| `tests/Feature/Documentation/OpenApiSpecTest.php` | Trava a spec: cobre todo path `api/*` e não carrega vazamento |

## Por que a spec tem que sair igual em toda máquina

O gate de deriva compara a spec regerada com a commitada. Se a geração depender do ambiente de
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
  (`Arr::random` usa o RNG global). O `IndexProcedureRequest` fixa o exemplo em `queryParameters()`.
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

## O gate de deriva

O job `docs` do CI regenera a spec e falha se `git diff --quiet -- docs/api/openapi.yaml` acusar
diferença, imprimindo o diff e a instrução de correção. Roda em paralelo com `lint` e `test`, e
dispensa Postgres, mas não por não tocar o banco: a leitura descrita acima falha e o Scribe engole
a exceção, caindo no exemplo do Faker. É isso que faz a variante de banco vazio ser a canônica.

Antes do CI, a config é defendida por teste: reverter para `only: []`, para `config('app.url')` ou
para outro `output_path` quebra `ScribeConfigTest` na suíte, e o `OpenApiSpecTest` falha se a spec
deixar de cobrir algum path ou voltar a carregar stack trace. O gate pega a deriva do conteúdo; os
testes pegam a volta atrás na decisão. Duas lacunas conhecidas: o `title` não tem teste que o
prenda ao literal, e a cobertura de path não distingue verbo, então método novo em path já
documentado passa pelo teste (mas não pelo gate, que compara o arquivo inteiro).

O que o gate pega: rota nova, rota removida, mensagem de validação alterada, qualquer mudança de
contrato que não tenha vindo acompanhada da regeração. É o que impede o custo de regenerar de
crescer com o tempo em que ninguém regenera, que era o ciclo que garantia que ninguém regenerasse:
o `POST /api/webhooks/resend` existia no código e não aparecia na documentação versionada, e
regenerar passou a despejar num diff alheio a deriva acumulada de outras entregas.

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

- Nada em `.scribe/` é escrito à mão: `intro.md` e `auth.md` derivam de `intro_text`/`auth` do
  config, e `endpoints/custom.0.yaml` é o exemplo de fábrica, todo comentado. Desversionar não
  perdeu conteúdo.
- O bloco `laravel` de `config/scribe.php` fica inerte com `type => 'static'`, e a rota `/docs`
  deixa de existir na aplicação. Ele permanece no arquivo porque é template do vendor e voltaria a
  valer se o tipo mudasse.
- `'prefixes' => ['api/*']` é mais largo que `api/v1`: pega também rotas fora do prefixo
  versionado (`/api/health`, por exemplo), e qualquer rota que um pacote registre sob `api/` entra
  na spec sozinha.
- Exemplo derivado do Faker não depende da ordem de extração: o `ParamHelpers::getFaker()` cria um
  gerador novo e re-semeia com `faker_seed => 1234` a cada valor. É por isso que os 26 parâmetros
  acima recebem todos o mesmo `architecto`. O churn que sobra é de posição de chave no YAML, não de
  valor de exemplo.
