#!/usr/bin/env bash
# Backup do Postgres da VPS: backup.sh, sem argumentos, pelo cron do host (deploy/maintenance.cron).
#
#   1. pg_dump em formato custom de dentro do container do pgsql e conferência com pg_restore --list,
#      as duas sob o lock das publicações;
#   2. criptografa com age para as chaves públicas de backup.age-recipients (gravado pelo bootstrap.sh).
#      A chave privada não fica na VPS: o dump em claro nunca sai daqui, e sem destinatário não há envio;
#   3. envia o .age ao bucket de backup pelo remote luxclin-backup do rclone, que o bootstrap.sh configura
#      com um token só desse bucket, separado do bucket clínico;
#   4. só depois do envio, apaga do bucket os dumps com mais de BACKUP_RETENTION_DAYS dias.
#
# Retenção de 30 dias: cobre um defeito de dado notado semanas depois, e limita a 30 dias o tempo em
# que um dado eliminado no sistema (titular que pediu exclusão, teste gratuito vencido) sobrevive no
# backup. A limpeza só roda depois de um envio que deu certo: backup parado não esvazia o bucket.
#
# Nenhum segredo passa por argumento: o pg_dump usa o socket local do container, o rclone lê a
# credencial do próprio arquivo de configuração e o age só recebe chave pública.
#
# Saída: 0 enviado; 1 erro inesperado; 2 uso ou sem destinatário do age; 3 lock; 4 dump, conferência
# ou criptografia; 5 envio; 6 enviado, mas a limpeza falhou.
set -euo pipefail

# shellcheck source-path=SCRIPTDIR
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

readonly BACKUP_REMOTE=luxclin-backup:
readonly BACKUP_PATTERN='luxclin-*.dump*'
readonly RECIPIENTS_FILE="$DEPLOY_DIR/backup.age-recipients"

main() {
    LOG_SCOPE=backup
    local retention=${BACKUP_RETENTION_DAYS:-30} name work

    [[ $# -eq 0 ]] || die 2 "uso: $(basename "$0")"
    [[ $retention =~ ^[1-9][0-9]*$ ]] || die 2 "BACKUP_RETENTION_DAYS precisa ser um número de dias"
    grep -q '^age1' "$RECIPIENTS_FILE" 2> /dev/null \
        || die 2 "$RECIPIENTS_FILE sem chave pública do age; o dump não é enviado em claro"
    use_stack

    name="luxclin-$(date -u +%Y%m%dT%H%M%SZ).dump"
    work=$(mktemp -d)
    # shellcheck disable=SC2064 # o caminho é fixado agora
    trap "rm -rf '$work'" EXIT

    acquire_lock
    log "pg_dump em $name"
    # shellcheck disable=SC2016 # usuário e banco são os do container do pgsql
    docker compose exec -T pgsql sh -c 'pg_dump -U "$POSTGRES_USER" -d "$POSTGRES_DB" -Fc' > "$work/$name" \
        || die 4 "pg_dump falhou; nada foi enviado"
    if ! docker compose exec -T pgsql pg_restore --list < "$work/$name" > /dev/null; then
        if [[ -z $(docker compose ps --status running -q pgsql) ]]; then
            die 4 "o pgsql saiu do ar antes da conferência do dump; nada foi enviado"
        fi
        die 4 "o dump gerado não é legível pelo pg_restore; nada foi enviado"
    fi
    exec 9>&-

    age -R "$RECIPIENTS_FILE" -o "$work/$name.age" "$work/$name" || die 4 "o age não criptografou o dump; nada foi enviado"
    rm -f "$work/$name"

    rclone copyto "$work/$name.age" "$BACKUP_REMOTE$name.age" || die 5 "envio de $name.age ao bucket de backup falhou"
    log "enviado: $name.age ($(stat -c %s "$work/$name.age") bytes)"

    rclone delete --min-age "${retention}d" --include "$BACKUP_PATTERN" "$BACKUP_REMOTE" \
        || die 6 "$name.age enviado, mas a limpeza dos dumps com mais de ${retention} dias falhou"
}

main "$@"; exit
