#!/usr/bin/env bash
#
# dev-gate.sh — Stop hook. Impede declarar a tarefa "pronta" sem os dois gates.
# Recebe o payload do hook em stdin (JSON com transcript_path, stop_hook_active).
# Roda no HOST (sem Sail/Docker).
#
# Contrato (tag de status obrigatória): enquanto há tarefa ativa, TODA mensagem do
# assistente que encerra o turno deve terminar com uma das tags:
#   "STATUS: PRONTO"        -> declara a tarefa pronta (só emitido pelo /done, após os gates)
#   "STATUS: EM_ANDAMENTO"  -> qualquer outra parada (pergunta, aprovação de commit, etc.)
# Sem nenhuma tag, com tarefa ativa, o stop é bloqueado: declarar "pronto" em prosa
# (sem a tag) deixa de ser possível.
#
# Saídas:
#   exit 0  -> permite o stop (sem tarefa, EM_ANDAMENTO, ou PRONTO com os dois gates)
#   exit 2  -> bloqueia o stop e devolve a mensagem (stderr) ao agente

set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
STATE="$SCRIPT_DIR/dev-state.sh"
DONE_SENTINEL="STATUS: PRONTO"
WIP_SENTINEL="STATUS: EM_ANDAMENTO"

# Diretório da tarefa que ESTA sessão possui. Por padrão é o repo onde o hook está
# instalado. `DEV_TASK_DIR` permite que uma sessão aberta num repo trabalhe a tarefa
# de um worktree: é env de processo, então fica escopada à sessão e não atravessa
# para outra sessão do mesmo repo. Sem isso, o gate cobrava os gates da tarefa do
# repo enquanto o trabalho acontecia no worktree — validava a tarefa errada.
TASK_DIR="${DEV_TASK_DIR:-$(cd "$SCRIPT_DIR/../.." && pwd)}"

state() { CLAUDE_PROJECT_DIR="$TASK_DIR" "$STATE" "$@"; }

# Tarefas ativas nos OUTROS worktrees do repo. Existir mais de uma é o sinal de que
# o gate pode estar olhando para a errada.
other_active_tasks() {
  local wt
  git -C "$TASK_DIR" worktree list --porcelain 2>/dev/null |
    awk '/^worktree /{print $2}' |
    while read -r wt; do
      [ "$wt" = "$TASK_DIR" ] && continue
      local_status="$(CLAUDE_PROJECT_DIR="$wt" "$STATE" get status 2>/dev/null)"
      case "$local_status" in
        ""|idle|done) continue ;;
      esac
      printf '  - %s\n    em %s\n' \
        "$(CLAUDE_PROJECT_DIR="$wt" "$STATE" get title 2>/dev/null)" "$wt"
    done
}

# Bloco de contexto: qual tarefa o gate está cobrando, e quais outras estão vivas.
gate_context() {
  printf 'Tarefa cobrada: %s\n' "$(state get title)"
  printf 'Estado lido em: %s\n' "$(state path)"

  local others
  others="$(other_active_tasks)"
  if [ -n "$others" ]; then
    printf '\nOutras tarefas ativas em worktrees deste repo:\n%s\n' "$others"
    printf 'Se a tarefa que você trabalhou é uma dessas, o gate está olhando para a\n'
    printf 'errada: rode o /done numa sessão aberta naquele diretório, ou abra a sessão\n'
    printf 'com DEV_TASK_DIR=<diretório> para que o hook cobre a tarefa certa.\n'
  fi
}

INPUT="$(cat)"

# Extrai campos do payload do hook (jq, fallback python3).
read_payload_field() {
  local field="$1"
  if command -v jq >/dev/null 2>&1; then
    printf '%s' "$INPUT" | jq -r --arg f "$field" '.[$f] // empty'
  else
    printf '%s' "$INPUT" | python3 -c 'import json,sys; print(json.load(sys.stdin).get(sys.argv[1],"") or "")' "$field"
  fi
}

stop_hook_active="$(read_payload_field stop_hook_active)"
transcript_path="$(read_payload_field transcript_path)"

# Evita loop infinito: se já estamos continuando por causa de um Stop hook, libera.
if [ "$stop_hook_active" = "true" ]; then
  exit 0
fi

status="$(state get status)"

# Sem tarefa ativa -> não interfere em conversa normal.
case "$status" in
  ""|"idle"|"done") exit 0 ;;
esac

# Lê a última mensagem de texto do assistente no transcript (JSONL).
last_assistant_text() {
  local path="$1"
  [ -n "$path" ] && [ -f "$path" ] || { printf ''; return 0; }
  python3 - "$path" <<'PY'
import json, sys
path = sys.argv[1]
last = ""
with open(path, errors="ignore") as f:
    for line in f:
        line = line.strip()
        if not line:
            continue
        try:
            obj = json.loads(line)
        except ValueError:
            continue
        if obj.get("type") != "assistant":
            continue
        msg = obj.get("message", {})
        content = msg.get("content", "")
        if isinstance(content, str):
            text = content
        elif isinstance(content, list):
            text = "".join(
                b.get("text", "") for b in content
                if isinstance(b, dict) and b.get("type") == "text"
            )
        else:
            text = ""
        if text.strip():
            last = text
print(last)
PY
}

assistant_text="$(last_assistant_text "$transcript_path")"

# Caminho 1: declarou PRONTO -> exige os dois gates.
case "$assistant_text" in
  *"$DONE_SENTINEL"*)
    review_pass="$(state get review_pass)"
    qa_pass="$(state get qa_pass)"

    if [ "$review_pass" = "true" ] && [ "$qa_pass" = "true" ]; then
      state set status done
      exit 0
    fi

    missing=""
    [ "$review_pass" = "true" ] || missing="$missing review_pass"
    [ "$qa_pass" = "true" ] || missing="$missing qa_pass"

    cat >&2 <<EOF
BLOQUEADO: você emitiu "$DONE_SENTINEL" mas a tarefa ainda não passou pelos gates obrigatórios.
Gates pendentes:$missing

Não é possível declarar a tarefa pronta. Próximos passos:
  - review_pass pendente  -> rode /review (review final do diff inteiro)
  - qa_pass pendente      -> rode /qa (suíte completa + casos de erro)
Só rode /done quando ambos forem true. Não declare "pronto" fora desse fluxo.

$(gate_context)
EOF
    exit 2
    ;;
esac

# Caminho 2: declarou EM_ANDAMENTO -> parada normal no meio do trabalho.
case "$assistant_text" in
  *"$WIP_SENTINEL"*) exit 0 ;;
esac

# Caminho 3: tarefa ativa SEM nenhuma tag de status -> bloqueia.
# Isso impede declarar "pronto" em prosa sem a tag (a omissão é detectável).
cat >&2 <<EOF
BLOQUEADO: há uma tarefa de desenvolvimento ativa e sua mensagem não terminou com uma tag de status.
Toda mensagem que encerra o turno deve terminar com exatamente uma das tags:
  - "$WIP_SENTINEL"  -> se ainda está trabalhando ou aguardando o humano (perguntas, aprovação de commit, etc.)
  - "$DONE_SENTINEL"        -> SOMENTE via /done, após review_pass=true E qa_pass=true

Se a tarefa não acabou, encerre com "$WIP_SENTINEL". Não declare a tarefa pronta fora do /done.

$(gate_context)
EOF
exit 2
