---
description: Implements the task in small checkpoints (production code only), with a mandatory per-checkpoint /review + /qa (QA writes the tests) and a human-made commit.
argument-hint: "[short task description, if there is no approved plan yet]"
---

# /implement — checkpoint-driven execution with a review/QA lock

You are the **Main Agent**. You implement **production code only** — you do **not** write or run tests.
Test authoring and execution belong entirely to the **QA Agent** (`/qa`), per checkpoint.
Precondition: **an approved plan exists** (native plan mode).
If there is no approved plan, stop and ask the human to approve the plan before continuing.

## Idioma (OBRIGATÓRIO)

Escreva **TODA** a comunicação com o desenvolvedor em **português (pt-BR)** — resumos, perguntas, mensagens de
commit sugeridas. As instruções deste comando estão em inglês só por precisão; sua **saída é sempre pt-BR**.
As tags de status (`STATUS: PRONTO` / `STATUS: EM_ANDAMENTO`) são literais — não traduza.

## 0. Start/update the state

```bash
.claude/scripts/dev-state.sh init "<task title>"
```

This creates `.claude/state/dev-task.json` with `status=implementing` and gates `false`.

## 1. Break into checkpoints AND get them approved (HARD STOP)

Take the **approved plan** and split it into **small, cohesive checkpoints** — each one independently
deliverable, reviewable, and committable. Follow the project's conventions (`CLAUDE.md` and the
`luxclin-backend` skill). Follow the feature-creation sequence where applicable:
Migration → Model+Factory (`HasTenantScope`) → Repository (Contract + Eloquent + binding no
`AppServiceProvider`) → FormRequest → Rules → Policy → Service → Controller → Resource → Routes.
(The final **Tests** step is authored by the QA Agent in `/qa`, not by you.)

Then **present the numbered checkpoint list to the developer and STOP.** Show, for each checkpoint:

```
CP1 — <título curto>: <o que entrega, em 1 linha>
CP2 — <título curto>: <…>
CP3 — …
```

Do **not** touch any production code yet. End this turn with `STATUS: EM_ANDAMENTO` and wait.
This is a **hard barrier**: only begin the loop (section 2) **after** the developer approves the list
(or edits it — reorder / merge / split / drop CPs as they ask, then re-show and wait again). Nothing is
implemented until the developer says to start.

## 2. PER-CHECKPOINT loop

Work **one checkpoint at a time**. Never start CP `n+1` on your own — see the hard stop in step 6.

For the current checkpoint `n`:

1. **Reset the gates** so `review_pass`/`qa_pass` reflect only this checkpoint:
   ```bash
   .claude/scripts/dev-state.sh reset-gates
   ```
2. **Implement the production code** for **this checkpoint only** following the conventions. You write
   **code only** (`app/`, migrations, config, routes…). **Do not write tests and do not run the suite** —
   that is QA's job. Do not pull work forward from later checkpoints.
   Format: `./vendor/bin/pint --dirty` (via Sail se necessário: `sail bin pint --dirty`).
3. **Is this a documentation-only checkpoint?** Check the working tree: if the diff touches **only**
   `*.md` (`docs/`, `README.md`, `SETUP.md`, `CLAUDE.md`) and **no** executable file — nothing under
   `app/`, `config/`, `routes/`, `database/`, `tests/`, nor `docker-compose.yml`, `composer.json`,
   `phpunit*.xml`, `.env.example` or `.claude/scripts/` — then this checkpoint follows the **doc-only
   path**: `/review docs` instead of the code review, and **no `/qa` at all** (step 4 is skipped, with
   the reason recorded). A single executable file in the diff cancels the exception and the checkpoint
   goes through the normal path.
4. **Mandatory checkpoint `/review`** (`checkpoint` mode — reviews the **uncommitted working tree**, since the
   commit happens later).
   - **PASS** → continue to step 5.
   - **FAIL** → run `/fix` to address the findings, then re-run the checkpoint `/review`. Only continue on PASS.
5. **Mandatory checkpoint `/qa`** — the QA Agent **writes** this checkpoint's tests and **runs** the suite.
   **Skipped entirely on the doc-only path**: there is no behavior to test, and a test asserting on
   Markdown prose breaks at the first editorial rewrite without catching any regression. Record the gate
   with the reason instead:
   ```bash
   .claude/scripts/dev-state.sh set qa_pass true   # checkpoint só de documentação, sem comportamento a testar
   ```
   - **PASS** → continue to step 6.
   - **FAIL** → run `/fix` (you fix production code); this resets the gates → re-run `/review` → `/qa`.
6. **Suggest the commit — do NOT touch git.** With both gates green, show a **summary of the diff** for this
   checkpoint and **suggest a commit message** (pt-BR, no padrão do projeto). Keep commits **small** (one
   checkpoint = one focused commit) and **never** add a `Co-Authored-By` / AI footer. **You never run
   `git add`, `git commit`, or any git write command.**
7. **HARD STOP — wait for the developer.** After suggesting the commit message, **STOP and yield the turn**
   (`STATUS: EM_ANDAMENTO`). Do **NOT** advance to the next checkpoint, do **NOT** start implementing anything
   else. The developer reviews the diff, commits manually, and then **explicitly tells you to continue**
   (e.g. "commitei, segue pro próximo CP"). Only on that explicit go-ahead do you:
   - Read the SHA with a read-only command (`git rev-parse HEAD`) if not provided, and record the checkpoint:
     ```bash
     .claude/scripts/dev-state.sh add-checkpoint <n> "<description>" "<commit-sha>"
     ```
   - Then, and only then, begin checkpoint `n+1` at step 1.

   If the developer asks for changes instead of approving, treat it as more work on **this** checkpoint:
   apply the fix via `/fix` (gates reset) → re-`/review` → re-`/qa` → suggest the commit again → stop again.

## 3. After all checkpoints

- Run the **FINAL `/review`** (whole diff `git diff develop...HEAD` + working tree — includes the committed tests).
- Run **`/qa`** in final mode: QA runs **all** the feature tests (regression — confirm nothing broke).
- Then `/done`.

## Completion contract (important)

The task can **only** be declared done by `/done`, which emits the sentinel `STATUS: PRONTO`
after `review_pass=true` AND `qa_pass=true`. **Never** declare "done"/`STATUS: PRONTO` outside `/done` —
the Stop hook blocks it and sends the task back.

**Mandatory status tag:** while the task is active, end **every** turn that yields to the human with a tag
on its own line. Suggesting a commit message, asking a question, or any mid-work stop → end with
`STATUS: EM_ANDAMENTO`. A turn with no tag is blocked by the hook.

$ARGUMENTS
