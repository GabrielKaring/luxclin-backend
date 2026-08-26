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
use App\Repositories\Eloquent\UserRepository;
use App\Rules\BcryptSafeLength;
use App\Support\Email;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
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
        $this->app->bind(TokenRepositoryInterface::class, TokenRepository::class);
        $this->app->bind(RefreshTokenRotationRepositoryInterface::class, RefreshTokenRotationRepository::class);
        $this->app->bind(InvitationTokenRepositoryInterface::class, InvitationTokenRepository::class);
        $this->app->bind(LoginAuditLogRepositoryInterface::class, LoginAuditLogRepository::class);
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
        $this->definePasswordPolicy();
    }

    /**
     * Sem confiar no proxy BFF, `$request->ip()` devolve o IP do servidor Next em
     * qualquer requisição, e os limites por IP passam a valer para a aplicação
     * inteira em vez de por cliente.
     *
     * Só o `X-Forwarded-For` é confiado: com o HOST confiado, `getHost()` — a raiz
     * das URLs assinadas, como as das fotos clínicas — ficaria sob controle de quem
     * chama. Em troca, o BFF tem de reescrever o `X-Forwarded-For`; se repassar o do
     * browser, o cliente escolhe o próprio balde de rate limit.
     *
     * Não mova para o `bootstrap/app.php`: lá o closure roda antes de o serviço de
     * config existir e a aplicação deixa de bootar.
     */
    private function trustBffProxy(): void
    {
        TrustProxies::at((array) config('app.trusted_proxies'));
        TrustProxies::withHeaders(Request::HEADER_X_FORWARDED_FOR);
    }

    /**
     * Política única para todas as bordas que definem senha — convite, onboarding,
     * redefinição, troca autenticada e registro público do portal. Centralizar aqui é
     * o que impede uma borda de virar a porta fraca por onde entra a senha que as
     * outras recusam.
     *
     * A checagem de vazamento consulta o Have I Been Pwned por k-anonymity (só o
     * prefixo do SHA-1 sai daqui, nunca a senha) e fica restrita à produção: em teste
     * e no ambiente local ela amarraria a validação a uma chamada de rede.
     */
    private function definePasswordPolicy(): void
    {
        Password::defaults(fn (): Password => Password::min(8)
            ->mixedCase()
            ->numbers()
            ->symbols()
            ->rules(new BcryptSafeLength)
            ->when(app()->isProduction(), fn (Password $rule): Password => $rule->uncompromised()));
    }

    /**
     * Teto bruto do login, antes de qualquer consulta ao banco ou comparação de hash. Não é
     * a política de tentativas — essa vive no `LoginThrottleService`, com contagem por conta
     * e espera crescente. Aqui só se barra volume, e por isso os números ficam bem acima dos
     * limiares da política: quem chega neste limite não é quem esqueceu a senha.
     *
     * A chave por e-mail some quando o corpo não traz `email`, em vez de hashear string
     * vazia: do contrário toda requisição malformada dividiria o mesmo balde, e enchê-lo
     * barraria o login de contas sem relação nenhuma.
     */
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

    /**
     * O recurso escasso no reenvio do convite é a caixa de entrada de quem
     * recebe, não a banda de quem pede. Limitar só por IP deixaria um atacante
     * com endereços rotativos mandando e-mail sem teto para a mesma vítima, e
     * ainda faria uma clínica atrás de NAT gastar a cota coletivamente — daí os
     * dois limites, um por origem e outro pelo e-mail alvo.
     */
    private function limitOnboardingResend(): void
    {
        RateLimiter::for('onboarding-resend', fn (Request $request): array => [
            Limit::perMinute(5)->by($request->ip()),
            Limit::perHour(3)->by(self::emailKey($request)),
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
