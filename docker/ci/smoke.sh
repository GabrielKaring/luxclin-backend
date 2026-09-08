#!/bin/sh
set -e

IMAGE="${1:?informe a imagem}"
CONTAINER=luxclin-api-smoke
API=http://127.0.0.1:8000

docker rm -f "$CONTAINER" > /dev/null 2>&1 || true

docker run -d --name "$CONTAINER" --network host \
    -e APP_ENV=ci \
    -e DB_HOST="${DB_HOST:-127.0.0.1}" \
    -e DB_PORT="${DB_PORT:-5432}" \
    -e DB_DATABASE="${DB_DATABASE:-luxclin}" \
    -e DB_USERNAME="${DB_USERNAME:-sail}" \
    -e DB_PASSWORD="${DB_PASSWORD:-secret}" \
    "$IMAGE" > /dev/null

# Quem lê este log é quem consome a imagem, sem o backend em mãos.
trap 'docker logs "$CONTAINER" 2>&1 | tail -n 50 || true; docker rm -f "$CONTAINER" > /dev/null 2>&1 || true' INT TERM EXIT

attempts=0
while [ "$attempts" -lt 60 ]; do
    status=$(docker inspect -f '{{.State.Health.Status}}' "$CONTAINER" 2>/dev/null || echo missing)
    [ "$status" = "healthy" ] && break
    if [ "$(docker inspect -f '{{.State.Running}}' "$CONTAINER" 2>/dev/null)" != "true" ]; then
        echo "O container morreu antes de ficar saudável."
        exit 1
    fi
    attempts=$((attempts + 1))
    sleep 5
done

if [ "$status" != "healthy" ]; then
    echo "A imagem não ficou saudável dentro do limite."
    exit 1
fi

curl -fsS "$API/api/health" > /dev/null

login=$(curl -fsS -X POST "$API/api/v1/auth/login" \
    -H 'Content-Type: application/json' \
    -H 'Accept: application/json' \
    -d '{"email":"admin@luxclin.app.br","password":"password"}')

if ! echo "$login" | grep -q access_token; then
    echo "O login não devolveu access_token. Resposta: $login"
    exit 1
fi

# Health e login não tocam a fila. Sem uma rota que enfileire, uma imagem sem
# driver de fila alcançável passa verde e só quebra no consumidor.
curl -fsS -X POST "$API/api/v1/auth/forgot-password" \
    -H 'Content-Type: application/json' \
    -H 'Accept: application/json' \
    -d '{"email":"admin@luxclin.app.br"}' > /dev/null

# A rota responde 200 mesmo sem notificar (é assim que ela evita enumeração de
# contas), então o que prova a fila é o rastro que a notificação deixa.
if ! docker exec "$CONTAINER" grep -q "To: admin@luxclin.app.br" storage/logs/laravel.log 2>/dev/null; then
    echo "A rota respondeu, mas a notificação não foi processada."
    exit 1
fi

echo "A imagem subiu, migrou, semeou, autenticou e notificou."
