---
description: Exit gate — requires review_pass && qa_pass (via dev-finish.sh). If released, emits the final summary and the STATUS: PRONTO sentinel. Never touches or suggests git; integration is the human's.
---

# /done — finish the task (with the hard lock)

This is the **only** sanctioned way to declare the task done.

## Idioma (OBRIGATÓRIO)

O resumo final e qualquer mensagem ao desenvolvedor são em **pt-BR**. A sentinela `STATUS: PRONTO` é literal.

## 1. Check the gates (the lock)

```bash
.claude/scripts/dev-finish.sh
```

- If it exits **non-zero** (message **"BLOQUEADO"**): the gates are not complete.
  **DO NOT** emit `STATUS: PRONTO`. Instruct what is missing:
  - `review_pass` pending → `/review` (final)
  - `qa_pass` pending → `/qa`
  End this turn with `STATUS: EM_ANDAMENTO` (the task is not done) and stop here.
- If it exits **0** ("LIBERADO"): `status` was marked `done`. Proceed.

## 2. Validação CA a CA (OBRIGATÓRIA antes do merge)

Before the final summary, validate the implementation **against each Critério de Aceite (CA) of the
Jira task**, one by one:

1. Fetch the task's CAs from Jira (the same task in `dev-task.json`). If the task has no explicit CAs,
   use the acceptance criteria of the parent US that this task covers.
2. For **each CA**, verify in the code/tests of this branch that it is met, and record evidence
   (file/endpoint/test that proves it).
3. Present the result as a table in pt-BR: `CA | Situação (✅ atendido / ❌ não atendido / ⚠️ parcial) | Evidência`.

- If **any CA is ❌ or ⚠️**: **DO NOT** emit `STATUS: PRONTO`. Report which CAs failed, return to
  `/fix` (or `/implement` for missing scope) — the gates reset — and end the turn with
  `STATUS: EM_ANDAMENTO`.
- Only with **all CAs ✅** (or explicitly deferred by the human to another task, noted in the table)
  proceed to the summary.

## 3. Final summary for the human (pt-BR)

Produce a clear summary:
- **O que mudou** (features/arquivos, por checkpoint).
- **Resultado do review** (veredito final + achados resolvidos).
- **Resultado do QA** (suíte + casos validados).
- **Validação CA a CA** (a tabela do passo 2).
- **Checkpoints/commits** (from `.claude/scripts/dev-state.sh path` → `dev-task.json`).

Include the sentinel line exactly:

```
STATUS: PRONTO
```

(The Stop hook validates that both gates are `true` before allowing the session to stop.)

## 4. Integration

**You never touch git and you never suggest git commands.** Integration (merge into `develop`, open a PR,
keep, or discard) is entirely the human's — decided and executed by them, outside this flow.

Close with a plain statement, no commands and no menu, e.g.:

> Tarefa concluída na branch `<feature-branch>`. A integração (merge / PR / manter / descartar) é sua.
