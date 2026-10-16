#!/usr/bin/env bash
# Limpa imagens antigas da VPS: prune-images.sh, sem argumentos, pelo cron do host (deploy/maintenance.cron).
#
# De cada imagem do compose de produção, ficam a tag em uso e a mais recente entre as outras, que é a
# do rollback à mão (o deploy.sh volta à tag que estava no ar, e essa é a em uso). As demais tags do
# mesmo repositório saem, e depois as camadas sem tag. Imagem fora do compose não é tocada.
#
# Roda sob o lock das publicações: a imagem que um deploy acabou de baixar ainda não tem container,
# e um prune no meio dele a apagaria.
#
# Saída: 0 limpo; 1 erro inesperado; 2 uso (argumento passado); 3 lock.
set -euo pipefail

# shellcheck source-path=SCRIPTDIR
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

prune_repository() {
    local repository=$1 current=$2 tag rollback=

    while read -r tag; do
        [[ $tag != "<none>" && $tag != "$current" ]] || continue
        if [[ -z $rollback ]]; then
            rollback=$tag
            continue
        fi
        if docker image rm "$repository:$tag" > /dev/null; then
            log "removida $repository:$tag"
        else
            log "ERRO: $repository:$tag não saiu (em uso por algum container?)"
        fi
    done < <(docker image ls --format '{{.Tag}}' "$repository")
}

main() {
    LOG_SCOPE=prune
    local image

    [[ $# -eq 0 ]] || die 2 "uso: $(basename "$0")"
    use_stack
    acquire_lock

    while read -r image; do
        prune_repository "${image%:*}" "${image##*:}"
    done < <(docker compose --profile '*' config --images | sort -u)

    docker image prune -f > /dev/null
    log "imagens sem tag removidas"
}

main "$@"; exit
