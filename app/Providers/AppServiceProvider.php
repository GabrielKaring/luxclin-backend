<?php

declare(strict_types=1);

namespace App\Providers;

use App\Listeners\CountSentMail;
use App\Models\Clinic;
use App\Models\ClinicSubscription;
use App\OAuth\ActiveUserProvider;
use App\OAuth\Grants\ClinicOnboardingGrant;
use App\Policies\ProfessionalPolicy;
use App\Repositories\Contracts\AppointmentActivityRepositoryInterface;
use App\Repositories\Contracts\AppointmentReminderRepositoryInterface;
use App\Repositories\Contracts\AppointmentRepositoryInterface;
use App\Repositories\Contracts\BillingAuditRepositoryInterface;
use App\Repositories\Contracts\BillingCheckoutRepositoryInterface;
use App\Repositories\Contracts\BillingPaymentRepositoryInterface;
use App\Repositories\Contracts\BillingPriceRepositoryInterface;
use App\Repositories\Contracts\BillingRefusedRenewalRepositoryInterface;
use App\Repositories\Contracts\BillingWebhookEventRepositoryInterface;
use App\Repositories\Contracts\ClientAlertRepositoryInterface;
use App\Repositories\Contracts\ClientDocumentRepositoryInterface;
use App\Repositories\Contracts\ClientExportAuditRepositoryInterface;
use App\Repositories\Contracts\ClientExportRepositoryInterface;
use App\Repositories\Contracts\ClientNoteRepositoryInterface;
use App\Repositories\Contracts\ClientRepositoryInterface;
use App\Repositories\Contracts\ClinicalRecordRepositoryInterface;
use App\Repositories\Contracts\ClinicBusinessHourRepositoryInterface;
use App\Repositories\Contracts\ClinicNoticeMarkRepositoryInterface;
use App\Repositories\Contracts\ClinicPurgeRepositoryInterface;
use App\Repositories\Contracts\ClinicRegistrationIntentRepositoryInterface;
use App\Repositories\Contracts\ClinicRepositoryInterface;
use App\Repositories\Contracts\ClinicSubscriptionRepositoryInterface;
use App\Repositories\Contracts\CommissionRepositoryInterface;
use App\Repositories\Contracts\ConflictBlockedEventRepositoryInterface;
use App\Repositories\Contracts\DataSubjectRequestRepositoryInterface;
use App\Repositories\Contracts\EquipmentRepositoryInterface;
use App\Repositories\Contracts\FailedJobRepositoryInterface;
use App\Repositories\Contracts\FeatureSnapshotRepositoryInterface;
use App\Repositories\Contracts\FeatureSourceRepositoryInterface;
use App\Repositories\Contracts\InvitationTokenRepositoryInterface;
use App\Repositories\Contracts\LoginAuditLogRepositoryInterface;
use App\Repositories\Contracts\MailUsageRepositoryInterface;
use App\Repositories\Contracts\MaintenanceWindowRepositoryInterface;
use App\Repositories\Contracts\MedicalRecordAuditRepositoryInterface;
use App\Repositories\Contracts\PendingFileDeletionRepositoryInterface;
use App\Repositories\Contracts\PermissionAuditRepositoryInterface;
use App\Repositories\Contracts\PortalLinkRequestRepositoryInterface;
use App\Repositories\Contracts\PortalRegistrationIntentRepositoryInterface;
use App\Repositories\Contracts\PrivacyAuditRepositoryInterface;
use App\Repositories\Contracts\ProcedureRepositoryInterface;
use App\Repositories\Contracts\ProcedureSequenceRepositoryInterface;
use App\Repositories\Contracts\ProfessionalAbsenceRepositoryInterface;
use App\Repositories\Contracts\ProfessionalProfileRepositoryInterface;
use App\Repositories\Contracts\RefreshTokenRotationRepositoryInterface;
use App\Repositories\Contracts\RoleRepositoryInterface;
use App\Repositories\Contracts\RoomRepositoryInterface;
use App\Repositories\Contracts\SetupGuideRepositoryInterface;
use App\Repositories\Contracts\TokenRepositoryInterface;
use App\Repositories\Contracts\TrialAuditRepositoryInterface;
use App\Repositories\Contracts\TrialFingerprintRepositoryInterface;
use App\Repositories\Contracts\UndeliverableAddressRepositoryInterface;
use App\Repositories\Contracts\UserRepositoryInterface;
use App\Repositories\Eloquent\AppointmentActivityRepository;
use App\Repositories\Eloquent\AppointmentReminderRepository;
use App\Repositories\Eloquent\AppointmentRepository;
use App\Repositories\Eloquent\BillingAuditRepository;
use App\Repositories\Eloquent\BillingCheckoutRepository;
use App\Repositories\Eloquent\BillingPaymentRepository;
use App\Repositories\Eloquent\BillingPriceRepository;
use App\Repositories\Eloquent\BillingRefusedRenewalRepository;
use App\Repositories\Eloquent\BillingWebhookEventRepository;
use App\Repositories\Eloquent\ClientAlertRepository;
use App\Repositories\Eloquent\ClientDocumentRepository;
use App\Repositories\Eloquent\ClientExportAuditRepository;
use App\Repositories\Eloquent\ClientExportRepository;
use App\Repositories\Eloquent\ClientNoteRepository;
use App\Repositories\Eloquent\ClientRepository;
use App\Repositories\Eloquent\ClinicalRecordRepository;
use App\Repositories\Eloquent\ClinicBusinessHourRepository;
use App\Repositories\Eloquent\ClinicNoticeMarkRepository;
use App\Repositories\Eloquent\ClinicPurgeRepository;
use App\Repositories\Eloquent\ClinicRegistrationIntentRepository;
use App\Repositories\Eloquent\ClinicRepository;
use App\Repositories\Eloquent\ClinicSubscriptionRepository;
use App\Repositories\Eloquent\CommissionRepository;
use App\Repositories\Eloquent\ConflictBlockedEventRepository;
use App\Repositories\Eloquent\DataSubjectRequestRepository;
use App\Repositories\Eloquent\EquipmentRepository;
use App\Repositories\Eloquent\FailedJobRepository;
use App\Repositories\Eloquent\FeatureSnapshotRepository;
use App\Repositories\Eloquent\FeatureSourceRepository;
use App\Repositories\Eloquent\InvitationTokenRepository;
use App\Repositories\Eloquent\LoginAuditLogRepository;
use App\Repositories\Eloquent\MailUsageRepository;
use App\Repositories\Eloquent\MaintenanceWindowRepository;
use App\Repositories\Eloquent\MedicalRecordAuditRepository;
use App\Repositories\Eloquent\PendingFileDeletionRepository;
use App\Repositories\Eloquent\PermissionAuditRepository;
use App\Repositories\Eloquent\PortalLinkRequestRepository;
use App\Repositories\Eloquent\PortalRegistrationIntentRepository;
use App\Repositories\Eloquent\PrivacyAuditRepository;
use App\Repositories\Eloquent\ProcedureRepository;
use App\Repositories\Eloquent\ProcedureSequenceRepository;
use App\Repositories\Eloquent\ProfessionalAbsenceRepository;
use App\Repositories\Eloquent\ProfessionalProfileRepository;
use App\Repositories\Eloquent\RefreshTokenRotationRepository;
use App\Repositories\Eloquent\RoleRepository;
use App\Repositories\Eloquent\RoomRepository;
use App\Repositories\Eloquent\SetupGuideRepository;
use App\Repositories\Eloquent\TokenRepository;
use App\Repositories\Eloquent\TrialAuditRepository;
use App\Repositories\Eloquent\TrialFingerprintRepository;
use App\Repositories\Eloquent\UndeliverableAddressRepository;
use App\Repositories\Eloquent\UserRepository;
use App\Rules\BcryptSafeLength;
use App\Services\Analytics\Contracts\NextProcedureClientInterface;
use App\Services\Analytics\Contracts\PropensityClientInterface;
use App\Services\Analytics\HttpNextProcedureClient;
use App\Services\Analytics\HttpPropensityClient;
use App\Services\Billing\AbacatePay\HttpAbacatePayClient;
use App\Services\Billing\Contracts\PaymentGatewayInterface;
use App\Services\Billing\EntitlementService;
use App\Services\Mail\Contracts\MxResolverInterface;
use App\Services\Mail\DnsMxResolver;
use App\Services\Observability\PiiScrubbingFailedJobProvider;
use App\Services\Pdf\Contracts\PdfRendererInterface;
use App\Services\Pdf\DompdfRenderer;
use App\Services\Queue\WorkerHeartbeatService;
use App\Support\Credential;
use App\Support\Email;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Queue\Failed\FailedJobProviderInterface;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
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
        Passport::ignoreRoutes();

        $this->app->bind(ClientAlertRepositoryInterface::class, ClientAlertRepository::class);
        $this->app->bind(ClientNoteRepositoryInterface::class, ClientNoteRepository::class);
        $this->app->bind(ClientDocumentRepositoryInterface::class, ClientDocumentRepository::class);
        $this->app->bind(ClientExportRepositoryInterface::class, ClientExportRepository::class);
        $this->app->bind(MaintenanceWindowRepositoryInterface::class, MaintenanceWindowRepository::class);
        $this->app->bind(RoomRepositoryInterface::class, RoomRepository::class);
        $this->app->bind(EquipmentRepositoryInterface::class, EquipmentRepository::class);
        $this->app->bind(ClinicalRecordRepositoryInterface::class, ClinicalRecordRepository::class);
        $this->app->bind(ProcedureRepositoryInterface::class, ProcedureRepository::class);
        $this->app->bind(AppointmentRepositoryInterface::class, AppointmentRepository::class);
        $this->app->bind(AppointmentActivityRepositoryInterface::class, AppointmentActivityRepository::class);
        $this->app->bind(AppointmentReminderRepositoryInterface::class, AppointmentReminderRepository::class);
        $this->app->bind(ConflictBlockedEventRepositoryInterface::class, ConflictBlockedEventRepository::class);
        $this->app->bind(UserRepositoryInterface::class, UserRepository::class);
        $this->app->bind(RoleRepositoryInterface::class, RoleRepository::class);
        $this->app->bind(ProfessionalProfileRepositoryInterface::class, ProfessionalProfileRepository::class);
        $this->app->bind(ProfessionalAbsenceRepositoryInterface::class, ProfessionalAbsenceRepository::class);
        $this->app->bind(CommissionRepositoryInterface::class, CommissionRepository::class);
        $this->app->bind(ClientRepositoryInterface::class, ClientRepository::class);
        $this->app->bind(ClinicRepositoryInterface::class, ClinicRepository::class);
        $this->app->bind(ClinicRegistrationIntentRepositoryInterface::class, ClinicRegistrationIntentRepository::class);
        $this->app->bind(PortalRegistrationIntentRepositoryInterface::class, PortalRegistrationIntentRepository::class);
        $this->app->bind(PortalLinkRequestRepositoryInterface::class, PortalLinkRequestRepository::class);
        $this->app->bind(ClinicBusinessHourRepositoryInterface::class, ClinicBusinessHourRepository::class);
        $this->app->bind(ClinicPurgeRepositoryInterface::class, ClinicPurgeRepository::class);
        $this->app->bind(DataSubjectRequestRepositoryInterface::class, DataSubjectRequestRepository::class);
        $this->app->bind(UndeliverableAddressRepositoryInterface::class, UndeliverableAddressRepository::class);
        $this->app->bind(PendingFileDeletionRepositoryInterface::class, PendingFileDeletionRepository::class);
        $this->app->bind(TokenRepositoryInterface::class, TokenRepository::class);
        $this->app->bind(RefreshTokenRotationRepositoryInterface::class, RefreshTokenRotationRepository::class);
        $this->app->bind(InvitationTokenRepositoryInterface::class, InvitationTokenRepository::class);
        $this->app->bind(LoginAuditLogRepositoryInterface::class, LoginAuditLogRepository::class);
        $this->app->bind(MedicalRecordAuditRepositoryInterface::class, MedicalRecordAuditRepository::class);
        $this->app->bind(PrivacyAuditRepositoryInterface::class, PrivacyAuditRepository::class);
        $this->app->bind(ClientExportAuditRepositoryInterface::class, ClientExportAuditRepository::class);
        $this->app->bind(PermissionAuditRepositoryInterface::class, PermissionAuditRepository::class);
        $this->app->bind(TrialAuditRepositoryInterface::class, TrialAuditRepository::class);
        $this->app->bind(BillingAuditRepositoryInterface::class, BillingAuditRepository::class);
        $this->app->bind(TrialFingerprintRepositoryInterface::class, TrialFingerprintRepository::class);
        $this->app->bind(ClinicSubscriptionRepositoryInterface::class, ClinicSubscriptionRepository::class);
        $this->app->bind(BillingPriceRepositoryInterface::class, BillingPriceRepository::class);
        $this->app->bind(BillingCheckoutRepositoryInterface::class, BillingCheckoutRepository::class);
        $this->app->bind(BillingPaymentRepositoryInterface::class, BillingPaymentRepository::class);
        $this->app->bind(BillingRefusedRenewalRepositoryInterface::class, BillingRefusedRenewalRepository::class);
        $this->app->bind(ClinicNoticeMarkRepositoryInterface::class, ClinicNoticeMarkRepository::class);
        $this->app->bind(BillingWebhookEventRepositoryInterface::class, BillingWebhookEventRepository::class);
        $this->app->bind(FeatureSnapshotRepositoryInterface::class, FeatureSnapshotRepository::class);
        $this->app->bind(FeatureSourceRepositoryInterface::class, FeatureSourceRepository::class);
        $this->app->bind(ProcedureSequenceRepositoryInterface::class, ProcedureSequenceRepository::class);
        $this->app->bind(SetupGuideRepositoryInterface::class, SetupGuideRepository::class);
        $this->app->bind(MailUsageRepositoryInterface::class, MailUsageRepository::class);
        $this->app->bind(FailedJobRepositoryInterface::class, FailedJobRepository::class);

        $this->app->bind(MxResolverInterface::class, DnsMxResolver::class);
        $this->app->bind(PdfRendererInterface::class, DompdfRenderer::class);
        $this->app->bind(PropensityClientInterface::class, HttpPropensityClient::class);
        $this->app->bind(NextProcedureClientInterface::class, HttpNextProcedureClient::class);
        $this->app->bind(PaymentGatewayInterface::class, HttpAbacatePayClient::class);

        $this->app->singleton(WorkerHeartbeatService::class);
        $this->app->scoped(EntitlementService::class);

        $this->app->extend('queue.failer', fn (FailedJobProviderInterface $failer): PiiScrubbingFailedJobProvider => new PiiScrubbingFailedJobProvider($failer));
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
        $this->resolveOnlyActiveUsers();
        $this->limitLogin();
        $this->limitOnboardingResend();
        $this->limitPasswordReset();
        $this->limitEmailChange();
        $this->limitPasswordChange();
        $this->limitInviteResend();
        $this->limitMailWebhook();
        $this->limitPortalRegister();
        $this->limitClinicRegistration();
        $this->limitAuthenticatedRoutes();
        $this->limitClinicalUpload();
        $this->limitFinancialExport();
        $this->limitMedicalRecordExport();
        $this->limitClientsExport();
        $this->limitTokenRefresh();
        $this->limitCredentialExchange();
        $this->limitInternalFeatureStore();
        $this->limitBillingCheckout();
        $this->limitBillingVerify();
        $this->limitBillingWebhook();
        $this->definePasswordPolicy();
        $this->defineAbilities();
        $this->recordWorkerHeartbeat();
        $this->countSentMail();
        $this->forgetPlanModulesOnWrite();
    }

    private function defineAbilities(): void
    {
        Gate::define('create-professional', [ProfessionalPolicy::class, 'create']);
        Gate::define('view-professional', [ProfessionalPolicy::class, 'view']);
        Gate::define('update-professional', [ProfessionalPolicy::class, 'update']);
        Gate::define('change-professional-activation', [ProfessionalPolicy::class, 'changeActivation']);
    }

    private function trustBffProxy(): void
    {
        TrustProxies::at((array) config('app.trusted_proxies'));
        TrustProxies::withHeaders(Request::HEADER_X_FORWARDED_FOR);
    }

    private function countSentMail(): void
    {
        Event::listen(MessageSent::class, CountSentMail::class);
    }

    private function recordWorkerHeartbeat(): void
    {
        Queue::looping(fn () => app(WorkerHeartbeatService::class)->beat());
    }

    // Os módulos que o EntitlementService guarda por clínica valem até a próxima gravação da clínica
    // ou da assinatura dela, inclusive dentro da mesma requisição, do mesmo job ou do mesmo comando.
    private function forgetPlanModulesOnWrite(): void
    {
        $forget = function (?string $clinicId): void {
            if ($clinicId !== null && $this->app->resolved(EntitlementService::class)) {
                $this->app->make(EntitlementService::class)->forget($clinicId);
            }
        };

        Clinic::saved(fn (Clinic $clinic) => $forget($clinic->id));
        Clinic::deleted(fn (Clinic $clinic) => $forget($clinic->id));
        ClinicSubscription::saved(fn (ClinicSubscription $subscription) => $forget($subscription->clinic_id));
        ClinicSubscription::deleted(fn (ClinicSubscription $subscription) => $forget($subscription->clinic_id));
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

    private function limitEmailChange(): void
    {
        RateLimiter::for('email-change', fn (Request $request): array => [
            Limit::perMinute(5)->by($request->ip()),
            Limit::perHour(3)->by(self::userKey($request, 'email-change')),
        ]);
    }

    private function limitPasswordChange(): void
    {
        RateLimiter::for('password-change', fn (Request $request): array => [
            Limit::perMinute(5)->by(self::userKey($request, 'password-change:minute')),
            Limit::perHour(10)->by(self::userKey($request, 'password-change:hour')),
        ]);
    }

    /**
     * O limiter roda antes do binding, então o convidado entra pela UUID crua da rota.
     * A clínica de quem reenvia entra na chave para que outra clínica não gaste o balde.
     */
    private function limitInviteResend(): void
    {
        RateLimiter::for('invite-resend', fn (Request $request): array => [
            Limit::perHour(3)->by('invite-resend:invitee:'.$request->user()->clinic_id.':'.$request->route()->originalParameter('user')),
            Limit::perHour(20)->by(self::userKey($request, 'invite-resend:author')),
        ]);
    }

    private function limitMailWebhook(): void
    {
        RateLimiter::for('mail-webhook', fn (Request $request): array => [
            Limit::perMinute(60)->by($request->ip()),
        ]);
    }

    private function limitPortalRegister(): void
    {
        RateLimiter::for('portal-register', fn (Request $request): array => self::withAddressLimit($request, 'portal-register', [
            Limit::perMinute(30)->by('portal-register:minute:'.$request->ip()),
            Limit::perHour(60)->by('portal-register:hour:'.$request->ip()),
        ]));
    }

    private function limitClinicRegistration(): void
    {
        RateLimiter::for('clinic-registration', fn (Request $request): array => self::withAddressLimit($request, 'clinic-registration', [
            Limit::perMinute(5)->by('clinic-registration:ip:minute:'.$request->ip()),
            Limit::perHour(20)->by('clinic-registration:ip:hour:'.$request->ip()),
        ]));
    }

    private function limitPasswordReset(): void
    {
        RateLimiter::for('password-reset', fn (Request $request): array => [
            Limit::perMinute(5)->by($request->ip()),
            Limit::perHour(10)->by(self::emailKey($request)),
        ]);
    }

    private function limitAuthenticatedRoutes(): void
    {
        RateLimiter::for('authenticated', function (Request $request): array {
            $isRead = $request->isMethodSafe();

            $perMinute = (int) config($isRead
                ? 'auth.route_throttle.read_per_minute'
                : 'auth.route_throttle.write_per_minute');

            return [
                Limit::perMinute($perMinute)->by(self::userKey($request, $isRead ? 'read' : 'write')),
            ];
        });
    }

    private function limitClinicalUpload(): void
    {
        RateLimiter::for('clinical-upload', fn (Request $request): array => [
            Limit::perMinute((int) config('auth.route_throttle.upload_per_minute'))
                ->by(self::userKey($request, 'clinical-upload')),
        ]);
    }

    private function limitFinancialExport(): void
    {
        RateLimiter::for('financial-export', fn (Request $request): array => [
            Limit::perMinute((int) config('auth.route_throttle.export_per_minute'))
                ->by(self::userKey($request, 'financial-export:minute')),
            Limit::perHour((int) config('auth.route_throttle.export_per_hour'))
                ->by(self::userKey($request, 'financial-export:hour')),
        ]);
    }

    private function limitMedicalRecordExport(): void
    {
        RateLimiter::for('medical-record-export', fn (Request $request): array => [
            Limit::perMinute((int) config('auth.route_throttle.export_per_minute'))
                ->by(self::userKey($request, 'medical-record-export:minute')),
            Limit::perHour((int) config('auth.route_throttle.export_per_hour'))
                ->by(self::userKey($request, 'medical-record-export:hour')),
        ]);
    }

    private function limitClientsExport(): void
    {
        RateLimiter::for('clients-export', fn (Request $request): array => [
            Limit::perMinute((int) config('auth.route_throttle.export_per_minute'))
                ->by(self::userKey($request, 'clients-export:minute')),
            Limit::perHour((int) config('auth.route_throttle.export_per_hour'))
                ->by(self::userKey($request, 'clients-export:hour')),
        ]);
    }

    /**
     * A renovação de sessão é pública e não tem usuário para chavear, então o teto
     * aperta pelo resumo do próprio refresh token: ele identifica a sessão, e uma
     * sessão que renova dez vezes num minuto está quebrada ou replayando.
     */
    private function limitTokenRefresh(): void
    {
        RateLimiter::for('token-refresh', function (Request $request): array {
            $token = $request->input('refresh_token');

            return array_values(array_filter([
                is_string($token) && $token !== ''
                    ? Limit::perMinute((int) config('auth.credential_throttle.refresh_per_session_minute'))
                        ->by('token-refresh:session:'.Credential::fingerprint($token))
                    : null,
                Limit::perMinute((int) config('auth.credential_throttle.refresh_per_ip_minute'))
                    ->by('token-refresh:ip:'.$request->ip()),
            ], static fn (?Limit $limit): bool => $limit !== null));
        });
    }

    /**
     * Definição de senha por convite, redefinição e abertura da sessão de onboarding
     * trocam um token de uso único por sessão. O aperto fica no resumo do token, que é
     * o que representa aquele convite; o IP entra só como piso, porque token aleatório
     * sempre abre balde novo e sem ele ninguém cobraria o custo de quem manda lixo.
     */
    private function limitCredentialExchange(): void
    {
        RateLimiter::for('credential-exchange', function (Request $request): array {
            $token = $request->input('token');

            return array_values(array_filter([
                is_string($token) && $token !== ''
                    ? Limit::perHour((int) config('auth.credential_throttle.exchange_per_token_hour'))
                        ->by('credential-exchange:token:'.Credential::fingerprint($token))
                    : null,
                Limit::perMinute((int) config('auth.credential_throttle.exchange_per_ip_minute'))
                    ->by('credential-exchange:ip:minute:'.$request->ip()),
                Limit::perHour((int) config('auth.credential_throttle.exchange_per_ip_hour'))
                    ->by('credential-exchange:ip:hour:'.$request->ip()),
            ], static fn (?Limit $limit): bool => $limit !== null));
        });
    }

    private function limitInternalFeatureStore(): void
    {
        RateLimiter::for('internal-feature-store', function (Request $request): array {
            $perMinute = max(1, (int) config('ml.internal_rate_limit_per_minute'));

            return [
                Limit::perMinute($perMinute)
                    ->by('internal-feature-store:tenant:'.(string) $request->header('X-Tenant-Id')),
                Limit::perMinute($perMinute)
                    ->by('internal-feature-store:ip:'.$request->ip()),
            ];
        });
    }

    private function limitBillingCheckout(): void
    {
        RateLimiter::for('billing-checkout', fn (Request $request): array => [
            Limit::perMinute(5)->by(self::userKey($request, 'billing-checkout:minute')),
            Limit::perHour(30)->by(self::userKey($request, 'billing-checkout:hour')),
        ]);
    }

    // Cada verificação consulta o gateway: o botão não pode virar martelo na API dele.
    private function limitBillingVerify(): void
    {
        RateLimiter::for('billing-verify', fn (Request $request): array => [
            Limit::perMinute(3)->by(self::userKey($request, 'billing-verify:minute')),
            Limit::perHour(20)->by(self::userKey($request, 'billing-verify:hour')),
        ]);
    }

    private function limitBillingWebhook(): void
    {
        RateLimiter::for('billing-webhook', fn (Request $request): array => [
            Limit::perMinute(120)->by('billing-webhook:'.$request->ip()),
        ]);
    }

    /** Prefixo por balde: estourar um limiter não pode consumir o orçamento de outro. */
    private static function userKey(Request $request, string $bucket): string
    {
        return $bucket.':'.$request->user()->getAuthIdentifier();
    }

    /**
     * Acrescenta aos tetos por IP o de 3 por hora por endereço digitado. A
     * chave é o `Email::fingerprint`, sem consulta ao banco: endereço com e sem
     * conta gastam o balde do mesmo jeito.
     *
     * @param  list<Limit>  $ipLimits
     * @return list<Limit>
     */
    private static function withAddressLimit(Request $request, string $bucket, array $ipLimits): array
    {
        $email = $request->input('email');

        if (! is_string($email) || $email === '') {
            return $ipLimits;
        }

        return [...$ipLimits, Limit::perHour(3)->by($bucket.':email:'.Email::fingerprint($email))];
    }

    private static function emailKey(Request $request): string
    {
        $email = $request->input('email');

        return Email::fingerprint(is_string($email) ? $email : '');
    }

    private function resolveOnlyActiveUsers(): void
    {
        Auth::provider('active-eloquent', fn (Application $app, array $config): ActiveUserProvider => new ActiveUserProvider($app['hash'], $config['model']));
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
