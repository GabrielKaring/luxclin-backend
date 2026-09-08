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
use App\Repositories\Contracts\LoginAuditLogRepositoryInterface;
use App\Repositories\Contracts\ProcedureRepositoryInterface;
use App\Repositories\Contracts\RefreshTokenRotationRepositoryInterface;
use App\Repositories\Contracts\RoomRepositoryInterface;
use App\Repositories\Contracts\TokenRepositoryInterface;
use App\Repositories\Contracts\UndeliverableAddressRepositoryInterface;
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
use App\Repositories\Eloquent\LoginAuditLogRepository;
use App\Repositories\Eloquent\ProcedureRepository;
use App\Repositories\Eloquent\RefreshTokenRotationRepository;
use App\Repositories\Eloquent\RoomRepository;
use App\Repositories\Eloquent\TokenRepository;
use App\Repositories\Eloquent\UndeliverableAddressRepository;
use App\Repositories\Eloquent\UserRepository;
use App\Rules\BcryptSafeLength;
use App\Services\Mail\Contracts\MxResolverInterface;
use App\Services\Mail\DnsMxResolver;
use App\Services\Queue\WorkerHeartbeatService;
use App\Support\Email;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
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
        $this->app->bind(UndeliverableAddressRepositoryInterface::class, UndeliverableAddressRepository::class);
        $this->app->bind(TokenRepositoryInterface::class, TokenRepository::class);
        $this->app->bind(RefreshTokenRotationRepositoryInterface::class, RefreshTokenRotationRepository::class);
        $this->app->bind(InvitationTokenRepositoryInterface::class, InvitationTokenRepository::class);
        $this->app->bind(LoginAuditLogRepositoryInterface::class, LoginAuditLogRepository::class);

        // Sai de interface para o teste não depender de DNS real.
        $this->app->bind(MxResolverInterface::class, DnsMxResolver::class);

        $this->app->singleton(WorkerHeartbeatService::class);
    }

    public function boot(): void
    {
        Passport::$validateKeyPermissions = false;
        Passport::enablePasswordGrant();
        Passport::tokensExpireIn(now()->addHour());
        Passport::refreshTokensExpireIn(now()->addDays(7));
        Passport::personalAccessTokensExpireIn(now()->addMonths(6));

        $this->trustBffProxy();
        $this->enableClinicOnboardingGrant();
        $this->limitLogin();
        $this->limitOnboardingResend();
        $this->limitPasswordReset();
        $this->limitMailWebhook();
        $this->limitPortalRegister();
        $this->definePasswordPolicy();
        $this->recordWorkerHeartbeat();
    }

    private function trustBffProxy(): void
    {
        TrustProxies::at((array) config('app.trusted_proxies'));
        TrustProxies::withHeaders(Request::HEADER_X_FORWARDED_FOR);
    }

    private function recordWorkerHeartbeat(): void
    {
        Queue::looping(fn () => app(WorkerHeartbeatService::class)->beat());
    }

    private function definePasswordPolicy(): void
    {
        Password::defaults(fn (): Password => Password::min(8)
            ->mixedCase()
            ->numbers()
            ->symbols()
            ->rules(new BcryptSafeLength)
            ->when(app()->isProduction(), fn (Password $rule): Password => $rule->uncompromised()));
    }

    private function limitLogin(): void
    {
        RateLimiter::for('login', function (Request $request): array {
            $email = $request->input('email');

            return array_values(array_filter([
                Limit::perMinute(60)->by('login:ip:'.$request->ip()),
                is_string($email)
                    ? Limit::perMinute(30)->by('login:email:'.Email::fingerprint($email))
                    : null,
            ], static fn (?Limit $limit): bool => $limit !== null));
        });
    }

    private function limitOnboardingResend(): void
    {
        RateLimiter::for('onboarding-resend', fn (Request $request): array => [
            Limit::perMinute(5)->by($request->ip()),
            Limit::perHour(3)->by(self::emailKey($request)),
        ]);
    }

    /**
     * O provedor manda pouco e em rajada curta. O teto existe porque rota
     * pública sem limite é canal de flood, não porque o Resend seja o risco.
     */
    private function limitMailWebhook(): void
    {
        RateLimiter::for('mail-webhook', fn (Request $request): array => [
            Limit::perMinute(60)->by($request->ip()),
        ]);
    }

    /**
     * Registro no portal é a única rota pública de escrita, e desde a validação
     * de MX ela faz consulta de DNS com domínio escolhido por quem chama. O
     * cache do resolvedor desduplica repetição, mas não a rajada de domínios
     * distintos: cada domínio novo é chave nova e paga o prazo do resolvedor do
     * sistema, que não aceita timeout. O teto por IP é o freio dessa rajada.
     *
     * Só por IP, e não também por e-mail como no `login` e no
     * `password-reset`: naqueles a segunda dimensão protege conta que já
     * existe, e aqui o endereço é novo por definição, então chavear por ele não
     * limitaria nada.
     *
     * **O piso do teto por minuto é o harness de contrato do frontend**, que
     * executa treze casos desta rota em laço sequencial, sem pausa e sem tratar
     * 429. Abaixar daqui faz o harness divergir com `TOO_MANY_REQUESTS` onde o
     * stub responde 422 — quem mexer nesse número precisa mexer no harness
     * junto. Trinta por minuto ainda limita o trabalho de DNS por IP a algo
     * pequeno, e cadastro é ação que ninguém repete de verdade.
     *
     * O teto por hora tem o mesmo piso, e mais apertado: 60 contra treze casos
     * dá quatro execuções do harness por hora no mesmo IP. No CI não morde,
     * porque cada execução sobe container e banco novos e o contador não
     * atravessa, mas morde em quem roda o harness em série depurando local.
     */
    private function limitPortalRegister(): void
    {
        RateLimiter::for('portal-register', fn (Request $request): array => [
            Limit::perMinute(30)->by($request->ip()),
            Limit::perHour(60)->by($request->ip()),
        ]);
    }

    private function limitPasswordReset(): void
    {
        RateLimiter::for('password-reset', fn (Request $request): array => [
            Limit::perMinute(5)->by($request->ip()),
            Limit::perHour(10)->by(self::emailKey($request)),
        ]);
    }

    private static function emailKey(Request $request): string
    {
        $email = $request->input('email');

        return Email::fingerprint(is_string($email) ? $email : '');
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
