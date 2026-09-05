# Contrato LUX-XXX

Uma seção por rota que o frontend consome. Rota interna, comando artisan e job de fila ficam de fora.

---

## POST /api/v1/exemplo

**Acesso:** `auth:api` + `role:admin|owner`

**Requisição**

```
Content-Type: application/json
Accept: application/json
```

```json
{
  "campo": "valor"
}
```

**Sucesso (201)**

```json
{
  "data": {
    "id": "uuid",
    "status": "pending"
  }
}
```

**Erros**

| Código HTTP | `code` | Quando acontece |
|---|---|---|
| 422 | `VALIDATION_ERROR` | campo obrigatório ausente ou inválido |
| 409 | `RESOURCE_CONFLICT` | descreva o conflito real |
| 403 | `FORBIDDEN` | papel sem permissão para a ação |

```json
{
  "error": true,
  "code": "VALIDATION_ERROR",
  "message": "Mensagem que o usuário lê.",
  "details": { "campo": ["Explicação do problema."] }
}
```

**Notas do domínio**

- Campos preenchidos pelo servidor e que **não** entram no payload (`clinic_id` vem do usuário autenticado via `HasTenantScope`).
- Enum e transições permitidas, quando houver estado.
- Formato de data, fuso e unidade, quando houver ambiguidade possível.
