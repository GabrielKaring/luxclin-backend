# Conventions — Meu Contador API

## PHP Code Conventions

- `declare(strict_types=1)` in every PHP file
- Explicit type hints on all parameters and return types (PHP 8.4+)
- Constructor property promotion in `__construct()`
- Curly braces `{}` required on all control flow blocks, even single-line
- PHPDoc blocks on complex methods; avoid inline comments
- Enums with TitleCase keys: `Active`, `PendingPassword`, `Inactive`
- `Model::query()` instead of `DB::` — only inside Repositories
- Eager loading to prevent N+1 queries
- `env()` ONLY in `config/` files. Use `config()` everywhere else
- NEVER use fully-qualified class names inline (`\App\Exceptions\...`) — always add `use` at the top

## Model Conventions

Required on every business model:
- Columns: `clinic_id` (UUID, nullable, indexed) and `clinic_id` where applicable
- Traits: `HasFactory`, `HasTenantScope`, `HasUuidV7`, `SoftDeletes`
- Casts via `casts()` method, not `$casts` property

```php
protected function casts(): array
{
    return [
        'amount' => 'decimal:2',
        'status' => StatusEnum::class,
    ];
}
```

## Controller Conventions

- Zero business logic — delegate everything to Services
- Use `AuthorizesRequests` trait and call `$this->authorize()` or `$this->authorizeResource()`
- For internal endpoints without a Policy (e.g., custom Gates), use `Gate::authorize()` directly
- Authorization ALWAYS in the policy, NEVER in the FormRequest
- Scribe attributes (`#[Group]`, `#[Endpoint]`, `#[Response]`, `#[Authenticated]`) only on controllers
- All text inside Scribe attributes (group names, endpoint descriptions) must be in **pt_BR**
- Maximum ~10 lines per method

## FormRequest Conventions

- Always create a FormRequest for validation (never inline in controller)
- `authorize()` must return `true` — authorization is the policy's responsibility
- Document parameters via `bodyParameters()` (POST/PUT/PATCH) or `queryParameters()` (GET)
- All `description` and `example` strings inside `bodyParameters()`/`queryParameters()` must be in **pt_BR**
- ALWAYS add parameter documentation when creating or editing a FormRequest
- Do NOT duplicate documentation via PHP Attributes in FormRequest

## Policy Conventions

- Follow `ModelPolicy` naming convention — auto-discovered, no manual registration
- Never register Policies in any Service Provider

## Resource Conventions

- NEVER return raw Models — always use API Resources
- Resources live in `App\Http\Resources\Api\{Domain}\`

## Testing with Pest

```bash
# Create a feature test
vendor/bin/sail artisan make:test Feature/Invoice/StoreInvoiceTest --pest --no-interaction

# Run specific file
vendor/bin/sail artisan test --compact tests/Feature/Invoice/StoreInvoiceTest.php

# Filter by name
vendor/bin/sail artisan test --compact --filter=testName

# Run all
vendor/bin/sail artisan test --compact
```

### Pest Patterns

```php
it('creates invoice for authenticated tenant', function () {
    $user = User::factory()->create(['office_id' => 'office-1']);

    actingAs($user)
        ->postJson('/api/v1/invoices', [
            'number' => 'NF-0001',
            'amount' => 1500.50,
        ])
        ->assertCreated()
        ->assertJsonStructure(['data' => ['id', 'number', 'amount']]);

    expect(Invoice::where('office_id', $user->office_id)->count())->toBe(1);
});

it('blocks access to another tenant invoice', function () {
    $user = User::factory()->create(['office_id' => 'office-2']);
    $invoice = Invoice::factory()->create(['office_id' => 'office-1']);

    actingAs($user)
        ->getJson("/api/v1/invoices/{$invoice->id}")
        ->assertForbidden();
});
```

### Assertions

Use specific assertion methods, not generic status codes:
- `assertForbidden()` instead of `assertStatus(403)`
- `assertNotFound()` instead of `assertStatus(404)`
- `assertCreated()` instead of `assertStatus(201)`

### Datasets

Use datasets to avoid duplicated data, especially for validation rule tests:

```php
it('validates required fields', function (string $field) {
    $user = User::factory()->create();
    $data = ['number' => 'NF-001', 'amount' => 100];
    unset($data[$field]);

    actingAs($user)
        ->postJson('/api/v1/invoices', $data)
        ->assertUnprocessable();
})->with(['number', 'amount']);
```

### Mocking

```php
use function Pest\Laravel\mock;

mock(SomeService::class)
    ->shouldReceive('someMethod')
    ->once()
    ->andReturn($expectedResult);
```

---

## Schema Dump

After creating or modifying migrations, regenerate the schema dump:

```bash
vendor/bin/sail artisan schema:dump
```

This updates `database/schema/pgsql-schema.sql`.

## Formatting

Run Pint before finalizing any changes:

```bash
vendor/bin/sail bin pint --dirty
```

---

## Anti-Patterns

| Do NOT do | Do this instead |
|-----------|-----------------|
| Authorization/permissions in FormRequest | Move to controller via `$this->authorize()` or `Gate::authorize()` |
| Business logic in Controller | Use Services |
| Any DB access outside of Repository (in Service, Controller, Job, Command, etc.) | Move to Repository |
| Register Policy in ServiceProvider | Auto-discovery (no registration needed) |
| Document params with Attributes in FormRequest | Use `bodyParameters()` or `queryParameters()` |
| Return raw Models from API | Use Resources |
| Forget indexed `office_id` | Always index tenant columns |
| `php artisan` or native `composer` | Use `vendor/bin/sail` |
| `env()` in code | Use `config()` — env only in `config/` files |
| Generic try-catch silencing errors | Throw specific exceptions |
| Create Kernel files | Configure in `bootstrap/app.php` |
| Fully-qualified class names inline (`\App\...`) | Add `use` at top of file |
| Simple operations without a Service | Services always required |
| Simple queries outside a Repository | Repositories always required |
