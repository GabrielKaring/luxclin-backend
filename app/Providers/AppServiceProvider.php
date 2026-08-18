<?php

declare(strict_types=1);

namespace App\Providers;

use App\OAuth\Grants\ClinicOnboardingGrant;
use App\Repositories\Contracts\AppointmentRepositoryInterface;
use App\Repositories\Contracts\ClientRepositoryInterface;
use App\Repositories\Contracts\ClinicalRecordRepositoryInterface;
use App\Repositories\Contracts\ClinicBusinessHourRepositoryInterface;
use App\Repositories\Contracts\ClinicRepositoryInterface;
use App\Repositories\Contracts\CommissionRepositoryInterface;
use App\Repositories\Contracts\DataSubjectRequestRepositoryInterface;
use App\Repositories\Contracts\EquipmentRepositoryInterface;
use App\Repositories\Contracts\InvitationTokenRepositoryInterface;
use App\Repositories\Contracts\ProcedureRepositoryInterface;
use App\Repositories\Contracts\RefreshTokenRotationRepositoryInterface;
use App\Repositories\Contracts\RoomRepositoryInterface;
use App\Repositories\Contracts\TokenRepositoryInterface;
use App\Repositories\Contracts\UserRepositoryInterface;
use App\Repositories\Eloquent\AppointmentRepository;
use App\Repositories\Eloquent\ClientRepository;
use App\Repositories\Eloquent\ClinicalRecordRepository;
use App\Repositories\Eloquent\ClinicBusinessHourRepository;
use App\Repositories\Eloquent\ClinicRepository;
use App\Repositories\Eloquent\CommissionRepository;
use App\Repositories\Eloquent\DataSubjectRequestRepository;
use App\Repositories\Eloquent\EquipmentRepository;
use App\Repositories\Eloquent\InvitationTokenRepository;
use App\Repositories\Eloquent\ProcedureRepository;
use App\Repositories\Eloquent\RefreshTokenRotationRepository;
use App\Repositories\Eloquent\RoomRepository;
use App\Repositories\Eloquent\TokenRepository;
use App\Repositories\Eloquent\UserRepository;
use Illuminate\Support\ServiceProvider;
use Laravel\Passport\Bridge\RefreshTokenRepository;
use Laravel\Passport\Passport;
use League\OAuth2\Server\AuthorizationServer;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(RoomRepositoryInterface::class, RoomRepository::class);
        $this->app->bind(EquipmentRepositoryInterface::class, EquipmentRepository::class);
        $this->app->bind(ClinicalRecordRepositoryInterface::class, ClinicalRecordRepository::class);
        $this->app->bind(ProcedureRepositoryInterface::class, ProcedureRepository::class);
        $this->app->bind(AppointmentRepositoryInterface::class, AppointmentRepository::class);
        $this->app->bind(UserRepositoryInterface::class, UserRepository::class);
        $this->app->bind(CommissionRepositoryInterface::class, CommissionRepository::class);
        $this->app->bind(ClientRepositoryInterface::class, ClientRepository::class);
        $this->app->bind(ClinicRepositoryInterface::class, ClinicRepository::class);
        $this->app->bind(ClinicBusinessHourRepositoryInterface::class, ClinicBusinessHourRepository::class);
        $this->app->bind(DataSubjectRequestRepositoryInterface::class, DataSubjectRequestRepository::class);
        $this->app->bind(TokenRepositoryInterface::class, TokenRepository::class);
        $this->app->bind(RefreshTokenRotationRepositoryInterface::class, RefreshTokenRotationRepository::class);
        $this->app->bind(InvitationTokenRepositoryInterface::class, InvitationTokenRepository::class);
    }

    public function boot(): void
    {
        Passport::$validateKeyPermissions = false;
        Passport::enablePasswordGrant();
        Passport::tokensExpireIn(now()->addHour());
        Passport::refreshTokensExpireIn(now()->addDays(7));
        Passport::personalAccessTokensExpireIn(now()->addMonths(6));

        $this->enableClinicOnboardingGrant();
    }

    private function enableClinicOnboardingGrant(): void
    {
        $this->app->extend(AuthorizationServer::class, function (AuthorizationServer $server): AuthorizationServer {
            $grant = new ClinicOnboardingGrant(
                app(InvitationTokenRepositoryInterface::class),
                app(UserRepositoryInterface::class),
                app(RefreshTokenRepository::class),
            );

            $grant->setRefreshTokenTTL(Passport::refreshTokensExpireIn());

            $server->enableGrantType($grant, Passport::tokensExpireIn());

            return $server;
        });
    }
}
