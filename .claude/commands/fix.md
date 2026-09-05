---
description: Main Agent fixes the PRODUCTION-CODE findings from the latest review/QA. Resets the gates and instructs to re-run /review and /qa. Does not write tests (that is QA) and does not commit (that is the human).
argument-hint: "[optional context on what to prioritize]"
---

# /fix — fix review/QA findings

You are the **Main Agent**. Fix the findings from the **latest** `/review` report (Crítico → Importante → Menor)
or the failing behavior surfaced by `/qa`. For **real bugs**, find the root cause before fixing — no band-aids.

## Idioma (OBRIGATÓRIO)

Sua comunicação com o desenvolvedor é sempre em **pt-BR**. As tags de status são literais.

## Rules

1. **Fix the production code only** (`app/`, migrations, config, routes…). **Do not write tests** — the test
   that reproduces the bug is authored by the QA Agent when `/qa` re-runs.
2. Format: `sail bin pint --dirty` (containers up: `sail up -d`). (You do not run the suite — QA does.)
3. **Reset the gates** — any code change invalidates the previous review/QA:
   ```bash
   .claude/scripts/dev-state.sh reset-gates   # review_pass=false and qa_pass=false
   ```
4. **Do NOT touch git.** You never run `git add`/`git commit`. When re-entering the loop, the commit is made by
   the human after `/review` + `/qa` pass again — you only **suggest** the commit message at that point
   (small, focused, **no `Co-Authored-By`**).
5. Instruct the next step: re-run **`/review`** and then **`/qa`**. The gate order is always
   `review_pass` before `qa_pass`.

## Completion contract

Do not declare the task done here or emit `STATUS: PRONTO`. Only `/done` declares it done, after both gates.
When you yield to the human (e.g. handing off for re-`/review`), end the turn with `STATUS: EM_ANDAMENTO`.

$ARGUMENTS
