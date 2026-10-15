#!/usr/bin/env bash
# Restaura o Postgres da VPS a partir do bucket de backup:
#   restore.sh --identity <arquivo> [<dump>] [--confirm <dump>]
#
# O dump vem criptografado pelo backup.sh. <arquivo> é a identidade do age (a chave privada de backup),
# que não mora na VPS: copie para cá só para restaurar e apague depois. Sem <dump>, usa o mais recente.
# Antes de pegar o lock, pede que se digite o nome do banco (até 5 minutos); fora de um terminal, só
# segue com --confirm e o nome exato do dump que vai restaurar.
#
#   1. baixa, descriptografa e confere que o pg_restore lê o dump;
#   2. restaura num banco à parte (<banco>_restore), com o app no ar: falhou aqui, a produção não mudou;
#   3. para app e worker, troca os bancos por rename e sobe de novo o que estava rodando. O banco que
#      estava em uso fica como <banco>_antes_restore, para voltar atrás; o _antes_restore de um restore
#      anterior só é apagado depois que a troca dá certo.
#
# Roda sob o lock das publicações: nenhum deploy nem backup no meio.
#
# Saída: 0 restaurado; 1 erro inesperado; 2 uso ou confirmação recusada; 3 lock; 4 download, identidade
# que não abre o dump ou dump ilegível; 5 restauração no banco à parte falhou (produção intacta); 6 a
# troca dos bancos falhou.
set -euo pipefail

# shellcheck source-path=SCRIPTDIR
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

readonly BACKUP_REMOTE=luxclin-backup:
readonly DUMP_NAME_PATTERN='^luxclin-[0-9]{8}T[0-9]{6}Z\.dump\.age$'
readonly APP_SERVICES=(app worker)
readonly CONFIRM_TIMEOUT=300

usage() {
    printf 'uso: %s --identity <arquivo> [<dump>] [--confirm <dump>]\n' "$(basename "$0")" >&2
    exit 2
}

psql_admin() {
    docker compose exec -T -e PGOPTIONS='-c client_min_messages=warning' pgsql \
        psql -X -q -v ON_ERROR_STOP=1 -U "$DB_USER" -d postgres "$@" -v db="$DB_NAME" \
        -v tmp="$DB_NAME"_restore -v pre="$DB_NAME"_antes_restore -v old="$DB_NAME"_antes_restore_anterior
}

latest_dump() {
    rclone lsf --files-only --include 'luxclin-*.dump.age' "$BACKUP_REMOTE" | sort | tail -n 1
}

confirm() {
    local answer replaced=

    if [[ $(psql_admin -At <<< "SELECT count(*) FROM pg_database WHERE datname = :'pre';") == 1 ]]; then
        replaced="; o ${DB_NAME}_antes_restore de agora é apagado depois da troca"
    fi
    log "restaurar $DUMP no banco $DB_NAME; o banco atual vira ${DB_NAME}_antes_restore$replaced"
    if [[ -n $CONFIRMED ]]; then
        [[ $CONFIRMED == "$DUMP" ]] || die 2 "--confirm $CONFIRMED não é o dump que seria restaurado ($DUMP)"
        return 0
    fi
    [[ -t 0 ]] || die 2 "sem terminal para confirmar; repita com --confirm $DUMP"

    printf 'Isto substitui o banco %s pelo conteúdo de %s%s.\nDigite o nome do banco para seguir: ' \
        "$DB_NAME" "$DUMP" "$replaced" >&2
    read -r -t "$CONFIRM_TIMEOUT" answer \
        || die 2 "sem resposta (prazo de ${CONFIRM_TIMEOUT}s ou terminal fechado); nada foi alterado"
    [[ $answer == "$DB_NAME" ]] || die 2 "confirmação recusada; nada foi alterado"
}

restart_stopped() {
    if ((${#STOPPED[@]} > 0)); then
        docker compose start "${STOPPED[@]}" || log "ERRO: ${STOPPED[*]} não voltaram; suba com docker compose start"
    fi
}

# O _antes_restore anterior sai do caminho por rename e só é apagado com a troca feita. Se um rename
# falha no meio, cada banco volta ao nome que tinha: a aplicação nunca fica sem banco.
swap_databases() {
    if psql_admin <<'SQL'; then
SELECT EXISTS (SELECT 1 FROM pg_database WHERE datname = :'db') AS has_db \gset
SELECT EXISTS (SELECT 1 FROM pg_database WHERE datname = :'pre') AS has_pre \gset
DROP DATABASE IF EXISTS :"old";
\if :has_pre
ALTER DATABASE :"pre" RENAME TO :"old";
\endif
\if :has_db
SELECT count(pg_terminate_backend(pid)) AS terminated FROM pg_stat_activity WHERE datname = :'db' AND pid <> pg_backend_pid() \gset
ALTER DATABASE :"db" RENAME TO :"pre";
\endif
ALTER DATABASE :"tmp" RENAME TO :"db";
SQL
        psql_admin <<< 'DROP DATABASE IF EXISTS :"old";' \
            || log "ERRO: troca feita, mas ${DB_NAME}_antes_restore_anterior não foi apagado"
        return 0
    fi

    psql_admin <<'SQL' || true
SELECT NOT EXISTS (SELECT 1 FROM pg_database WHERE datname = :'db')
    AND EXISTS (SELECT 1 FROM pg_database WHERE datname = :'pre') AS put_back \gset
\if :put_back
ALTER DATABASE :"pre" RENAME TO :"db";
\endif
SELECT NOT EXISTS (SELECT 1 FROM pg_database WHERE datname = :'pre')
    AND EXISTS (SELECT 1 FROM pg_database WHERE datname = :'old') AS keep_old \gset
\if :keep_old
ALTER DATABASE :"old" RENAME TO :"pre";
\endif
SQL
    return 1
}

main() {
    LOG_SCOPE=restore
    DUMP=
    CONFIRMED=
    IDENTITY=
    STOPPED=()
    while (($# > 0)); do
        case $1 in
            --confirm | --identity)
                [[ $# -ge 2 && -n $2 ]] || usage
                if [[ $1 == --confirm ]]; then CONFIRMED=$2; else IDENTITY=$2; fi
                shift 2
                ;;
            -*) usage ;;
            *)
                [[ -z $DUMP ]] || usage
                DUMP=$1
                shift
                ;;
        esac
    done
    [[ -n $IDENTITY ]] || die 2 "falta --identity: a chave privada do age que abre o dump"
    [[ -f $IDENTITY && -r $IDENTITY ]] || die 2 "a identidade $IDENTITY não existe ou não é legível"
    IDENTITY=$(realpath "$IDENTITY")

    use_stack
    if [[ -z $DUMP ]]; then
        DUMP=$(latest_dump) || die 4 "não foi possível listar o bucket de backup"
        [[ -n $DUMP ]] || die 4 "o bucket de backup não tem dump"
    fi
    [[ $DUMP =~ $DUMP_NAME_PATTERN ]] || die 2 "nome de dump inválido: $DUMP"

    DB_NAME=$(docker compose exec -T pgsql printenv POSTGRES_DB) || die 4 "o pgsql não está no ar"
    DB_USER=$(docker compose exec -T pgsql printenv POSTGRES_USER)
    confirm
    acquire_lock

    local work plain
    work=$(mktemp -d)
    plain=$work/${DUMP%.age}
    # shellcheck disable=SC2064 # o caminho é fixado agora
    trap "rm -rf '$work'; restart_stopped" EXIT

    # O copyto de um nome que não existe no bucket sai 0 sem criar o arquivo.
    rclone copyto "$BACKUP_REMOTE$DUMP" "$work/$DUMP" || die 4 "download de $DUMP falhou"
    [[ -s $work/$DUMP ]] || die 4 "$DUMP não está no bucket de backup"
    age -d -i "$IDENTITY" -o "$plain" "$work/$DUMP" || die 4 "a identidade $IDENTITY não abre $DUMP"
    docker compose exec -T pgsql pg_restore --list < "$plain" > /dev/null \
        || die 4 "$DUMP não é um dump legível pelo pg_restore"

    log "restaurando $DUMP em ${DB_NAME}_restore"
    psql_admin <<'SQL' || die 5 "não foi possível criar ${DB_NAME}_restore; produção intacta"
DROP DATABASE IF EXISTS :"tmp";
CREATE DATABASE :"tmp" TEMPLATE template0;
SQL
    if ! docker compose exec -T pgsql pg_restore -U "$DB_USER" -d "$DB_NAME"_restore --no-owner --exit-on-error \
        --single-transaction < "$plain"; then
        psql_admin <<< 'DROP DATABASE IF EXISTS :"tmp";' || true
        die 5 "pg_restore falhou; produção intacta"
    fi

    mapfile -t STOPPED < <(docker compose ps --status running --services "${APP_SERVICES[@]}")
    if ((${#STOPPED[@]} > 0)); then
        log "parando ${STOPPED[*]}"
        docker compose stop "${STOPPED[@]}"
    fi
    swap_databases || die 6 "a troca dos bancos falhou; $DB_NAME e ${DB_NAME}_antes_restore continuam os de antes"
    restart_stopped
    STOPPED=()

    log "restaurado: $DUMP em $DB_NAME; o anterior ficou em ${DB_NAME}_antes_restore"
}

main "$@"; exit
