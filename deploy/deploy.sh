#!/usr/bin/env bash
# Publica um serviço na VPS: deploy.sh <backend|web|ml> <tag> [--registry-user <usuário>]
#
#   1. pull da imagem nova (com --registry-user, o token do registry chega pela entrada padrão);
#   2. só no backend, migrate --force, billing:catalog-sync e failed-jobs:scrub-pii em containers
#      efêmeros da imagem nova; o sync e o filtro que falham só avisam (::warning:: no stdout, que o job
#      do Actions mostra); quando o compose mudou, esses containers também entram na rede internal
#      (deploy/topology-transition.compose.yml), onde o banco da topologia anterior ainda pode estar;
#   3. grava a tag no .env e recria o serviço (o backend recria app, worker e reverb juntos); no
#      backend, se o docker-compose.prod.yml mudou desde o carimbo da topologia, recria a pilha inteira
#      uma vez no lugar disso (redes, endereços e serviços novos só entram assim), depois de um nginx -t
#      sem rede, que roda antes do migrate e, reprovado, desiste com 9 sem tocar em nada;
#   4. espera o health check pela rede interna; sem 2xx ou 3xx no prazo, faz o rollback;
#   5. publicado o backend, grava os carimbos da topologia e do nginx se a pilha inteira subiu;
#      ml:build-features --stale-only num container efêmero da tag nova, que rematerializa a feature
#      store da clínica cuja data vigente está noutra feature_version; a falha só avisa, como a do sync;
#   6. publicado o backend, recria o nginx se a config dele mudou desde o carimbo da última recriação.
#
# Publicar é trocar a tag e a config juntas. O write-env.sh deixa a config publicada em
# <arquivo>.prev (.env no backend, web.env e ml.env nos outros); a nova já está no lugar porque o
# migrate e a interpolação do Compose leem o arquivo. Sem publicar (saídas 2 depois do lock, 4, 5, 6,
# 7 e 9), o arquivo volta ao .prev e a tag à anterior; publicado, o .prev é apagado.
#
# Migration não é desfeita no rollback: a imagem anterior precisa rodar sobre o schema novo. Toda
# migration é aditiva (coluna nova anulável ou com default, tabela nova); remover ou renomear é feito
# em duas publicações, primeiro o código que para de usar, depois a migration que remove.
#
# Saída: 0 publicado; 1 erro inesperado (o set -e, por exemplo ao gravar o .env: o estado pode ter
# ficado no meio); 2 uso; 3 lock; 4 login ou pull; 5 migration; 6 health falhou e o rollback respondeu;
# 7 health falhou e não houve rollback que respondesse; 8 publicado, mas o nginx não foi recriado ou o
# carimbo da config dele não foi gravado; 9 nginx -t reprovado na publicação que muda o compose, sem nada
# recriado e com tag e config publicadas. O rollback de uma subida da pilha inteira sobe a pilha inteira de
# novo na tag anterior, na topologia nova; sem o carimbo, a próxima publicação a recria de novo.
#
# Variáveis: DEPLOY_HEALTH_TIMEOUT (60), DEPLOY_HEALTH_INTERVAL (3), DEPLOY_LOCK_TIMEOUT (900) e,
# só para ensaio fora da VPS, DEPLOY_REGISTRY (ghcr.io), COMPOSE_FILE e COMPOSE_PROJECT_NAME.
set -euo pipefail

# shellcheck source-path=SCRIPTDIR
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

# O nginx guarda o endereço de app e web por esse tempo; a espera precisa passar dele.
readonly NGINX_RESOLVER_TTL=10
readonly TAG_PATTERN='^[A-Za-z0-9_][A-Za-z0-9_.-]{0,127}$'

usage() {
    printf 'uso: %s <backend|web|ml> <tag> [--registry-user <usuário>]\n' "$(basename "$0")" >&2
    exit 2
}

health_probe() {
    local curl_opts=(curl -sS -o /dev/null -w '%{http_code}' --max-time 5)

    case $SERVICE in
        backend)
            docker compose exec -T nginx "${curl_opts[@]}" http://127.0.0.1:8080/api/health
            ;;
        web)
            # shellcheck disable=SC2016 # o APP_DOMAIN é o do container do nginx
            docker compose exec -T nginx sh -c '"$@" -k --resolve "$APP_DOMAIN:443:127.0.0.1" "https://$APP_DOMAIN/"' \
                sh "${curl_opts[@]}"
            ;;
        ml)
            docker compose exec -T nginx "${curl_opts[@]}" http://ml:8001/health
            ;;
    esac
}

wait_health() {
    local deadline=$((SECONDS + HEALTH_TIMEOUT)) code

    while true; do
        code=$(health_probe 2> /dev/null) || true
        if [[ $code =~ ^[23][0-9][0-9]$ ]]; then
            log "health $code"
            return 0
        fi
        if ((SECONDS >= deadline)); then
            log "health sem 2xx nem 3xx em ${HEALTH_TIMEOUT}s (última resposta: ${code:-nenhuma})"
            return 1
        fi
        sleep "$HEALTH_INTERVAL"
    done
}

# A credencial do pipeline vale só para este pull, num DOCKER_CONFIG descartável: a credencial de
# pull da VPS, no ~/.docker do usuário de deploy, continua lá para o rollback e para o que roda à mão.
registry_login() {
    local token

    token=$(cat)
    [[ -n $token ]] || abort 2 "--registry-user sem token na entrada padrão"
    # Cancelamento do job ou queda do SSH (HUP, INT, TERM) também passam pelo EXIT, que apaga a credencial.
    trap 'rm -rf "$PULL_CONFIG"' EXIT
    trap 'exit 129' HUP
    trap 'exit 130' INT
    trap 'exit 143' TERM
    PULL_CONFIG=$(mktemp -d)
    if ! printf '%s' "$token" | DOCKER_CONFIG=$PULL_CONFIG docker login "$REGISTRY" --username "$REGISTRY_USER" \
        --password-stdin > /dev/null; then
        rm -rf "$PULL_CONFIG"
        abort 4 "login em $REGISTRY recusado"
    fi
}

registry_logout() {
    if [[ -n $PULL_CONFIG ]]; then
        DOCKER_CONFIG=$PULL_CONFIG docker logout "$REGISTRY" > /dev/null || true
        rm -rf "$PULL_CONFIG"
        PULL_CONFIG=
    fi
}

# O rollback não desfaz a migration: rodando antes do up, o sync deixa o catálogo com produto no gateway
# mesmo que esta imagem reprove no health. Rodar de novo é seguro, e a falha não impede a publicação.
sync_catalog() {
    log "billing:catalog-sync"
    if ! env "${EPHEMERAL_ENV[@]}" docker compose run --rm --no-deps -T app php artisan billing:catalog-sync; then
        log "AVISO: billing:catalog-sync falhou; checkout de preço sem produto no gateway responde 503 até um sync passar"
        printf '::warning title=Catálogo de preços::%s\n' \
            "billing:catalog-sync falhou no deploy de $TAG; rode-o na VPS e confira os preços ativos (docs/deploy.md, seção 14.4)"
    fi
}

scrub_failed_jobs() {
    log "failed-jobs:scrub-pii"
    if ! env "${EPHEMERAL_ENV[@]}" docker compose run --rm --no-deps -T app php artisan failed-jobs:scrub-pii; then
        log "AVISO: failed-jobs:scrub-pii falhou; linhas antigas do failed_jobs podem guardar dado pessoal na coluna exception"
        printf '::warning title=failed_jobs::%s\n' \
            "failed-jobs:scrub-pii falhou no deploy de $TAG; rode-o na VPS (docs/deploy.md, seção 14.4)"
    fi
}

# Sem rollback e sem mudar a saída: a aplicação já está publicada, e a materialização das 03:10 grava a
# versão atual de qualquer jeito. Só depois do health: com rollback, a tag anterior serviria a versão nova.
rematerialize_features() {
    log "ml:build-features --stale-only"
    if ! docker compose run --rm --no-deps -T app php artisan ml:build-features --stale-only; then
        log "AVISO: ml:build-features --stale-only falhou; se parou antes de gravar, o ML recusa as sequências da clínica ainda na feature_version anterior até a materialização passar; se acusou completude abaixo do mínimo, a versão atual já foi gravada"
        printf '::warning title=Feature store::%s\n' \
            "ml:build-features --stale-only falhou no deploy de $TAG; leia a saída dele no job e, se parou antes de gravar, rode-o na VPS (docs/deploy.md, seção 14.4)"
    fi
}

# Sem rollback e sem mudar a saída: a pilha já está publicada. O nginx foi recriado junto com a config
# atual, e o carimbo dele evita recriá-lo de novo; sem um dos carimbos, a próxima publicação refaz o passo.
stamp_topology() {
    if printf '%s\n' "$TOPOLOGY_HASH" > "$TOPOLOGY_STAMP"; then
        log "carimbo da topologia gravado"
    else
        log "AVISO: o carimbo $TOPOLOGY_STAMP não foi gravado; a próxima publicação recria a pilha inteira de novo"
    fi
    if printf '%s\n' "$NGINX_HASH" > "$NGINX_STAMP"; then
        log "carimbo da config do nginx gravado com a pilha"
    else
        log "AVISO: o carimbo $NGINX_STAMP não foi gravado; a próxima publicação recria o nginx"
    fi
}

# Sem rollback: a aplicação já está publicada. Sem carimbo gravado, a próxima publicação recria de novo.
refresh_nginx() {
    local code=0 message

    if ! nginx_config_changed; then
        log "config do nginx igual à do carimbo; nginx não recriado"
        return 0
    fi
    log "config do nginx mudou; recriando o nginx"
    recreate_service nginx || code=$?
    case $code in
        0) return 0 ;;
        6) message="$TAG publicada e nginx recriado, mas o carimbo não foi gravado; a próxima publicação recria o nginx de novo" ;;
        *) message="$TAG publicada, mas o nginx não foi recriado com a config nova; o carimbo não foi gravado" ;;
    esac
    printf '::error title=nginx::%s\n' "$message; veja o deploy.log (docs/deploy.md, seção 14.4)"
    die 8 "$message"
}

# Desiste sem ter publicado: a config volta à publicada; a tag no .env ainda é a anterior.
abort() {
    restore_published_env "$ENV_FILE"
    die "$@"
}

rollback() {
    local config_changed=false

    if [[ -f $ENV_FILE.prev ]]; then
        config_changed=true
    fi
    if [[ -z $PREVIOUS_TAG || $PREVIOUS_TAG == "$TAG" ]] && ! $config_changed; then
        die 7 "$SERVICE $TAG fora do ar, sem outra tag nem outra config para voltar"
    fi

    restore_published_env "$ENV_FILE"
    # Tag vazia no .env derruba a interpolação do Compose inteiro: sem anterior, volta só a config.
    if [[ -n $PREVIOUS_TAG ]]; then
        log "rollback de $SERVICE para $PREVIOUS_TAG com a config publicada"
        env_set .env "$TAG_KEY=$PREVIOUS_TAG" "${PREVIOUS_EXTRA[@]}"
    else
        log "rollback de $SERVICE só da config: não há tag anterior"
    fi
    if docker compose "${ROLLBACK_UP[@]}" && wait_health; then
        die 6 "$SERVICE $TAG reprovou no health; de volta em ${PREVIOUS_TAG:-$TAG com a config publicada}"
    fi
    die 7 "$SERVICE $TAG reprovou no health e o rollback para ${PREVIOUS_TAG:-a config publicada} também"
}

main() {
    [[ $# -eq 2 || ($# -eq 4 && $3 == --registry-user && -n $4) ]] || usage
    SERVICE=$1
    TAG=$2
    REGISTRY_USER=${4:-}
    REGISTRY=${DEPLOY_REGISTRY:-ghcr.io}
    PULL_CONFIG=

    case $SERVICE in
        backend) SERVICES=(app worker reverb) TAG_KEY=BACKEND_TAG ENV_FILE=.env ;;
        web) SERVICES=(web) TAG_KEY=FRONTEND_TAG ENV_FILE=web.env ;;
        ml) SERVICES=(ml) TAG_KEY=ML_TAG ENV_FILE=ml.env ;;
        *) usage ;;
    esac
    LOG_SCOPE=$SERVICE
    [[ $TAG =~ $TAG_PATTERN ]] || die 2 "tag inválida"
    LOG_SCOPE="$SERVICE $TAG"

    HEALTH_TIMEOUT=${DEPLOY_HEALTH_TIMEOUT:-60}
    HEALTH_INTERVAL=${DEPLOY_HEALTH_INTERVAL:-3}
    ((HEALTH_TIMEOUT > NGINX_RESOLVER_TTL)) || die 2 "DEPLOY_HEALTH_TIMEOUT precisa passar de ${NGINX_RESOLVER_TTL}s"

    use_stack

    acquire_lock

    PREVIOUS_TAG=$(env_get .env "$TAG_KEY")
    local extra=()
    PREVIOUS_EXTRA=()
    if [[ $SERVICE == backend ]]; then
        extra=("SENTRY_RELEASE=$TAG")
        PREVIOUS_EXTRA=("SENTRY_RELEASE=$(env_get .env SENTRY_RELEASE)")
    fi
    log "início; tag anterior: ${PREVIOUS_TAG:-nenhuma}"

    if [[ -n $REGISTRY_USER ]]; then
        registry_login
    fi
    if ! env "$TAG_KEY=$TAG" ${PULL_CONFIG:+"DOCKER_CONFIG=$PULL_CONFIG"} docker compose pull "${SERVICES[@]}"; then
        registry_logout
        abort 4 "pull falhou; tag e config continuam as publicadas"
    fi
    registry_logout

    local up=(up -d --no-deps "${SERVICES[@]}")
    ROLLBACK_UP=("${up[@]}")
    TOPOLOGY_HASH=
    EPHEMERAL_ENV=("$TAG_KEY=$TAG")
    if [[ $SERVICE == backend ]] && compose_topology_changed; then
        TOPOLOGY_HASH=$(compose_topology_hash)
        NGINX_HASH=$(nginx_config_hash)
        # Forçada: sem ela, o nginx cuja definição no compose não mudou ficaria com o template antigo.
        up=(up -d --wait --force-recreate)
        nginx_config_valid || abort 9 "nginx -t reprovou com a topologia nova; nada foi recriado, tag e config continuam as publicadas"
        # O nginx e o resto já estão na topologia nova: voltar só os três os deixaria sem caminho até o app.
        ROLLBACK_UP=(up -d --wait)
        EPHEMERAL_ENV+=("COMPOSE_FILE=$COMPOSE_FILE:deploy/topology-transition.compose.yml")
    fi

    if [[ $SERVICE == backend ]]; then
        log "migrate --force"
        env "${EPHEMERAL_ENV[@]}" docker compose run --rm --no-deps -T app migrate \
            || abort 5 "migration falhou; containers, tag e config continuam os publicados"
        sync_catalog
        scrub_failed_jobs
    fi

    env_set .env "$TAG_KEY=$TAG" "${extra[@]}"
    if [[ -n $TOPOLOGY_HASH ]]; then
        log "$TAG_KEY=$TAG gravada; o compose mudou desde o carimbo da topologia, recriando a pilha inteira"
    else
        log "$TAG_KEY=$TAG gravada; recriando ${SERVICES[*]}"
    fi
    if docker compose "${up[@]}" && wait_health; then
        rm -f "$ENV_FILE.prev"
        log "publicado"
        if [[ $SERVICE == backend ]]; then
            if [[ -n $TOPOLOGY_HASH ]]; then
                stamp_topology
            fi
            rematerialize_features
            refresh_nginx
        fi
        return 0
    fi
    rollback
}

# Na mesma linha: o bash lê o script aos poucos, e a próxima publicação pode reescrevê-lo durante esta.
main "$@"; exit
