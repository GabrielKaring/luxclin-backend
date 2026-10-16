# shellcheck shell=bash
# Comum aos scripts de deploy/. Rodam na VPS, com deploy/ ao lado do docker-compose.prod.yml.

DEPLOY_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
readonly DEPLOY_DIR
readonly DEPLOY_LOG="$DEPLOY_DIR/deploy.log"
readonly DEPLOY_LOCK="$DEPLOY_DIR/.deploy.lock"

# Chaves que só a publicação escreve: o secret do .env não as conhece. O write-env.sh as mantém, o
# use_stack as tira da sessão e o bootstrap.sh semeia as *_TAG.
# shellcheck disable=SC2034 # lida pelos scripts que carregam este arquivo
readonly MANAGED_KEYS=(BACKEND_TAG FRONTEND_TAG ML_TAG SENTRY_RELEASE)

log() {
    printf '%s [%s] %s\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "${LOG_SCOPE:-deploy}" "$*" | tee -a "$DEPLOY_LOG" >&2
}

die() {
    local code=$1
    shift
    log "ERRO: $*"
    exit "$code"
}

# Todo script que fala com a pilha roda do DEPLOY_DIR, contra o compose de produção. A tag sai do
# .env: uma *_TAG herdada da sessão venceria a interpolação.
use_stack() {
    cd "$DEPLOY_DIR" || die 1 "sem acesso a $DEPLOY_DIR"
    [[ -f .env ]] || die 2 "$DEPLOY_DIR/.env não existe"
    export COMPOSE_FILE=${COMPOSE_FILE:-docker-compose.prod.yml}
    unset "${MANAGED_KEYS[@]}"
}

# Um lock só para tudo o que mexe na pilha (publicação, backup, restore, limpeza de imagens,
# recriação): todos dependem do mesmo .env, dos mesmos containers e do mesmo banco.
acquire_lock() {
    local timeout=${DEPLOY_LOCK_TIMEOUT:-900}

    exec 9> "$DEPLOY_LOCK"
    if flock -n 9; then
        return 0
    fi

    log "outra publicação em andamento; aguardando até ${timeout}s"
    flock -w "$timeout" 9 || die 3 "o lock não foi liberado em ${timeout}s"
    log "lock obtido"
}

# Última ocorrência vence, como na interpolação do Compose.
env_get() {
    local file=$1 key=$2

    [[ -f $file ]] || return 0
    awk -v key="$key" 'index($0, key "=") == 1 { value = substr($0, length(key) + 2) } END { print value }' "$file"
}

# env_set <arquivo> CHAVE=valor...: troca a linha de cada chave (ou acrescenta no fim) e mantém o resto.
# A troca é um rename no mesmo diretório, então quem lê o arquivo vê a versão antiga ou a nova inteira.
env_set() {
    local file=$1 tmp
    shift

    tmp=$(mktemp "$file.XXXXXX")
    if ! awk -v assignments="$(printf '%s\n' "$@")" '
        BEGIN {
            n = split(assignments, pairs, "\n")
            for (i = 1; i <= n; i++) {
                if (pairs[i] == "") continue
                key = substr(pairs[i], 1, index(pairs[i], "=") - 1)
                order[++count] = key
                line[key] = pairs[i]
            }
        }
        {
            for (key in line) {
                if (index($0, key "=") == 1) {
                    if (!(key in written)) print line[key]
                    written[key] = 1
                    next
                }
            }
            print
        }
        END {
            for (i = 1; i <= count; i++) if (!(order[i] in written)) print line[order[i]]
        }' "$file" > "$tmp"; then
        rm -f "$tmp"
        return 1
    fi

    chmod --reference="$file" "$tmp"
    mv -f "$tmp" "$file"
}

# Copia para <destino> as chaves da publicação que <origem> tem preenchidas; KEPT_KEYS diz quais.
keep_managed_keys() {
    local from=$1 to=$2 key value kept=()

    for key in "${MANAGED_KEYS[@]}"; do
        value=$(env_get "$from" "$key")
        if [[ -n $value ]]; then
            kept+=("$key=$value")
        fi
    done
    if ((${#kept[@]} > 0)); then
        env_set "$to" "${kept[@]}"
    fi
    # shellcheck disable=SC2034 # lida pelo write-env.sh
    KEPT_KEYS=("${kept[@]%%=*}")
}

# <arquivo>.prev é a config que estava publicada quando o write-env.sh trocou o arquivo. A publicação
# seguinte decide: se publicar, apaga; se não publicar, volta a ela.
restore_published_env() {
    local file=$1 tmp

    [[ -f $file.prev ]] || return 0
    tmp=$(mktemp "$file.XXXXXX")
    cp "$file.prev" "$tmp"
    keep_managed_keys "$file" "$tmp"
    chmod 600 "$tmp"
    mv -f "$tmp" "$file"
    rm -f "$file.prev"
    log "$(basename "$file") de volta à config publicada"
}
