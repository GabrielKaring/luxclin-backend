# 2. Multi-tenancy com HasTenantScope

## O problema

O Luxclin é um SaaS: várias clínicas compartilham o mesmo banco de dados. O risco número um de
qualquer sistema multi-tenant com banco compartilhado é o **vazamento entre tenants** — a clínica A
enxergar pacientes, agendamentos ou dados financeiros da clínica B. Um único `where` esquecido em
uma query é suficiente para isso acontecer.

## A decisão: escopo global automático, não disciplina manual

Em vez de confiar que todo desenvolvedor lembrará de filtrar por `clinic_id` em toda query, o
projeto centraliza o filtro na trait `HasTenantScope`
(`app/Models/Concerns/HasTenantScope.php`), aplicada a **todo Model de negócio**:

```php
trait HasTenantScope
{
    public static function bootHasTenantScope(): void
    {
        static::addGlobalScope('tenant', function (Builder $query): void {
            $user = Auth::guard('api')->user();

            if ($user?->clinic_id) {
                $query->where(
                    (new static)->getTable().'.clinic_id',
                    $user->clinic_id
                );
            }
        });

        static::creating(function ($model): void {
            $user = Auth::guard('api')->user();

            if ($user?->clinic_id && empty($model->clinic_id)) {
                $model->clinic_id = $user->clinic_id;
            }
        });
    }
}
```

Dois mecanismos em um:

1. **Global scope `tenant`** — todo `SELECT` gerado pelo Eloquent para esse model ganha
   automaticamente `WHERE <tabela>.clinic_id = ?` com a clínica do usuário autenticado.
2. **Hook `creating`** — todo registro criado recebe o `clinic_id` do usuário automaticamente,
   impedindo criação "sem dono" (ou, pior, com o tenant errado vindo do payload).

## Detalhes que importam

- **O escopo depende do guard `api`.** O filtro só é aplicado quando existe um usuário autenticado
  via `Auth::guard('api')` **com** `clinic_id`. Consequências práticas:
  - Em comandos Artisan, jobs sem contexto de request e no Tinker, **não há filtro** — código
    nesses contextos precisa escopar explicitamente por clínica.
  - Em testes, o filtro só passa a valer depois do `Passport::actingAs($user)`.
- **O nome da tabela é prefixado** (`(new static)->getTable().'.clinic_id'`) para a query não
  ficar ambígua em joins — sem isso, um join entre duas tabelas com `clinic_id` quebraria.
- **`empty($model->clinic_id)`** no hook `creating` significa que um valor já definido não é
  sobrescrito — útil em seeders, mas exige atenção: nunca aceite `clinic_id` vindo do payload de
  um request (mass assignment), senão o usuário escolhe o tenant que quiser.
- **Bypass consciente:** `Model::withoutGlobalScope('tenant')` existe e é legítimo em código
  administrativo — mas cada uso é um ponto de auditoria. Se aparecer em code review sem
  justificativa, é um achado crítico.

## O que a trait NÃO resolve sozinha

- **Route model binding:** `Route::get('/rooms/{room}', ...)` resolve o model **com** o escopo
  aplicado (um id de outra clínica resulta em 404, não em 403 — não revelamos que o recurso
  existe). Mas queries manuais com `DB::table()` ignoram o Eloquent e, portanto, o escopo — mais
  um motivo para a regra "banco só em Repository" (documento 1).
- **Autorização por papel:** a trait garante "só vejo dados da minha clínica", não "posso fazer
  esta ação". Isso é papel do Spatie Permission + Policies (documento 4).

## Como testar o isolamento

Todo teste de feature relevante inclui o caso cross-tenant: cria a clínica A e a B, autentica na
A e comprova que registros da B não aparecem na listagem e retornam 404 no acesso direto por id.
Ver o documento 5 para o padrão completo.
