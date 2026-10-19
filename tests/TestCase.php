<?php

declare(strict_types=1);

namespace Tests;

use App\Repositories\Contracts\RoleRepositoryInterface;
use App\Repositories\Eloquent\RoleRepository;
use App\Services\Clinic\ClinicProvisioningService;
use App\Services\Mail\Contracts\MxResolverInterface;
use Database\Factories\AppointmentFactory;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\CachedState;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Foundation\Testing\WithCachedConfig;
use Illuminate\Foundation\Testing\WithCachedRoutes;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\BatchRoleRepository;
use Tests\Support\FakeMxResolver;
use Tests\Support\TestShortcuts;

abstract class TestCase extends BaseTestCase
{
    use WithCachedConfig {
        setUpWithCachedConfig as baseSetUpWithCachedConfig;
    }
    use WithCachedRoutes {
        setUpWithCachedRoutes as baseSetUpWithCachedRoutes;
    }

    /**
     * O `migrate:fresh` do primeiro teste com banco semeia o catálogo uma vez por processo, fora da transação
     * de cada teste. O `DatabaseTruncation` lê o mesmo seeder ao truncar.
     */
    protected string $seeder = RolesAndPermissionsSeeder::class;

    /** @var list<class-string> */
    private const DATABASE_TRAITS = [
        DatabaseMigrations::class,
        DatabaseTransactions::class,
        DatabaseTruncation::class,
        RefreshDatabase::class,
    ];

    protected function setUp(): void
    {
        parent::setUp();

        AppointmentFactory::resetSlots();

        Http::preventStrayRequests();

        // Nenhum teste consulta DNS de verdade: a resolução de MX é I/O de rede
        // e faria a suíte falhar por instabilidade alheia. Quem exercita a
        // recusa por domínio pega este duplo e declara o domínio.
        $this->app->instance(MxResolverInterface::class, new FakeMxResolver);

        if ($this->hasIsolatedDatabase()) {
            if (! TestShortcuts::enabled('seed')) {
                $this->seed($this->seeder);
            }

            $this->app->make(PermissionRegistrar::class)->forgetCachedPermissions();
        }

        if (TestShortcuts::enabled('roles')) {
            $this->useBatchRoleProvisioning();
        }
    }

    /**
     * A clínica da factory ganha os papéis pelo lote. O provisionamento de produção continua no caminho real.
     */
    protected function useBatchRoleProvisioning(): void
    {
        $this->app->bind(RoleRepositoryInterface::class, BatchRoleRepository::class);
        $this->app->when(ClinicProvisioningService::class)
            ->needs(RoleRepositoryInterface::class)
            ->give(RoleRepository::class);
    }

    protected function useRealRoleProvisioning(): void
    {
        $this->app->bind(RoleRepositoryInterface::class, RoleRepository::class);
    }

    protected function setUpWithCachedConfig(): void
    {
        if (! TestShortcuts::enabled('boot')) {
            CachedState::$cachedConfig = null;

            return;
        }

        $this->baseSetUpWithCachedConfig();
    }

    protected function setUpWithCachedRoutes(): void
    {
        if (! TestShortcuts::enabled('boot')) {
            CachedState::$cachedRoutes = null;

            return;
        }

        $this->baseSetUpWithCachedRoutes();
    }

    private function hasIsolatedDatabase(): bool
    {
        return Arr::hasAny(
            array_flip(class_uses_recursive(static::class)),
            self::DATABASE_TRAITS
        );
    }
}
