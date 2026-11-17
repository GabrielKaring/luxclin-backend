# shellcheck shell=bash
# Comum aos scripts de deploy/. Rodam na VPS, com deploy/ ao lado do docker-compose.prod.yml.

DEPLOY_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
readonly DEPLOY_DIR
readonly DEPLOY_LOG="$DEPLOY_DIR/deploy.log"
readonly DEPLOY_LOCK="$DEPLOY_DIR/.deploy.lock"
# Hash da config com que o nginx no ar foi criado; gravado só quando ele fica de pé.
readonly NGINX_STAMP="$DEPLOY_DIR/.nginx-config.sha256"
# Hash do docker-compose.prod.yml com que a pilha inteira subiu; gravado só depois do health.
readonly TOPOLOGY_STAMP="$DEPLOY_DIR/.compose-topology.sha256"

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

# O que o container do nginx lê na criação: o template, os snippets montados pela pasta e os domínios
# que o Compose interpola do .env. Roda do DEPLOY_DIR (use_stack).
nginx_config_hash() {
    local LC_ALL=C file

    {
        for file in docker/nginx/templates/default.conf.template docker/nginx/snippets/*; do
            [[ -f $file ]] || continue
            sha256sum "$file"
        done
        printf 'APP_DOMAIN=%s\nAPI_DOMAIN=%s\n' "$(env_get .env APP_DOMAIN)" "$(env_get .env API_DOMAIN)"
    } | sha256sum | cut -d ' ' -f 1
}

nginx_config_changed() {
    [[ ! -f $NGINX_STAMP || $(< "$NGINX_STAMP") != "$(nginx_config_hash)" ]]
}

# Roda do DEPLOY_DIR (use_stack), como o hash do nginx.
compose_topology_hash() {
    sha256sum docker-compose.prod.yml | cut -d ' ' -f 1
}

compose_topology_changed() {
    [[ ! -f $TOPOLOGY_STAMP || $(< "$TOPOLOGY_STAMP") != "$(compose_topology_hash)" ]]
}

# nginx -t num container sem rede: com as redes do serviço, ele pediria o endereço fixo que o nginx no ar
# ocupa, e o Docker recusa com "Address already in use".
nginx_config_valid() {
    COMPOSE_FILE="$COMPOSE_FILE:deploy/nginx-check.compose.yml" docker compose run --rm --no-deps -T nginx nginx -t
}

# recreate_service <nginx|pgsql|redis>, sem pegar o lock: quem chama já o tem. Devolve o código em vez
# de sair, porque o deploy.sh traduz a falha para a saída dele: 4 configuração reprovada (o que está no
# ar não é tocado), 5 o serviço não ficou de pé, 6 o nginx recriado e de pé sem o carimbo gravado, 1 o
# resto. Chamada em condição, o set -e não vale aqui dentro: cada passo confere o próprio retorno.
recreate_service() {
    local service=$1 hash=

    case $service in
        nginx)
            if ! hash=$(nginx_config_hash); then
                log "ERRO: não foi possível calcular o hash da config do nginx; o nginx no ar não foi tocado"
                return 1
            fi
            if ! nginx_config_valid; then
                log "ERRO: nginx -t reprovou; o nginx no ar não foi tocado"
                return 4
            fi
            ;;
        pgsql)
            # O postgres -C lê o arquivo inteiro e para no primeiro valor inválido; o cluster é descartável.
            # shellcheck disable=SC2016 # roda no container
            if ! docker compose run --rm --no-deps -T --entrypoint gosu pgsql postgres sh -c \
                'initdb -D /tmp/check > /dev/null 2>&1 && postgres -D /tmp/check -c config_file="$1" -C max_connections > /dev/null' \
                sh /etc/postgresql/postgresql.conf; then
                log "ERRO: o postgresql.conf foi reprovado; o pgsql no ar não foi tocado"
                return 4
            fi
            ;;
        redis) ;;
        *) return 1 ;;
    esac

    log "recriando $service"
    if ! docker compose up -d --no-deps --force-recreate --wait "$service"; then
        log "ERRO: $service não ficou de pé"
        return 5
    fi
    if [[ $service == nginx ]]; then
        if ! printf '%s\n' "$hash" > "$NGINX_STAMP"; then
            log "ERRO: nginx recriado e de pé, mas o carimbo $NGINX_STAMP não foi gravado"
            return 6
        fi
    fi
    log "$service de pé"
}
