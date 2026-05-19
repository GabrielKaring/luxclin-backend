#!/bin/bash

set -e

echo "🫗 Derrubando containers..."
./vendor/bin/sail down

echo "🐋 Subindo containers..."
./vendor/bin/sail up -d

echo "🗑️ Limpando caches..."
./vendor/bin/sail artisan cache:clear
./vendor/bin/sail artisan optimize:clear

echo "🏦 Resetando banco..."
./vendor/bin/sail artisan migrate:fresh --seed

echo "📁 Gerando docs..."
./vendor/bin/sail artisan scribe:generate

echo "✅ Pronto!"
