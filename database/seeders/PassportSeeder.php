<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class PassportSeeder extends Seeder
{
    public function run(): void
    {
        $clientId = config('services.passport.proxy_client_id');
        $clientSecret = config('services.passport.proxy_client_secret');

        if (! $clientId || ! $clientSecret) {
            $this->command->warn('PASSPORT_PROXY_CLIENT_ID ou PASSPORT_PROXY_CLIENT_SECRET não definidos no .env. Pulando PassportSeeder.');

            return;
        }

        DB::table('oauth_clients')->upsert(
            [
                [
                    'id' => $clientId,
                    'name' => 'Password Grant Client',
                    'secret' => Hash::make($clientSecret),
                    'provider' => 'users',
                    'redirect_uris' => json_encode([]),
                    'grant_types' => json_encode(['password', 'refresh_token', 'clinic_onboarding']),
                    'revoked' => false,
                    'created_at' => now(),
                    'updated_at' => now(),
                ],
            ],
            ['id'],
            ['secret', 'grant_types', 'revoked', 'updated_at']
        );

        $this->command->info("Passport client criado/atualizado: {$clientId}");
    }
}
