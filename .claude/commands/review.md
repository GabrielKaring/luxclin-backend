---
description: Dispatches the code-reviewer subagent (bugs/scope/architecture). Checkpoint mode (during /implement), docs mode (Markdown-only diff: checks the text against the code, not code quality) or final mode (whole diff). Records review_pass. Does not implement.
argument-hint: "[checkpoint <n> | docs | final]  (default: final)"
---

# /review — mandatory review (Reviewer Agent)

Dispatches the **`code-reviewer`** subagent (read-only — fixes nothing). **You (Main Agent) do not review or
fix here** — you only prepare the context, dispatch the reviewer, and act on the verdict.

## Idioma (OBRIGATÓRIO)

Sua comunicação com o desenvolvedor é sempre em **pt-BR**. As tags de status são literais.

## Modes

- **`checkpoint <n>`** — review focused on this checkpoint. The commit happens **after** the review, so the
  reviewer looks at the **uncommitted working tree** (the code the Main Agent just implemented, since the last
  checkpoint commit). Use `git status`/`git diff` of the working tree.
- **`docs`** — for a checkpoint whose diff is **only** `*.md` and no executable file. It is **not** a code
  review: there is no architecture, no bug and no scope drift to look for in prose. What it checks is
  whether the text **tells the truth about the code**, which is the failure mode documentation actually has:
  every verifiable claim (command, flag, path, default value, observed behavior) confirmed against the
  source or run in the environment; links and file paths that resolve; no contradiction with another
  document or with a neighbouring paragraph; and nothing that belongs to another task's scope. It is fast —
  no suite, no `pint`.
- **`final`** (default) — comprehensive review of the whole feature diff against the base branch:
  `git diff develop...HEAD` **+** working tree. Features branch off **`develop`**, so the base is `develop`
  (three-dot = merge-base, so the diff shows only what this branch introduced).

## Steps

1. **Get the refs** for the diff per the mode:
   ```bash
   BASE_SHA=$(git merge-base develop HEAD)   # final mode (equivalent to develop...HEAD)
   HEAD_SHA=$(git rev-parse HEAD)
   ```
   (In checkpoint mode, there is no new commit yet — point the reviewer at the working tree.)
2. **Dispatch the `code-reviewer` subagent** (Agent tool, `subagent_type: code-reviewer`), passing in the prompt:
   - **Mode:** `checkpoint` (working tree) or `final` (`develop...HEAD` + working tree).
   - **Base/Head** (refs) and the instruction to include the working tree.
   - **Description/requirements:** what the checkpoint/task should do.
   The reviewer reads `CLAUDE.md` and the project skill, evaluates, and records `review_pass` via `dev-state.sh`.
In **`docs`** mode, the dispatch prompt must hand the reviewer the claims to verify, and the verdict feeds
the same `review_pass` gate. `/qa` does **not** run after it — see `/qa`.

3. **Act on the verdict** (verify technically, don't agree for the sake of it):
   - **PASS** → proceed to `/qa` (checkpoint: QA writes+runs this checkpoint's tests; final: QA regression).
   - **FAIL** → run **`/fix`** to address the findings; then re-run `/review` → `/qa`.

## Notes

- The completion gate considers the latest **review + QA**. Any change via `/fix` resets both gates.
- Do not emit `STATUS: PRONTO` here — only `/done` declares the task done, after both gates. When you yield
  to the human after a review, end the turn with `STATUS: EM_ANDAMENTO`.

$ARGUMENTS
