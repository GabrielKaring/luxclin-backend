#!/usr/bin/env bash
# Prepara um Ubuntu 24.04 zerado para receber o primeiro deploy: bootstrap.sh <arquivo-de-configuração>
#
# Roda como root, de uma cópia do repositório levada à VPS (git archive). Pode ser repetido: cada passo
# confere o estado antes de mudar, e o que depende de algo de fora (DNS, primeiro login do operador)
# fica PENDENTE no resumo do fim, para a próxima rodada. Chaves: deploy/bootstrap.env.example.
#
# Deixa de pé o Postgres, o Redis e o nginx com o certificado: é o que o primeiro deploy.sh de cada
# serviço precisa encontrar (migration, health pelo nginx). App, worker, web e ml são do pipeline.
#
# O que fica em caminho que o usuário de deploy controla (a home dele, o DEPLOY_PATH) é lido e gravado
# como ele, nunca como root: um link plantado ali não leva o root a ler ou sobrescrever outro arquivo.
#
# Saída: 0 pronto (talvez com pendências); 1 erro inesperado; 2 configuração inválida; 3 lock das
# publicações ocupado; 4 pacote, credencial, certificado ou serviço recusado.
set -euo pipefail

# shellcheck source-path=SCRIPTDIR
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

# O lib.sh é desta cópia do repositório; o diretório da pilha é o DEPLOY_PATH da configuração.
readonly SOURCE_DIR=$DEPLOY_DIR
readonly STACK_FILES=(docker-compose.prod.yml deploy docker/nginx docker/postgres docker/certbot docker/scheduler)
readonly TAG_PLACEHOLDER=nao-publicada
readonly DOCKER_KEY_URL=https://download.docker.com/linux/ubuntu/gpg
readonly DOCKER_KEY_FINGERPRINT=9DC858229FC7DD38854AE2D88D81803C0EBFCD88
readonly SSHD_DROPIN=/etc/ssh/sshd_config.d/00-luxclin.conf
readonly CRON_FILE=/etc/cron.d/luxclin
readonly LOGROTATE_FILE=/etc/logrotate.d/luxclin
readonly OVERCOMMIT_SYSCTL=/etc/sysctl.d/60-luxclin-overcommit.conf
readonly BACKUP_REMOTE=luxclin-backup
readonly APT_OPTS=(-q -o DPkg::Lock::Timeout=300)
readonly LOCK_WAIT=300
# Diretórios do sistema: o DEPLOY_PATH não pode ser um deles nem ficar dentro dos que são do sistema.
readonly SYSTEM_DIRS_EXACT='^/(bin|boot|dev|etc|home|lib|lib32|lib64|libx32|media|mnt|opt|proc|root|run|sbin|snap|srv|sys|tmp|usr|var)?$'
readonly SYSTEM_DIRS_BELOW='^/(bin|boot|dev|etc|lib|lib32|lib64|libx32|proc|root|run|sbin|snap|sys|tmp|usr|var)/|^/home/[^/]+$'

PENDING=()
# Sem destino ou sem chave pública o backup.sh falharia toda noite: o cron dele só entra com os dois.
BACKUP_CONFIGURED=true

# O deploy.log é do usuário de deploy: este script, como root, escreve só na saída e no syslog.
log() {
    printf '%s [bootstrap] %s\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$*" >&2
    logger -t luxclin-bootstrap -- "$*" 2> /dev/null || true
}

pending() {
    PENDING+=("$*")
    log "PENDENTE: $*"
}

cfg() {
    local value
    value=$(env_get "$CONFIG" "$1")
    printf '%s' "${value:-${2:-}}"
}

require_cfg() {
    local value
    value=$(cfg "$1")
    [[ -n $value ]] || die 2 "$1 vazio em $CONFIG"
    printf '%s' "$value"
}

# Arquivo com segredo: dono root e sem leitura para grupo e outros.
require_private_file() {
    local file=$1 owner mode

    [[ -f $file ]] || die 2 "$file não existe"
    read -r owner mode < <(stat -c '%U %a' "$file")
    if [[ $owner != root ]] || (((8#$mode & 8#077) != 0)); then
        die 2 "$file precisa ser do root com modo 600"
    fi
}

as_deploy() {
    runuser -u "$DEPLOY_USER" -- env HOME="$DEPLOY_HOME" "$@"
}

read_as() {
    runuser -u "$1" -- cat "$2"
}

# write_as <usuário> <arquivo> <modo> < conteúdo: grava como o usuário, por rename no mesmo diretório.
write_as() {
    # shellcheck disable=SC2016 # expande no sh do usuário
    runuser -u "$1" -- sh -c 'umask 077 && mkdir -p "$(dirname "$1")" && tmp=$(mktemp "$1.XXXXXX") || exit 1
        cat > "$tmp" && chmod "$2" "$tmp" && mv -f "$tmp" "$1" || { rm -f "$tmp"; exit 1; }' sh "$2" "$3"
}

# Numa VPS recém-criada o cloud-init e o unattended-upgrades seguram o apt e o dpkg por minutos.
until_unlocked() {
    local deadline=$((SECONDS + LOCK_WAIT)) out

    until out=$("$@" 2>&1); do
        if [[ $out != *lock* ]] || ((SECONDS >= deadline)); then
            printf '%s\n' "$out" >&2
            return 1
        fi
        log "$1 esperando o lock do apt/dpkg, que outro processo segura"
        sleep 5
    done
}

compose() {
    as_deploy docker compose "$@"
}

valid_pubkey() {
    ssh-keygen -l -f /dev/stdin <<< "$1" > /dev/null 2>&1
}

check_system() {
    [[ $EUID -eq 0 ]] || die 2 "rode como root"
    # shellcheck source=/dev/null
    source /etc/os-release
    [[ $ID == ubuntu && $VERSION_ID == 24.04 ]] || die 2 "feito para Ubuntu 24.04; este é $PRETTY_NAME"
}

load_config() {
    require_private_file "$CONFIG"

    DEPLOY_USER=$(cfg DEPLOY_USER deploy)
    DEPLOY_PATH=$(cfg DEPLOY_PATH /opt/luxclin)
    OPERATOR_USER=$(require_cfg OPERATOR_USER)
    DEPLOY_PUBKEY=$(require_cfg DEPLOY_PUBKEY)
    OPERATOR_PUBKEY=$(require_cfg OPERATOR_PUBKEY)

    local user
    for user in "$DEPLOY_USER" "$OPERATOR_USER"; do
        [[ $user =~ ^[a-z_][a-z0-9_-]{0,31}$ && $user != root ]] || die 2 "nome de usuário inválido: $user"
    done
    [[ $DEPLOY_USER != "$OPERATOR_USER" ]] || die 2 "DEPLOY_USER e OPERATOR_USER precisam ser diferentes"
    [[ $DEPLOY_PATH =~ ^/[A-Za-z0-9._/-]+$ && /$DEPLOY_PATH/ != */../* && /$DEPLOY_PATH/ != */./* ]] \
        || die 2 "DEPLOY_PATH inválido: caminho absoluto sem . nem .."
    local path
    for path in "${DEPLOY_PATH%/}" "$(realpath -m "$DEPLOY_PATH")"; do
        if [[ $path =~ $SYSTEM_DIRS_EXACT || $path =~ $SYSTEM_DIRS_BELOW ]]; then
            die 2 "DEPLOY_PATH $DEPLOY_PATH é (ou resolve para) diretório do sistema: $path"
        fi
    done
}

install_packages() {
    log "pacotes do sistema"
    export DEBIAN_FRONTEND=noninteractive
    # Retoma um dpkg interrompido (queda no meio de uma instalação), que trava todo apt-get install.
    until_unlocked dpkg --configure -a || die 4 "dpkg --configure -a falhou"
    until_unlocked apt-get "${APT_OPTS[@]}" update || die 4 "apt-get update falhou"
    until_unlocked apt-get "${APT_OPTS[@]}" install -y ca-certificates curl gnupg ufw cron logrotate rclone age \
        openssh-server sudo || die 4 "a instalação dos pacotes do sistema falhou"
}

install_docker() {
    if [[ $(dpkg-query -W -f '${Status}' docker-ce 2> /dev/null) == *'ok installed' ]] && docker compose version > /dev/null; then
        log "docker: já instalado"
    else
        log "docker: repositório oficial"
        local key primaries
        key=$(mktemp)
        curl -fsSL "$DOCKER_KEY_URL" -o "$key"
        gpg --show-keys --with-colons "$key" > "$key.colons"
        # A impressão digital de cada chave primária: o arquivo precisa ter exatamente uma, a esperada.
        primaries=$(awk -F: '$1 == "pub" { want = 1; next } $1 == "fpr" && want { print $10; want = 0 }' "$key.colons")
        [[ $primaries == "$DOCKER_KEY_FINGERPRINT" ]] \
            || die 4 "o keyring do Docker não tem só a chave esperada: ${primaries//$'\n'/ }"
        install -d -m 755 /etc/apt/keyrings
        install -m 644 "$key" /etc/apt/keyrings/docker.asc
        rm -f "$key" "$key.colons"
        printf 'Types: deb\nURIs: https://download.docker.com/linux/ubuntu\nSuites: %s\nComponents: stable\nArchitectures: %s\nSigned-By: /etc/apt/keyrings/docker.asc\n' \
            "$VERSION_CODENAME" "$(dpkg --print-architecture)" > /etc/apt/sources.list.d/docker.sources
        until_unlocked apt-get "${APT_OPTS[@]}" update || die 4 "apt-get update falhou"
        until_unlocked apt-get "${APT_OPTS[@]}" install -y docker-ce docker-ce-cli containerd.io docker-buildx-plugin \
            docker-compose-plugin || die 4 "a instalação do Docker falhou"
    fi
    systemctl enable --now docker.service cron.service
}

setup_swap() {
    local size
    size=$(cfg SWAP_SIZE 2G)

    if [[ $size == 0 ]]; then
        log "swap: desligado na configuração"
        return 0
    fi
    if [[ -n $(swapon --show --noheadings) ]]; then
        log "swap: já há swap ativo"
        return 0
    fi
    log "swap: /swapfile de $size"
    if [[ ! -f /swapfile ]]; then
        fallocate -l "$size" /swapfile
        chmod 600 /swapfile
        mkswap /swapfile > /dev/null
    fi
    swapon /swapfile
    grep -q '^/swapfile ' /etc/fstab || printf '/swapfile none swap sw 0 0\n' >> /etc/fstab
    # Swap é para não matar processo num pico de memória, não para ser usado no dia a dia.
    printf 'vm.swappiness = 10\n' > /etc/sysctl.d/60-luxclin-swap.conf
    sysctl -q -p /etc/sysctl.d/60-luxclin-swap.conf
}

# Sem overcommit, o fork do Redis para gravar em disco (snapshot e reescrita do AOF) pode falhar com a
# memória apertada.
setup_overcommit() {
    log "overcommit: vm.overcommit_memory = 1"
    printf 'vm.overcommit_memory = 1\n' > "$OVERCOMMIT_SYSCTL"
    sysctl -q -p "$OVERCOMMIT_SYSCTL"
}

ensure_user() {
    id -u "$1" > /dev/null 2>&1 || useradd --create-home --shell /bin/bash "$1"
}

# replace deixa só a chave dada; append acrescenta se faltar e mantém as outras.
install_key() {
    local user=$1 key=$2 mode=$3 file current

    file=$(getent passwd "$user" | cut -d: -f6)/.ssh/authorized_keys
    current=$(read_as "$user" "$file" 2> /dev/null) || current=
    if [[ $mode == replace ]]; then
        if [[ $current != "$key" ]]; then
            printf '%s\n' "$key" | write_as "$user" "$file" 600 || die 4 "não foi possível gravar $file como $user"
        fi
    elif ! grep -qxF -- "$key" <<< "$current"; then
        printf '%s\n%s\n' "$current" "$key" | sed '/^$/d' | write_as "$user" "$file" 600 \
            || die 4 "não foi possível gravar $file como $user"
    fi
}

setup_users() {
    valid_pubkey "$DEPLOY_PUBKEY" || die 2 "DEPLOY_PUBKEY não é uma chave pública"
    valid_pubkey "$OPERATOR_PUBKEY" || die 2 "OPERATOR_PUBKEY não é uma chave pública"
    log "usuários $DEPLOY_USER e $OPERATOR_USER"
    ensure_user "$DEPLOY_USER"
    usermod -aG docker "$DEPLOY_USER"
    install_key "$DEPLOY_USER" "$DEPLOY_PUBKEY" replace
    DEPLOY_HOME=$(getent passwd "$DEPLOY_USER" | cut -d: -f6)

    ensure_user "$OPERATOR_USER"
    usermod -aG sudo "$OPERATOR_USER"
    install_key "$OPERATOR_USER" "$OPERATOR_PUBKEY" append
    local sudoers=/etc/sudoers.d/90-luxclin-operator tmp
    tmp=$(mktemp)
    printf '%s ALL=(ALL) NOPASSWD:ALL\n' "$OPERATOR_USER" > "$tmp"
    visudo -cqf "$tmp" || die 2 "regra de sudo inválida para $OPERATOR_USER"
    install -m 440 "$tmp" "$sudoers"
    rm -f "$tmp"
}

# Uma entrada no log do sshd com a impressão digital da chave prova que o operador entra sem senha.
# Sem grep -q nos pipes: com pipefail, o grep que para no primeiro achado derruba quem escreve (SIGPIPE).
operator_logged_in_with_key() {
    local fingerprint accepted
    fingerprint=$(ssh-keygen -l -f /dev/stdin <<< "$OPERATOR_PUBKEY" | awk '{ print $2 }')
    accepted=$({
        journalctl -q --no-pager -t sshd -t sshd-session 2> /dev/null || true
        cat /var/log/auth.log 2> /dev/null || true
    } | grep -F "Accepted publickey for $OPERATOR_USER " || true)
    [[ -n $fingerprint && $accepted == *"$fingerprint"* ]]
}

harden_ssh() {
    local wanted
    wanted=$'PermitRootLogin no\nPasswordAuthentication no\nKbdInteractiveAuthentication no\nPubkeyAuthentication yes'

    if [[ -f $SSHD_DROPIN && $(< "$SSHD_DROPIN") == "$wanted" ]]; then
        log "ssh: já endurecido"
        return 0
    fi
    if ! operator_logged_in_with_key; then
        pending "SSH sem senha e sem root: entre em outra sessão com 'ssh $OPERATOR_USER@<vps>' (a chave de OPERATOR_PUBKEY) e rode o bootstrap de novo"
        return 0
    fi

    log "ssh: sem senha e sem root"
    # O sshd fica com o primeiro valor que lê, e este arquivo vem antes do 50-cloud-init.conf.
    printf '%s\n' "$wanted" > "$SSHD_DROPIN"
    install -d -m 755 /run/sshd
    if ! sshd -t; then
        rm -f "$SSHD_DROPIN"
        die 4 "o sshd recusou a configuração; nada mudou"
    fi
    local effective
    effective=$(sshd -T)
    if ! grep -qx 'permitrootlogin no' <<< "$effective" || ! grep -qx 'passwordauthentication no' <<< "$effective"; then
        rm -f "$SSHD_DROPIN"
        die 4 "outra configuração do sshd sobrepõe $SSHD_DROPIN; nada mudou"
    fi
    systemctl try-reload-or-restart ssh.service
}

setup_firewall() {
    log "firewall: só 22, 80 e 443 de entrada"
    ufw default deny incoming > /dev/null
    ufw default allow outgoing > /dev/null
    # allow, e não limit: um deploy abre várias conexões SSH em poucos segundos.
    ufw allow 22/tcp > /dev/null
    ufw allow 80/tcp > /dev/null
    ufw allow 443/tcp > /dev/null
    ufw --force enable > /dev/null
}

setup_deploy_path() {
    log "diretório da pilha: $DEPLOY_PATH"
    install -d -m 750 -o "$DEPLOY_USER" -g "$DEPLOY_USER" "$DEPLOY_PATH"
    chown "$DEPLOY_USER:$DEPLOY_USER" "$DEPLOY_PATH"
    chmod 750 "$DEPLOY_PATH"
    cd "$DEPLOY_PATH"

    [[ -e .deploy.lock || -L .deploy.lock ]] || write_as "$DEPLOY_USER" "$DEPLOY_PATH/.deploy.lock" 644 < /dev/null
    # Aberto só para leitura: o flock vale do mesmo jeito, e o root não trunca nada.
    exec 9< .deploy.lock
    local timeout=${DEPLOY_LOCK_TIMEOUT:-900}
    flock -w "$timeout" 9 || die 3 "outra publicação segurou o lock por ${timeout}s"

    # Depois da primeira publicação, os arquivos que valem são os do pipeline, não os desta cópia.
    if [[ ! -f docker-compose.prod.yml ]]; then
        log "copiando a pilha desta cópia do repositório"
        tar -C "$SOURCE_DIR" -cf - "${STACK_FILES[@]}" | as_deploy tar -xf - -C "$DEPLOY_PATH"
    fi

    configure_env
    local file
    for file in web.env ml.env; do
        [[ -e $file || -L $file ]] || write_as "$DEPLOY_USER" "$DEPLOY_PATH/$file" 600 < /dev/null
    done
    exec 9<&-
}

# O .env da VPS é o secret BACKEND_ENV mais as tags que a publicação grava. O Compose interpola o
# arquivo inteiro com ${*_TAG:?}: sem as três, nenhum deploy de nenhum serviço passa do pull.
# A montagem é numa cópia do root, fora do DEPLOY_PATH; o .env só é lido e gravado como deploy.
configure_env() {
    local key current wanted source_file

    current=$(mktemp)
    wanted=$(mktemp)
    read_as "$DEPLOY_USER" "$DEPLOY_PATH/.env" > "$current" 2> /dev/null || true
    if [[ -z $(env_get "$current" DB_PASSWORD) ]]; then
        source_file=$(require_cfg BACKEND_ENV_FILE)
        require_private_file "$source_file"
        [[ -n $(env_get "$source_file" DB_PASSWORD | tr -d '\r') ]] || die 2 "$source_file não tem DB_PASSWORD"
        log ".env a partir de $source_file"
        tr -d '\r' < "$source_file" > "$wanted"
        keep_managed_keys "$current" "$wanted"
    else
        log ".env: já configurado, mantido"
        cp "$current" "$wanted"
    fi
    for key in BACKEND_TAG FRONTEND_TAG ML_TAG; do
        [[ -n $(env_get "$wanted" "$key") ]] || env_set "$wanted" "$key=$TAG_PLACEHOLDER"
    done
    if ! cmp -s "$current" "$wanted"; then
        write_as "$DEPLOY_USER" "$DEPLOY_PATH/.env" 600 < "$wanted" || die 4 "não foi possível gravar o .env como $DEPLOY_USER"
    fi

    APP_DOMAIN=$(env_get "$wanted" APP_DOMAIN)
    API_DOMAIN=$(env_get "$wanted" API_DOMAIN)
    rm -f "$current" "$wanted"
    [[ -n $APP_DOMAIN && -n $API_DOMAIN ]] || die 2 "o .env não tem APP_DOMAIN e API_DOMAIN"
}

configure_registry() {
    local user token
    user=$(cfg GHCR_USER)
    token=$(cfg GHCR_TOKEN)

    if [[ -z $user || -z $token ]]; then
        pending "credencial de pull do GHCR: preencha GHCR_USER e GHCR_TOKEN"
        return 0
    fi
    log "credencial de pull do GHCR para $DEPLOY_USER"
    printf '%s' "$token" | as_deploy docker login ghcr.io --username "$user" --password-stdin > /dev/null \
        || die 4 "o GHCR recusou GHCR_USER/GHCR_TOKEN"
}

configure_backup_remote() {
    local key values=() region

    for key in BACKUP_S3_ENDPOINT BACKUP_S3_ACCESS_KEY_ID BACKUP_S3_SECRET_ACCESS_KEY BACKUP_S3_BUCKET; do
        values+=("$(cfg "$key")")
        if [[ -z ${values[-1]} ]]; then
            pending "bucket de backup: preencha as chaves BACKUP_S3_*"
            BACKUP_CONFIGURED=false
            return 0
        fi
    done
    region=$(cfg BACKUP_S3_REGION)

    log "remote $BACKUP_REMOTE do rclone para $DEPLOY_USER"
    # Token que só enxerga um bucket (o do R2, a application key do B2): sem no_check_bucket o rclone
    # tenta criar o bucket e recebe 403.
    {
        printf '[%s-s3]\ntype = s3\nprovider = %s\nendpoint = %s\n' "$BACKUP_REMOTE" "$(cfg BACKUP_S3_PROVIDER Cloudflare)" "${values[0]}"
        [[ -z $region ]] || printf 'region = %s\n' "$region"
        printf 'access_key_id = %s\nsecret_access_key = %s\nacl = private\nno_check_bucket = true\n\n' "${values[1]}" "${values[2]}"
        printf '[%s]\ntype = alias\nremote = %s-s3:%s\n' "$BACKUP_REMOTE" "$BACKUP_REMOTE" "${values[3]}"
    } | write_as "$DEPLOY_USER" "$DEPLOY_HOME/.config/rclone/rclone.conf" 600 \
        || die 4 "não foi possível gravar a configuração do rclone como $DEPLOY_USER"

    as_deploy rclone lsf --max-depth 1 "$BACKUP_REMOTE:" > /dev/null \
        || die 4 "o bucket de backup recusou a credencial ou não existe"
}

# O backup.sh criptografa para estas chaves públicas; a privada fica fora da VPS. Mais de uma (separadas
# por espaço) é como se troca a chave: o backup passa a abrir com qualquer uma das privadas.
configure_backup_recipient() {
    local recipients recipient wanted=

    read -r -a recipients <<< "$(cfg BACKUP_AGE_RECIPIENT)"
    if ((${#recipients[@]} == 0)); then
        pending "chave pública do backup: preencha BACKUP_AGE_RECIPIENT; sem ela o backup.sh não envia nada"
        BACKUP_CONFIGURED=false
        return 0
    fi
    for recipient in "${recipients[@]}"; do
        if [[ ! $recipient =~ ^age1[0-9a-z]+$ ]] || ! age -r "$recipient" -o /dev/null < /dev/null 2> /dev/null; then
            die 2 "BACKUP_AGE_RECIPIENT tem algo que não é chave pública do age: $recipient"
        fi
        wanted+="$recipient"$'\n'
    done
    if [[ $(read_as "$DEPLOY_USER" "$DEPLOY_PATH/backup.age-recipients" 2> /dev/null)$'\n' != "$wanted" ]]; then
        log "chave pública do backup gravada em $DEPLOY_PATH/backup.age-recipients"
        printf '%s' "$wanted" | write_as "$DEPLOY_USER" "$DEPLOY_PATH/backup.age-recipients" 644 \
            || die 4 "não foi possível gravar $DEPLOY_PATH/backup.age-recipients como $DEPLOY_USER"
    else
        log "chave pública do backup: já gravada"
    fi
}

certificate_exists() {
    compose run --rm --no-deps -T --entrypoint test certbot -f "/etc/letsencrypt/live/$APP_DOMAIN/fullchain.pem"
}

# O nginx não sobe sem o certificado, e o webroot precisa do nginx: a primeira emissão é standalone,
# com o certbot na porta 80 enquanto o nginx ainda não existe.
issue_certificate() {
    local email server
    email=$(cfg CERTBOT_EMAIL)
    server=$(cfg CERTBOT_SERVER)

    if certificate_exists; then
        log "certificado: já emitido"
        return 0
    fi
    if [[ -z $email ]]; then
        pending "certificado: preencha CERTBOT_EMAIL (com o DNS de $APP_DOMAIN e $API_DOMAIN apontando para a VPS)"
        return 0
    fi

    log "certificado: emissão standalone para $APP_DOMAIN e $API_DOMAIN"
    if ! compose run --rm --no-deps -T -p 80:80 certbot certonly --standalone --non-interactive --agree-tos \
        --email "$email" --cert-name "$APP_DOMAIN" -d "$APP_DOMAIN" -d "$API_DOMAIN" ${server:+--server "$server"}; then
        pending "certificado: a emissão falhou (DNS ainda não aponta para a VPS?); rode o bootstrap de novo"
    fi
}

# A renovação do cron (docker/certbot/renew.cron) roda pelo webroot com o nginx no ar; o certificado
# emitido standalone guardaria standalone. O reconfigure troca e testa a renovação na hora.
ensure_webroot_renewal() {
    local server
    server=$(cfg CERTBOT_SERVER)

    certificate_exists || return 0
    if compose run --rm --no-deps -T --entrypoint grep certbot -qx 'authenticator = webroot' \
        "/etc/letsencrypt/renewal/$APP_DOMAIN.conf"; then
        log "certificado: renovação pelo webroot"
        return 0
    fi
    log "certificado: renovação passa para o webroot"
    compose run --rm --no-deps -T certbot reconfigure --non-interactive --cert-name "$APP_DOMAIN" \
        --webroot -w /var/www/certbot ${server:+--server "$server"} \
        || die 4 "o teste de renovação pelo webroot falhou: o nginx serve /.well-known/acme-challenge/?"
}

start_infra() {
    local service services=(pgsql redis)

    if certificate_exists; then
        services+=(nginx)
    else
        pending "nginx: sobe quando o certificado existir"
    fi
    for service in "${services[@]}"; do
        if [[ -n $(compose ps --status running -q "$service") ]]; then
            log "$service: já no ar (mudança de configuração: deploy/recreate.sh $service)"
            continue
        fi
        log "$service: subindo"
        compose up -d --no-deps --wait "$service" || die 4 "$service não ficou de pé"
    done
}

# O modelo é do usuário de deploy (veio do pipeline): é lido como ele, e só entra linha de job com os
# cinco campos de horário, que recebe o usuário de deploy. Linha @reboot ou de variável escolheria
# outro usuário ou mudaria o ambiente do cron.
render_cron() {
    local lines
    lines=$(read_as "$DEPLOY_USER" "$DEPLOY_PATH/$1") || die 4 "não foi possível ler $1"
    lines=$(grep -v -e '^[[:space:]]*#' -e '^[[:space:]]*$' <<< "$lines" || true)
    if grep -qvE '^([0-9*/,-]+[[:space:]]+){5}[^[:space:]]' <<< "$lines"; then
        die 4 "$1 tem linha que não é job com os cinco campos de horário"
    fi
    sed -e "s|<DIR_DO_DEPLOY>|$DEPLOY_PATH|g" -e 's|<SERVICO_APP>|app|g' <<< "$lines" \
        | sed -E "s/^(([^[:space:]]+[[:space:]]+){5})/\\1$DEPLOY_USER /"
}

install_crons() {
    local tmp template templates=(docker/scheduler/luxclin.cron docker/certbot/renew.cron deploy/maintenance.cron)

    if $BACKUP_CONFIGURED; then
        templates+=(deploy/backup.cron)
        log "cron: scheduler, renovação do certificado, limpeza de imagens e backup"
    else
        log "cron: scheduler, renovação do certificado e limpeza de imagens"
        pending "cron do backup: fica de fora até o bucket e a chave pública existirem; rode o bootstrap de novo depois de preencher"
    fi
    tmp=$(mktemp)
    {
        printf '# Gerado pelo deploy/bootstrap.sh a partir dos .cron do repositório; rode o bootstrap de novo para atualizar.\n'
        printf 'SHELL=/bin/bash\n'
        for template in "${templates[@]}"; do
            render_cron "$template"
        done
    } > "$tmp"
    install -m 644 "$tmp" "$CRON_FILE"
    rm -f "$tmp"
}

install_logrotate() {
    log "logrotate do deploy.log"
    printf '%s/deploy.log {\n    su %s %s\n    weekly\n    rotate 12\n    compress\n    delaycompress\n    missingok\n    notifempty\n    create 0644 %s %s\n}\n' \
        "$DEPLOY_PATH" "$DEPLOY_USER" "$DEPLOY_USER" "$DEPLOY_USER" "$DEPLOY_USER" > "$LOGROTATE_FILE"
    chmod 644 "$LOGROTATE_FILE"
    logrotate -d "$LOGROTATE_FILE" > /dev/null 2>&1 || die 4 "o logrotate recusou $LOGROTATE_FILE"
}

main() {
    [[ $# -eq 1 ]] || {
        printf 'uso: %s <arquivo-de-configuração>\n' "$(basename "$0")" >&2
        exit 2
    }
    CONFIG=$(realpath -m "$1")

    check_system
    load_config
    install_packages
    install_docker
    setup_swap
    setup_overcommit
    setup_users
    harden_ssh
    setup_firewall

    setup_deploy_path
    export COMPOSE_FILE=${COMPOSE_FILE:-docker-compose.prod.yml}
    unset "${MANAGED_KEYS[@]}"

    configure_registry
    configure_backup_remote
    configure_backup_recipient
    issue_certificate
    start_infra
    ensure_webroot_renewal
    install_crons
    install_logrotate

    if ((${#PENDING[@]} > 0)); then
        log "pronto, com ${#PENDING[@]} pendência(s):"
        printf '  - %s\n' "${PENDING[@]}" >&2
    else
        log "pronto: a VPS espera o primeiro deploy de cada repositório"
    fi
}

main "$@"; exit
