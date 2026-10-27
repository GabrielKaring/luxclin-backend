#!/bin/sh
# Os caches dependem do .env, que só existe em runtime: por isso rodam na subida, e não no build.
# A conferência roda sobre a configuração já em cache, que é a que a aplicação vai servir.
set -eu

php artisan config:cache
php artisan deploy:check-config
php artisan route:cache
php artisan view:cache

case "${1:-app}" in
    app)
        exec php-fpm
        ;;
    worker)
        exec php artisan queue:work redis \
            --tries=3 --backoff=30,120 --timeout=60 --sleep=3 \
            --max-jobs=500 --max-time=3600 --memory=128
        ;;
    reverb)
        exec php artisan reverb:start --host=0.0.0.0 --port=8080
        ;;
    migrate)
        exec php artisan migrate --force
        ;;
    *)
        exec "$@"
        ;;
esac
