#!/usr/bin/env bash
#
# dev-finish.sh — porta de saída do /done.
# Recusa (saída ≠ 0, mensagem "BLOQUEADO") se review_pass ou qa_pass não forem true.
# Caso liberado, marca status=done e sai 0. Roda no HOST (sem Sail/Docker).

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
STATE="$SCRIPT_DIR/dev-state.sh"

review_pass="$("$STATE" get review_pass)"
qa_pass="$("$STATE" get qa_pass)"
status="$("$STATE" get status)"

if [ -z "$status" ] || [ "$status" = "idle" ]; then
  echo "BLOQUEADO: não há tarefa de desenvolvimento ativa. Rode /implement primeiro." >&2
  exit 1
fi

missing=""
[ "$review_pass" = "true" ] || missing="$missing review_pass"
[ "$qa_pass" = "true" ] || missing="$missing qa_pass"

if [ -n "$missing" ]; then
  echo "BLOQUEADO: a tarefa não pode ser concluída — gates pendentes:$missing" >&2
  echo "Volte para /review (review_pass) e/ou /qa (qa_pass) antes de /done." >&2
  exit 1
fi

"$STATE" set status done
echo "LIBERADO: review_pass=true e qa_pass=true. status=done."
exit 0
