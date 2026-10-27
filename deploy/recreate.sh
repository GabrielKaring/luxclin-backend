#!/usr/bin/env bash
# Recria um serviço de infraestrutura da VPS: recreate.sh <nginx|pgsql|redis>
#
# O nginx o deploy.sh do backend já recria sozinho quando a config dele muda (recreate_service, em
# lib.sh); à mão, isto serve para o nginx fora de uma publicação e para o pgsql e o redis, que só mudam
# por aqui (postgresql.conf ou a definição deles no compose). A configuração do nginx e a do Postgres
# são conferidas antes, num container à parte: reprovada, o que está no ar continua. Recriado o nginx,
# o carimbo da config dele é gravado. O pgsql e o redis ficam fora do ar por alguns segundos, e as
# requisições desse intervalo falham.
#
# Saída: 0 recriado e de pé; 1 erro inesperado; 2 uso; 3 lock; 4 configuração reprovada;
# 5 o serviço não ficou de pé; 6 nginx recriado e de pé, mas o carimbo da config não foi gravado.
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

    recreate_service "$service" || exit
}

main "$@"; exit
