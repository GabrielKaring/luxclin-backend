<?php

declare(strict_types=1);

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use Laravel\Passport\Passport;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Registro de bindings de Repositories e demais serviços.
     *
     * Padrão: Interface → Implementação Eloquent
     * Permite substituição fácil em testes e futuras migrações de banco.
     */
    public function register(): void
    {
        // Repositories serão adicionados aqui conforme as features forem implementadas.
        // Exemplo:
        // $this->app->bind(
        //     \App\Repositories\Contracts\UserRepositoryInterface::class,
        //     \App\Repositories\Eloquent\UserRepository::class,
        // );
    }

    /**
     * Bootstrap de serviços da aplicação.
     */
    public function boot(): void
    {
        // Desabilita verificação de permissões das chaves OAuth (filesystem Windows não suporta chmod)
        Passport::$validateKeyPermissions = false;

        // Configura expiração dos tokens do Passport
        Passport::tokensExpireIn(now()->addDays(15));
        Passport::refreshTokensExpireIn(now()->addDays(30));
        Passport::personalAccessTokensExpireIn(now()->addMonths(6));
    }
}
