<?php

declare(strict_types=1);

namespace App\Support;

use Defuse\Crypto\Crypto;
use Throwable;

/**
 * Os ids que identificam a sessão vivem dentro do refresh token, cifrados. Abri-los antes de
 * chamar o grant é o que permite reconhecer duas renovações concorrentes como sendo a mesma:
 * o grant só devolve o id depois de já ter revogado o token, tarde demais para decidir.
 */
final readonly class RefreshTokenPayload
{
    private function __construct(
        public string $refreshTokenId,
        public string $accessTokenId,
    ) {}

    /**
     * Devolve `null` quando o token não abre — adulterado, emitido por outra instalação ou
     * simplesmente lixo. Quem chama trata isso como credencial inválida.
     */
    public static function tryFrom(string $refreshToken, string $encryptionKey): ?self
    {
        try {
            $payload = json_decode(
                Crypto::decryptWithPassword($refreshToken, $encryptionKey),
                associative: true,
                flags: JSON_THROW_ON_ERROR,
            );
        } catch (Throwable) {
            return null;
        }

        if (! isset($payload['refresh_token_id'], $payload['access_token_id'])) {
            return null;
        }

        return new self($payload['refresh_token_id'], $payload['access_token_id']);
    }
}
