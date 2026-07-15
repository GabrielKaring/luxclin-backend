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

status="$("$STATE" get status)"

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
    review_pass="$("$STATE" get review_pass)"
    qa_pass="$("$STATE" get qa_pass)"

    if [ "$review_pass" = "true" ] && [ "$qa_pass" = "true" ]; then
      "$STATE" set status done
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
EOF
exit 2
