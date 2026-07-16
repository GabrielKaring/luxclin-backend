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

Pontos do fluxo no `AuthService`:

- `OAuthServerException` e status ≠ 200 são convertidos em erro padronizado de credenciais
  inválidas (nunca vaza o motivo específico — evita enumeração de usuários).
- `refresh(string $refreshToken)` repete o mesmo padrão com `grant_type=refresh_token`.
- A resposta agrega a expiração do refresh token para o frontend saber quando renovar.

## Configuração de tempo de vida (AppServiceProvider::boot)

```php
Passport::enablePasswordGrant();
Passport::tokensExpireIn(now()->addHour());          // access token: 1 hora
Passport::refreshTokensExpireIn(now()->addDays(7));  // refresh token: 7 dias
```

Access token curto limita a janela de abuso de um token vazado; o refresh token mais longo
mantém a sessão do usuário sem re-login constante. O frontend (BFF proxy) guarda os tokens em
cookie de sessão criptografado — nunca em `localStorage`.

## Como o token protege as rotas

As rotas autenticadas usam `auth:api` (guard do Passport). O middleware valida o Bearer token e
resolve `$request->user('api')` — que é exatamente o usuário que o `HasTenantScope` (documento 2)
e o `SetPermissionTeamId` (documento 4) consultam. Autenticação, tenancy e autorização se
encaixam nessa ordem.
