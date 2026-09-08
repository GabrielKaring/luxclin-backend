#!/bin/sh
set -e

: "${APP_ENV:=local}"
: "${APP_DEBUG:=true}"
: "${DB_CONNECTION:=pgsql}"
: "${DB_HOST:=postgres}"
: "${DB_PORT:=5432}"
: "${DB_DATABASE:=luxclin}"
: "${DB_USERNAME:=sail}"
: "${DB_PASSWORD:=secret}"
: "${SEED_DATABASE:=true}"
# Não há Redis nesta imagem, e a fila do projeto tem default `redis`: sem isto
# toda rota que dispara notificação responde 500.
: "${QUEUE_CONNECTION:=sync}"
# O disco `clinical` é s3 e exige credencial de R2, que esta imagem não tem:
# sem isto o upload de foto clínica responde 500.
: "${CLINICAL_DISK:=local}"
export APP_ENV APP_DEBUG DB_CONNECTION DB_HOST DB_PORT DB_DATABASE DB_USERNAME DB_PASSWORD QUEUE_CONNECTION CLINICAL_DISK

# Esta imagem migra e semeia contas de teste sem confirmação, contra o banco que
# lhe apontarem. Recusar qualquer ambiente que não seja descartável é o que impede
# que um `docker run` distraído reescreva um banco real.
case "$APP_ENV" in
    local | testing | ci) ;;
    *)
        echo "APP_ENV=${APP_ENV} não é aceito: esta imagem serve só a ambiente descartável (local, testing, ci)." >&2
        exit 1
        ;;
esac

# Foto clínica é dado sensível de saúde, e só o disco `clinical` prende
# `visibility: private` na configuração. O `s3` genérico não prende nada, tem bucket,
# credencial e endpoint sem default, e escapa da checagem de `R2_*` abaixo. Público,
# pelo que declara; qualquer outro valor, porque a imagem não sabe o que ele é.
case "$CLINICAL_DISK" in
    local | clinical) ;;
    *)
        echo "CLINICAL_DISK=${CLINICAL_DISK} não é aceito: use local ou clinical." >&2
        exit 1
        ;;
esac

# O bucket tem default de produção em config/filesystems.php: exigi-lo aqui impede
# que uma imagem descartável apontada para o R2 real grave no bucket de verdade.
if [ "$CLINICAL_DISK" = "clinical" ]; then
    : "${R2_ACCESS_KEY_ID:=${AWS_ACCESS_KEY_ID:-}}"
    : "${R2_SECRET_ACCESS_KEY:=${AWS_SECRET_ACCESS_KEY:-}}"
    export R2_ACCESS_KEY_ID R2_SECRET_ACCESS_KEY

    for required in R2_ENDPOINT R2_BUCKET R2_ACCESS_KEY_ID R2_SECRET_ACCESS_KEY; do
        value=$(printenv "$required" || true)
        if [ -z "$value" ]; then
            echo "CLINICAL_DISK=clinical exige ${required}: sem ela o upload de foto clínica falha em runtime." >&2
            exit 1
        fi
    done
fi

if [ -z "${APP_KEY:-}" ]; then
    APP_KEY="base64:$(head -c 32 /dev/urandom | base64)"
    export APP_KEY
fi

# O client do password grant vive só dentro deste container: o frontend nunca vê
# essas credenciais, então gerá-las na subida evita exigir secret para o job.
if [ -z "${PASSPORT_PROXY_CLIENT_ID:-}" ]; then
    PASSPORT_PROXY_CLIENT_ID="$(php -r 'printf("%s-%s-4%s-%s%s-%s", bin2hex(random_bytes(4)), bin2hex(random_bytes(2)), substr(bin2hex(random_bytes(2)), 1), dechex(random_int(8, 11)), substr(bin2hex(random_bytes(2)), 1), bin2hex(random_bytes(6)));')"
    export PASSPORT_PROXY_CLIENT_ID
fi

if [ -z "${PASSPORT_PROXY_CLIENT_SECRET:-}" ]; then
    PASSPORT_PROXY_CLIENT_SECRET="$(php -r 'echo bin2hex(random_bytes(32));')"
    export PASSPORT_PROXY_CLIENT_SECRET
fi

attempts=0
until php -r '
    $dsn = sprintf("pgsql:host=%s;port=%s;dbname=%s", getenv("DB_HOST"), getenv("DB_PORT"), getenv("DB_DATABASE"));
    try {
        new PDO($dsn, getenv("DB_USERNAME"), getenv("DB_PASSWORD"));
    } catch (Throwable $e) {
        exit(1);
    }
' 2>/dev/null; do
    attempts=$((attempts + 1))
    if [ "$attempts" -ge 60 ]; then
        echo "Banco em ${DB_HOST}:${DB_PORT} não respondeu em 60 tentativas." >&2
        exit 1
    fi
    sleep 1
done

php artisan migrate --force
php artisan passport:keys --force

if [ "$SEED_DATABASE" = "true" ]; then
    php artisan db:seed --force
fi

exec "$@"
