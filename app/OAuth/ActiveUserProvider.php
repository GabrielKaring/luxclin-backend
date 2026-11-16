<?php

declare(strict_types=1);

namespace App\OAuth;

use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * O guard resolve o dono do token por aqui a cada requisição: conta inativa não vira
 * usuário autenticado, mesmo com token ainda válido. A busca por credencial, que é a dos
 * links de convite e de senha, continua a do Eloquent.
 */
class ActiveUserProvider extends EloquentUserProvider
{
    public function retrieveById($identifier): ?Authenticatable
    {
        $model = $this->createModel();

        return $this->newModelQuery($model)
            ->where($model->getAuthIdentifierName(), $identifier)
            ->where('is_active', true)
            ->first();
    }
}
