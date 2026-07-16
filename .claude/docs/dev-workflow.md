# Assisted Development Workflow — Luxclin API

A **mandatory** development ritual: no task is "done" without passing through separate **review** and **QA**.
Clear division of labor: the **Main Agent implements production code only**; the **QA Agent writes and runs all
the tests**; the **Reviewer** reviews (read-only); the **human reviews the diff and commits every checkpoint
manually**. Delivery is incremental via **checkpoints** — review, approve and commit every checkpoint.
Completion is locked by a **Stop hook**: it is only "done" with `review_pass=true` **AND** `qa_pass=true`.

## Flow map

```
/plan (native plan mode) ──► human approval ──► /implement
                                                  │
                                        checkpoint list ──► human approval (HARD STOP)
                                                  │
                              ┌───────────────────┴───────────────────────────┐
                              │  PER CHECKPOINT (loop):                        │
                              │   reset-gates                                  │
                              │   Main Agent implements PRODUCTION CODE (no tests)
                              │   → /review (working tree) ────────────────────┼─FAIL─► /fix → /review (re)
                              │   → /qa: QA WRITES tests + runs suite ─────────┼─FAIL─► /fix (reset gates) → /review → /qa
                              │   → agent SUGGESTS commit msg (no git)         │
                              │   → HUMAN reviews diff + commits manually      │
                              │   → record checkpoint (only on explicit go)    │
                              └───────────────────┬───────────────────────────┘
                                                  ▼ (all checkpoints done)
                                          FINAL /review (git diff develop...HEAD) ──FAIL──► /fix ──┐
                                                  │ PASS                                          │
                                                  ▼                                               │
                                          /qa final (QA runs ALL feature tests) ──FAIL──► /fix ───┘ (reset gates → /review → /qa)
                                                  │ PASS
                                                  ▼
                                          /done ──(dev-finish.sh requires review_pass && qa_pass)──► summary (integration is the human's; no git)
```

The lock: the **Stop hook** (`dev-gate.sh`) prevents stopping as "done" (sentinel `STATUS: PRONTO`)
while `review_pass` and `qa_pass` are not **both** `true` — and, via the mandatory status tag below,
prevents claiming "done" in prose without the sentinel at all.

## Roles

| Role | Responsibility | Can edit? |
|---|---|---|
| **Main Agent** | understands, plans, implements **production code only** (no tests, no test runs), fixes production code (`/implement`, `/fix`) | Production code (`app/`…) — **no tests, no git** |
| **Reviewer Agent** | `code-reviewer` subagent — bugs, scope drift, architecture/convention breaks | **No** (read-only tools) |
| **QA Agent** | `qa-tester` subagent — **writes** the tests (spec-driven rigor) and **runs** the suite; validates error/edge cases | **Tests only** (`tests/`) — never production code |
| **Human** | approves the plan and the checkpoint list, **reviews the diff and commits every checkpoint manually**, decides integration, decides exceptions | — |

The **Reviewer** guarantee "does not implement" is **technical**: its `tools` frontmatter has no `Edit`/`Write`.
The **QA Agent** has `Edit`/`Write` (it authors tests), so its "no production code" boundary is a **convention**
(write only under `tests/`), reinforced by the code being reviewed separately by the read-only Reviewer. The
**Main Agent never runs git** — it only suggests commit messages; the human commits.

## Commands (`.claude/commands/`)

| Command | Role |
|---|---|
| `/implement` | breaks into checkpoints (human approves the list first); per checkpoint: reset-gates → implement **code only** → `/review` → `/qa` → suggest commit msg → **human commits** → record |
| `/review` | dispatches `code-reviewer`. `checkpoint` mode (working tree) or `final` (`develop...HEAD`). Records `review_pass` |
| `/fix` | fixes **production code** review/QA findings (root cause first); **resets the gates**; no tests, no git; instructs re-`/review` → `/qa` |
| `/qa` | precondition `review_pass=true`; dispatches `qa-tester`, which **writes** the tests and runs the suite. Records `qa_pass` |
| `/done` | runs `dev-finish.sh` (refuses without both gates); final summary + sentinel `STATUS: PRONTO`; never touches or suggests git — integration is the human's |

## State — single source of truth

- **File:** `.claude/state/dev-task.json` (**gitignored** — per work session).
- **Schema:** `{ id, title, status, review_pass, qa_pass, checkpoints: [{n, desc, commit}], updated_at }`.
- `status ∈ { idle, planning, implementing, review_pending, qa_pending, finalizing, done }`.
- Managed **only** by `.claude/scripts/dev-state.sh` (used by commands **and** the hook).

## Scripts (`.claude/scripts/`, run on the HOST — no Sail/Docker)

- `dev-state.sh` — get/set the state (`jq` with `python3` fallback). Subcommands: `init`, `get`, `set`,
  `add-checkpoint`, `reset-gates`, `path`.
- `dev-finish.sh` — `/done` exit gate: refuses ("BLOQUEADO", non-zero exit) without both gates; otherwise `status=done`.
- `dev-gate.sh` — Stop hook. Reads the payload from stdin; no active task or no sentinel → `exit 0`; with
  `STATUS: PRONTO` but incomplete gates → `exit 2` (blocks and returns the task); with both `true` → `exit 0` + `done`.

> The subagents (Reviewer/QA) use **Sail** to run tests (`composer test` / `sail test`). Only the
> scripts/hook run directly on the host.

## The hard lock (Stop hook)

Configured in `.claude/settings.json` (`hooks.Stop` → `dev-gate.sh`). **Mandatory status tag:** while a
task is active, **every** assistant turn that yields to the human must end with exactly one tag:

- `STATUS: PRONTO` — declares the task done. Emitted **only** by `/done`, and only after both gates pass.
- `STATUS: EM_ANDAMENTO` — every other stop (question, suggesting a commit message, mid-work pause).

The hook decides on the last assistant message:

| Last message (task active) | Hook |
|---|---|
| `STATUS: PRONTO` + both gates `true` | `exit 0`, marks `status=done` |
| `STATUS: PRONTO` + a gate missing | `exit 2` — blocked, returns to `/review`/`/qa` |
| `STATUS: EM_ANDAMENTO` | `exit 0` — normal pause |
| **no tag at all** | `exit 2` — blocked: a tag is required |

Requiring a tag on every turn is what closes the loophole: "done" can no longer be claimed in prose, because
the **absence** of a tag is itself detectable and blocked.

**Known limitation (be honest):** a Stop hook cannot loop forever — on the immediate re-stop the hook receives
`stop_hook_active=true` and lets the turn through to avoid an infinite loop. So enforcement is **one hard nudge
per chain**, not an infinite wall. Combined with the human approving every commit/merge, this makes skipping
the ritual visible and corrected, rather than silent.

## Commit rule

Respects the **no-autonomous-commit** policy — and goes further: the agent **never runs any git write command**
(not even `git add`). Per checkpoint, once `/review` and `/qa` pass, the agent **suggests a commit message**
(pt-BR, small and focused, **never with a `Co-Authored-By`/AI footer**); the **human reviews the diff and
commits manually** (adjusting the message as needed), then reports back so the flow continues. Integration
(merge/PR) is likewise the human's — `/done` only prints the summary.
