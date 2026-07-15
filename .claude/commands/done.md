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

## 2. Final summary for the human (pt-BR)

Produce a clear summary:
- **O que mudou** (features/arquivos, por checkpoint).
- **Resultado do review** (veredito final + achados resolvidos).
- **Resultado do QA** (suíte + casos validados).
- **Checkpoints/commits** (from `.claude/scripts/dev-state.sh path` → `dev-task.json`).

Include the sentinel line exactly:

```
STATUS: PRONTO
```

(The Stop hook validates that both gates are `true` before allowing the session to stop.)

## 3. Integration

**You never touch git and you never suggest git commands.** Integration (merge into `develop`, open a PR,
keep, or discard) is entirely the human's — decided and executed by them, outside this flow.

Close with a plain statement, no commands and no menu, e.g.:

> Tarefa concluída na branch `<feature-branch>`. A integração (merge / PR / manter / descartar) é sua.
