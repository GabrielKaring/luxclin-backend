<?php

declare(strict_types=1);

namespace Tests\Support;

use Laravel\Passport\Client;

/**
 * Cliente OAuth que o proxy de autenticação usa, criado direto no banco de teste
 * porque o `PassportSeeder` não roda na suíte.
 *
 * Os grants ficam num lugar só: quando um grant novo entra em produção, o
 * cliente de teste que não o declara é recusado com `invalid_client`, e o erro
 * chega ao teste disfarçado da mensagem de credencial inválida.
 */
final class PassportProxyClient
{
    /**
     * @param  list<string>  $grantTypes
     */
    public static function configure(array $grantTypes = ['password', 'refresh_token', 'clinic_onboarding']): Client
    {
        $client = Client::forceCreate([
            'name' => 'Test Password Client',
            'secret' => null,
            'provider' => 'users',
            'redirect_uris' => [],
            'grant_types' => $grantTypes,
            'revoked' => false,
        ]);

        config(['services.passport.proxy_client_id' => $client->id]);

        return $client;
    }
}
