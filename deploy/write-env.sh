#!/usr/bin/env bash
# Reescreve o .env de um serviço a partir da entrada padrão: write-env.sh <.env|web.env|ml.env>
# O conteúdo vem do secret do repositório. As chaves que a publicação grava (as *_TAG e o
# SENTRY_RELEASE) continuam com o valor do servidor; o resto passa a ser o do secret. A config
# anterior fica em <arquivo>.prev até o deploy.sh do serviço publicar ou desistir.
set -euo pipefail

# shellcheck source-path=SCRIPTDIR
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

main() {
    [[ $# -eq 1 ]] || {
        printf 'uso: %s <.env|web.env|ml.env> < conteúdo\n' "$(basename "$0")" >&2
        exit 2
    }
    LOG_SCOPE="env"
    case $1 in
        .env | web.env | ml.env) ;;
        *) die 2 "arquivo fora da lista" ;;
    esac
    LOG_SCOPE="env $1"

    local target="$DEPLOY_DIR/$1"

    acquire_lock

    TMP=$(mktemp "$target.XXXXXX")
    trap 'rm -f "$TMP"' EXIT
    tr -d '\r' > "$TMP"
    grep -q '[^[:space:]]' "$TMP" || die 2 "entrada vazia; $1 mantido"

    keep_managed_keys "$target" "$TMP"
    # Um .prev que já existe é de uma publicação que não chegou ao fim: ele, e não o arquivo atual,
    # é o que está publicado.
    if [[ -f $target && ! -f $target.prev ]]; then
        cp "$target" "$target.prev"
        chmod 600 "$target.prev"
    fi

    chmod 600 "$TMP"
    mv -f "$TMP" "$target"
    log "reescrito com $(wc -l < "$target") linhas; mantidas do servidor: ${KEPT_KEYS[*]}"
}

main "$@"; exit
