# 4. Autorização: Spatie Permission com teams

## O problema

Multi-tenancy resolve "quais dados eu enxergo" (documento 2), mas não "o que eu posso fazer".
Um recepcionista e um administrador da mesma clínica enxergam os mesmos pacientes, porém têm
poderes diferentes. E há uma sutileza: o **mesmo usuário** poderia ter papéis diferentes em
clínicas diferentes — o papel não é um atributo global do usuário, é um vínculo usuário‑clínica.

## A decisão: Spatie Permission com o recurso *teams*

O pacote `spatie/laravel-permission` com `teams` ativado adiciona uma dimensão a cada atribuição
de role/permission: o **team ID**. No Luxclin, o team ID **é o `clinic_id`** — ou seja, "Gabriel é
`admin`" nunca existe sozinho; o que existe é "Gabriel é `admin` **na clínica X**".

### O middleware que define o contexto

Para o Spatie saber em qual team operar, cada request autenticado passa pelo middleware
`SetPermissionTeamId` (`app/Http/Middleware/SetPermissionTeamId.php`):

```php
public function handle(Request $request, Closure $next): Response
{
    $user = $request->user('api');

    if ($user && $user->clinic_id) {
        $this->registrar->setPermissionsTeamId($user->clinic_id);
    }

    return $next($request);
}
```

Sem esse passo, qualquer verificação `hasRole()`/`can()` consultaria o team errado (ou nenhum) e
falharia de forma silenciosa. É o mesmo princípio do `HasTenantScope`: o contexto de tenant é
definido **uma vez, em um lugar só**, e todo o resto do código o assume.

## Os papéis

Cinco roles, criadas pelo `RolesAndPermissionsSeeder` (`database/seeders/`):

| Role | Uso |
|------|-----|
| `owner` | Dono da clínica — conjunto completo de permissões |
| `admin` | Administrador — mesmo conjunto do `owner` |
| `professional` | Profissional de saúde |
| `receptionist` | Recepção |
| `client` | Cliente/paciente (portal) |

Decisões relevantes:

- **`owner` e `admin` são equivalentes em capacidade.** A diferença é de proteção, não de poder:
  o `UserPolicy` (`app/Policies/UserPolicy.php`) garante que só um `owner` pode criar ou alterar
  outro `owner`. Por isso as rotas de gestão usam `role:admin|owner` — usar só `role:admin`
  bloquearia o dono da clínica do próprio sistema.
- **Autorização em dois níveis**: `role:`/`permission:` no middleware das rotas
  (`routes/api/*.php`) para o corte grosso por papel, e Policies para regras por recurso
  (ex.: a proteção do `owner`). Permissões granulares usam `middleware('permission:<nome>')`.
- **O seeder é a fonte da verdade dos papéis.** Ao adicionar um papel, o docblock do seeder e a
  documentação devem ser atualizados juntos — uma rota com `role:<papel-inexistente>` falha para
  todo mundo, sempre, e o sintoma não aponta para a causa.

## Interação com testes

Como o vínculo role↔usuário carrega o team ID, atribuir uma role em teste exige definir o team
**antes**:

```php
app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);
$user->assignRole('admin');
```

Sem isso a role é gravada com team errado/nulo e o teste falha com 403 difícil de diagnosticar.
O `RolesAndPermissionsSeeder` roda no `setUp` base (`tests/TestCase.php`) para todo teste que
declara trait de banco, então nos testes de Feature os papéis existem — o que não existe
automaticamente é o **contexto de team**. Teste que não declara trait de banco não é semeado;
se precisar de papel, declare o trait.

## A cadeia completa de um request autenticado

```
Bearer token
  → auth:api (Passport valida e resolve o usuário)         [documento 3]
  → SetPermissionTeamId (define o team = clinic_id)         [este documento]
  → role:/permission: middleware (corte por papel)
  → HasTenantScope filtra as queries por clinic_id          [documento 2]
  → Policy (regra fina por recurso, quando aplicável)
```

Autenticação diz **quem é**; o team diz **em qual clínica**; a role/Policy diz **o que pode**;
o tenant scope garante **sobre quais dados**.
