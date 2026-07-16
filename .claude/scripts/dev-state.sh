#!/usr/bin/env bash
#
# dev-state.sh — fonte única de leitura/escrita do estado da tarefa de desenvolvimento.
# Usado pelos slash commands e pelo Stop hook (dev-gate.sh). Roda no HOST (sem Sail/Docker).
#
# Subcomandos:
#   init <title>                  cria/zera a tarefa (status=implementing, gates=false)
#   get <campo>                   imprime o valor de um campo de topo (ex.: status, review_pass)
#   set <campo> <valor>           define um campo de topo; bool aceita true/false
#   add-checkpoint <n> <desc> <commit>   anexa um checkpoint ao array
#   reset-gates                   review_pass=false e qa_pass=false
#   path                          imprime o caminho do arquivo de estado
#
# Estado: <repo>/.claude/state/dev-task.json (gitignored, por sessão de trabalho).

set -euo pipefail

resolve_state_file() {
  local root
  if [ -n "${CLAUDE_PROJECT_DIR:-}" ]; then
    root="$CLAUDE_PROJECT_DIR"
  else
    root="$(git rev-parse --show-toplevel 2>/dev/null || pwd)"
  fi
  printf '%s/.claude/state/dev-task.json' "$root"
}

STATE_FILE="$(resolve_state_file)"

have_jq() { command -v jq >/dev/null 2>&1; }

now_iso() { date -u +%Y-%m-%dT%H:%M:%SZ; }

ensure_dir() { mkdir -p "$(dirname "$STATE_FILE")"; }

default_json() {
  cat <<'JSON'
{
  "id": "",
  "title": "",
  "status": "idle",
  "review_pass": false,
  "qa_pass": false,
  "checkpoints": [],
  "updated_at": ""
}
JSON
}

ensure_file() {
  ensure_dir
  if [ ! -f "$STATE_FILE" ]; then
    default_json >"$STATE_FILE"
  fi
}

# ---- python fallback (sem jq) -------------------------------------------------

py_get() {
  python3 - "$STATE_FILE" "$1" <<'PY'
import json, sys
path, field = sys.argv[1], sys.argv[2]
try:
    with open(path) as f:
        data = json.load(f)
except FileNotFoundError:
    print("")
    sys.exit(0)
val = data.get(field, "")
if isinstance(val, bool):
    print("true" if val else "false")
elif val is None:
    print("")
else:
    print(val if isinstance(val, str) else json.dumps(val))
PY
}

py_set() {
  python3 - "$STATE_FILE" "$1" "$2" "$(now_iso)" <<'PY'
import json, sys
path, field, raw, ts = sys.argv[1], sys.argv[2], sys.argv[3], sys.argv[4]
with open(path) as f:
    data = json.load(f)
if raw == "true":
    value = True
elif raw == "false":
    value = False
else:
    value = raw
data[field] = value
data["updated_at"] = ts
with open(path, "w") as f:
    json.dump(data, f, indent=2)
    f.write("\n")
PY
}

py_init() {
  python3 - "$STATE_FILE" "$1" "$(now_iso)" <<'PY'
import json, sys, uuid
path, title, ts = sys.argv[1], sys.argv[2], sys.argv[3]
data = {
    "id": str(uuid.uuid4()),
    "title": title,
    "status": "implementing",
    "review_pass": False,
    "qa_pass": False,
    "checkpoints": [],
    "updated_at": ts,
}
with open(path, "w") as f:
    json.dump(data, f, indent=2)
    f.write("\n")
PY
}

py_add_checkpoint() {
  python3 - "$STATE_FILE" "$1" "$2" "$3" "$(now_iso)" <<'PY'
import json, sys
path, n, desc, commit, ts = sys.argv[1:6]
with open(path) as f:
    data = json.load(f)
data.setdefault("checkpoints", []).append({"n": int(n), "desc": desc, "commit": commit})
data["updated_at"] = ts
with open(path, "w") as f:
    json.dump(data, f, indent=2)
    f.write("\n")
PY
}

py_reset_gates() {
  python3 - "$STATE_FILE" "$(now_iso)" <<'PY'
import json, sys
path, ts = sys.argv[1], sys.argv[2]
with open(path) as f:
    data = json.load(f)
data["review_pass"] = False
data["qa_pass"] = False
data["updated_at"] = ts
with open(path, "w") as f:
    json.dump(data, f, indent=2)
    f.write("\n")
PY
}

# ---- comandos -----------------------------------------------------------------

cmd_init() {
  local title="${1:-}"
  ensure_dir
  if have_jq; then
    jq -n --arg id "$(uuidgen 2>/dev/null || python3 -c 'import uuid;print(uuid.uuid4())')" \
          --arg title "$title" --arg ts "$(now_iso)" \
      '{id:$id, title:$title, status:"implementing", review_pass:false, qa_pass:false, checkpoints:[], updated_at:$ts}' \
      >"$STATE_FILE"
  else
    py_init "$title"
  fi
}

cmd_get() {
  local field="${1:?campo obrigatório}"
  if [ ! -f "$STATE_FILE" ]; then
    printf ''
    return 0
  fi
  if have_jq; then
    jq -r --arg f "$field" 'if has($f) then (.[$f] | if type=="boolean" then (if . then "true" else "false" end) else tostring end) else "" end' "$STATE_FILE"
  else
    py_get "$field"
  fi
}

cmd_set() {
  local field="${1:?campo obrigatório}" value="${2:?valor obrigatório}"
  ensure_file
  if have_jq; then
    local tmp
    tmp="$(mktemp)"
    if [ "$value" = "true" ] || [ "$value" = "false" ]; then
      jq --arg f "$field" --argjson v "$value" --arg ts "$(now_iso)" \
        '.[$f]=$v | .updated_at=$ts' "$STATE_FILE" >"$tmp"
    else
      jq --arg f "$field" --arg v "$value" --arg ts "$(now_iso)" \
        '.[$f]=$v | .updated_at=$ts' "$STATE_FILE" >"$tmp"
    fi
    mv "$tmp" "$STATE_FILE"
  else
    py_set "$field" "$value"
  fi
}

cmd_add_checkpoint() {
  local n="${1:?n obrigatório}" desc="${2:?desc obrigatório}" commit="${3:-}"
  ensure_file
  if have_jq; then
    local tmp
    tmp="$(mktemp)"
    jq --argjson n "$n" --arg desc "$desc" --arg commit "$commit" --arg ts "$(now_iso)" \
      '.checkpoints += [{n:$n, desc:$desc, commit:$commit}] | .updated_at=$ts' \
      "$STATE_FILE" >"$tmp"
    mv "$tmp" "$STATE_FILE"
  else
    py_add_checkpoint "$n" "$desc" "$commit"
  fi
}

cmd_reset_gates() {
  ensure_file
  if have_jq; then
    local tmp
    tmp="$(mktemp)"
    jq --arg ts "$(now_iso)" '.review_pass=false | .qa_pass=false | .updated_at=$ts' \
      "$STATE_FILE" >"$tmp"
    mv "$tmp" "$STATE_FILE"
  else
    py_reset_gates
  fi
}

main() {
  local sub="${1:-}"
  shift || true
  case "$sub" in
    init)           cmd_init "$@" ;;
    get)            cmd_get "$@" ;;
    set)            cmd_set "$@" ;;
    add-checkpoint) cmd_add_checkpoint "$@" ;;
    reset-gates)    cmd_reset_gates ;;
    path)           printf '%s\n' "$STATE_FILE" ;;
    *)
      echo "uso: dev-state.sh {init|get|set|add-checkpoint|reset-gates|path} [args]" >&2
      exit 64
      ;;
  esac
}

main "$@"
