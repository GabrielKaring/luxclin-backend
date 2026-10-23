#!/usr/bin/env bash
# Recria um serviço de infraestrutura da VPS: recreate.sh <nginx|pgsql|redis>
#
# O deploy.sh só recria app, worker, reverb, web e ml. Mudança em docker/nginx, no postgresql.conf ou na
# definição desses serviços no compose só vale depois de rodar isto. A configuração do nginx e a do
# Postgres são conferidas antes, num container à parte: reprovada, o que está no ar continua.
# O pgsql e o redis ficam fora do ar por alguns segundos, e as requisições desse intervalo falham.
#
# Saída: 0 recriado e de pé; 1 erro inesperado; 2 uso; 3 lock; 4 configuração reprovada;
# 5 o serviço não ficou de pé.
set -euo pipefail

# shellcheck source-path=SCRIPTDIR
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

main() {
    [[ $# -eq 1 ]] || {
        printf 'uso: %s <nginx|pgsql|redis>\n' "$(basename "$0")" >&2
        exit 2
    }
    local service=$1
    LOG_SCOPE="recreate $service"
    case $service in
        nginx | pgsql | redis) ;;
        *) die 2 "serviço fora da lista" ;;
    esac

    use_stack
    acquire_lock

    case $service in
        nginx)
            docker compose run --rm --no-deps -T nginx nginx -t || die 4 "nginx -t reprovou; o nginx no ar não foi tocado"
            ;;
        pgsql)
            # O postgres -C lê o arquivo inteiro e para no primeiro valor inválido; o cluster é descartável.
            # shellcheck disable=SC2016 # roda no container
            docker compose run --rm --no-deps -T --entrypoint gosu pgsql postgres sh -c \
                'initdb -D /tmp/check > /dev/null 2>&1 && postgres -D /tmp/check -c config_file="$1" -C max_connections > /dev/null' \
                sh /etc/postgresql/postgresql.conf || die 4 "o postgresql.conf foi reprovado; o pgsql no ar não foi tocado"
            ;;
        redis) ;;
    esac

    log "recriando"
    docker compose up -d --no-deps --force-recreate --wait "$service" || die 5 "$service não ficou de pé"
    log "de pé"
}

main "$@"; exit
