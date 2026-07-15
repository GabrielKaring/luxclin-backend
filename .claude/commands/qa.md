---
description: Dispatches the qa-tester subagent — WRITES the tests (spec-driven rigor) and runs the suite. Precondition review_pass=true. Records qa_pass. Does not write production code.
argument-hint: "[checkpoint <n> | final]  (default: checkpoint)"
---

# /qa — mandatory QA (QA Agent)

Dispatches the **`qa-tester`** subagent. QA **writes the tests** (in `tests/` only — never production code)
and **runs** the suite. Test authoring is entirely QA's job; the Main Agent writes no tests.

## Idioma (OBRIGATÓRIO)

Sua comunicação com o desenvolvedor é sempre em **pt-BR**. As tags de status são literais.

## Precondition

`review_pass` must be `true` (the code review passed for this checkpoint / final). Check:

```bash
.claude/scripts/dev-state.sh get review_pass
```

If it is not `true`, **stop** and instruct running `/review` before `/qa`.

## Modes

- **`checkpoint`** (default) — QA writes and runs **this checkpoint's** tests.
- **`final`** — QA runs **all** the feature tests (regression) to confirm nothing broke before `/done`.

## Steps

1. **Dispatch the `qa-tester` subagent** (Agent tool, `subagent_type: qa-tester`), passing in the prompt:
   - The mode (`checkpoint`/`final`), what changed (summary + touched files/endpoints), and the behaviors to
     cover. QA **writes** the missing tests (happy/failure/weird, with expectations derived from the spec —
     not from the implementation), runs the Pest suite via Sail, and records `qa_pass` via `dev-state.sh`.
2. **Act on the verdict:**
   - **PASS** → checkpoint mode: proceed to suggest the commit (step 5 of `/implement`); final mode: proceed to `/done`.
   - **FAIL** (a test fails, exposing a real bug in production code) → run **`/fix`** (you, Main Agent, fix the
     **code** only). This resets the gates → re-run `/review` → `/qa` (QA adjusts/adds tests and re-runs).

## Completion contract

Do not emit `STATUS: PRONTO` here — only `/done`, after `review_pass=true` AND `qa_pass=true`.
When you yield to the human after QA, end the turn with `STATUS: EM_ANDAMENTO` (the task is not done yet).

$ARGUMENTS
