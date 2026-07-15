# 1. Camadas: Controller → Service → Repository

## O problema que o padrão resolve

Sem camadas, a lógica de negócio se espalha: validação no controller, query no meio da regra de
negócio, regra de negócio dentro do model. O resultado é código impossível de testar isoladamente
e de alterar com segurança — mudar uma query exige entender toda a regra em volta dela.

A arquitetura do Luxclin separa três responsabilidades:

```
Request HTTP
   │
   ▼
Controller (app/Http/Controllers/)      ← orquestra: valida via FormRequest, delega, responde
   │
   ▼
Service (app/Services/)                 ← TODA a regra de negócio
   │
   ▼
Repository (app/Repositories/)          ← TODO o acesso ao banco (Eloquent)
   │
   ▼
PostgreSQL
```

## Cada camada em detalhe

### Controller — fino, sempre

Um método de controller faz três coisas: recebe um `FormRequest` (validação já aconteceu),
chama um método do Service e devolve a resposta (`JsonResponse`/Resource). Nada de `if` de
negócio, nada de query. Se um controller passa de ~10 linhas por método, algo está no lugar errado.

### Service — o dono da regra de negócio

Os Services vivem em `app/Services/` agrupados por domínio (`Appointment/`, `Auth/`, `Client/`,
`Clinical/`, `Financial/`, `Resource/`, `User/`). Um Service **nunca** chama Eloquent diretamente — ele depende de uma
**interface** de repositório, recebida pelo construtor:

```php
// app/Services/Auth/AuthService.php
public function __construct(
    private readonly UserRepositoryInterface $users,
) {}
```

### Repository — o único lugar que toca o banco

Cada repositório tem duas partes:

- **Contrato** em `app/Repositories/Contracts/` (ex.: `UserRepositoryInterface.php`) — define o
  que o domínio precisa do banco, sem dizer como.
- **Implementação** em `app/Repositories/Eloquent/` (ex.: `UserRepository.php`) — a única classe
  que pode usar `Model::query()`, `where()`, `create()` etc.

A ligação entre os dois é feita em `app/Providers/AppServiceProvider.php`:

```php
public function register(): void
{
    $this->app->bind(RoomRepositoryInterface::class, RoomRepository::class);
    $this->app->bind(UserRepositoryInterface::class, UserRepository::class);
    // ...
}
```

## Por que interfaces, se só existe uma implementação?

Três motivos práticos, todos verificáveis no projeto:

1. **Testabilidade** — um Service pode ser testado unitariamente com um mock/fake da interface,
   sem banco. O teste vira "dado que o repositório devolve X, o Service decide Y".
2. **Contrato explícito** — a interface documenta exatamente quais operações de banco o domínio
   precisa. Se a interface cresce demais, é sinal de que o Service está fazendo coisa demais.
3. **Dependência acíclica** — Service conhece a interface (abstração), nunca o Eloquent
   (implementação). Trocar o mecanismo de persistência (ou adicionar cache) não toca o Service.

## Exceções à regra "banco só em Repository"

Migrations, seeders e factories acessam o schema/dados diretamente — são infraestrutura de
banco, não lógica de negócio. Todo o resto (Controllers, Services, Jobs, Commands, Observers)
passa por repositório.

## A sequência de uma feature nova

Migration → Model + Factory (com `HasTenantScope`) → Repository (Contract + Eloquent + binding no
`AppServiceProvider`) → FormRequest → Rules → Policy → Service → Controller → Resource → Routes →
Testes. Seguir a ordem evita "puxar" responsabilidade para a camada errada por pressa.
