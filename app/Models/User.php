<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\Gender;
use App\Enums\PermissionName;
use App\Models\Scopes\CurrentClinicScope;
use App\Repositories\Contracts\UserRepositoryInterface;
use App\Services\Billing\EntitlementService;
use App\Services\Mail\DeliverabilityGuard;
use App\Services\Mail\MailConfigurationGuard;
use App\Support\Email;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Passport\HasApiTokens;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, HasUuids, LogsActivity, SoftDeletes;

    use HasRoles {
        hasPermissionTo as private hasPermissionToIgnoringPlan;
    }
    use Notifiable {
        notify as protected notifyWithoutDeliverabilityGuard;
        notifyNow as protected notifyNowWithoutDeliverabilityGuard;
    }

    protected string $guard_name = 'api';

    protected $fillable = [
        'name',
        'email',
        'pending_email',
        'password',
        'clinic_id',
        'is_active',
        'is_vip',
        'cpf',
        'phone',
        'birth_date',
        'gender',
        'notes',
        'guardian_name',
        'guardian_cpf',
        'anonymized_at',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'is_vip' => 'boolean',
            'birth_date' => 'date',
            'gender' => Gender::class,
            'anonymized_at' => 'datetime',
            'login_locked_at' => 'datetime',
            'setup_tour_completed_at' => 'datetime',
        ];
    }

    protected function email(): Attribute
    {
        return Attribute::set(
            fn (?string $value): ?string => $value === null ? null : Email::normalize($value),
        );
    }

    // Sem global scope no User: login, Passport e convite o buscam antes de haver clínica no contexto.
    // O binding de rota é que precisa do escopo, e por ele id de outra clínica dá 404. Sobrescrever o
    // método tira a guarda de UUID do HasUuids, então ela volta aqui: id que não é UUID também dá 404.
    public function resolveRouteBindingQuery($query, $value, $field = null)
    {
        if (($field ?? $this->getRouteKeyName()) === $this->getKeyName() && ! $this->isValidUniqueId($value)) {
            $this->handleInvalidUniqueId($value, $field);
        }

        return parent::resolveRouteBindingQuery($query, $value, $field)
            ->where(fn (Builder $scoped) => (new CurrentClinicScope)->apply($scoped, $this));
    }

    // Conta inexistente ou inativa paga a mesma conferência de senha que a senha errada, para o tempo de
    // resposta do login não revelar quais e-mails têm conta.
    public function findForPassport(string $username): ?self
    {
        $user = app(UserRepositoryInterface::class)->findByEmail($username);

        if ($user === null) {
            Hash::check($username, self::decoyPasswordHash());
        }

        return $user;
    }

    public function validateForPassportPasswordGrant(string $password): bool
    {
        $matches = Hash::check($password, $this->getAuthPassword());

        return $matches && $this->is_active;
    }

    private static function decoyPasswordHash(): string
    {
        return Cache::rememberForever(
            'auth:decoy-password-hash:'.config('hashing.bcrypt.rounds'),
            fn (): string => Hash::make(Str::random(40)),
        );
    }

    // Ponto único de checagem do Spatie: o Gate::before dele, o middleware permission: e o can() passam por
    // aqui. A permissão gravada fica intacta; só o plano da clínica a desliga enquanto o módulo estiver fora.
    public function hasPermissionTo($permission, $guardName = null): bool
    {
        if (! $this->hasPermissionToIgnoringPlan($permission, $guardName)) {
            return false;
        }

        $module = PermissionName::tryFrom($this->filterPermission($permission, $guardName)->name)?->planModule();

        return $module === null || app(EntitlementService::class)->hasModuleInClinic($this->clinic_id, $module);
    }

    public function notify($instance): bool
    {
        if (! $this->mayDispatchMailOf($instance)) {
            return false;
        }

        $this->notifyWithoutDeliverabilityGuard($instance);

        return true;
    }

    public function notifyNow($instance, ?array $channels = null): bool
    {
        if (! $this->mayDispatchMailOf($instance)) {
            return false;
        }

        $this->notifyNowWithoutDeliverabilityGuard($instance, $channels);

        return true;
    }

    private function mayDispatchMailOf(object $instance): bool
    {
        $channels = method_exists($instance, 'via') ? (array) $instance->via($this) : [];

        if (! in_array('mail', $channels, true)) {
            return true;
        }

        app(MailConfigurationGuard::class)->ensureCanDispatch();

        $address = $this->routeNotificationFor('mail', $instance);

        return ! is_string($address)
            || app(DeliverabilityGuard::class)->allows($address, $instance::class);
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly([
                'name',
                'email',
                'pending_email',
                'clinic_id',
                'is_active',
                'is_vip',
                'cpf',
                'phone',
                'birth_date',
                'gender',
                'guardian_name',
                'guardian_cpf',
                'anonymized_at',
                'login_locked_at',
            ])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class);
    }

    public function appointmentsAsClient(): HasMany
    {
        return $this->hasMany(Appointment::class, 'client_id');
    }

    public function appointmentsAsProfessional(): HasMany
    {
        return $this->hasMany(Appointment::class, 'professional_id');
    }

    public function proceduresAsProfessional(): BelongsToMany
    {
        return $this->belongsToMany(Procedure::class, 'procedure_professional');
    }

    public function professionalProfile(): HasOne
    {
        return $this->hasOne(ProfessionalProfile::class);
    }

    /**
     * Ausência em curso agora. Ausências do mesmo profissional não se sobrepõem,
     * então há no máximo uma.
     */
    public function currentAbsence(): HasOne
    {
        $now = now();

        return $this->hasOne(ProfessionalAbsence::class)
            ->where('starts_at', '<=', $now)
            ->where('ends_at', '>', $now);
    }

    /**
     * A ausência com o menor início futuro.
     */
    public function nextAbsence(): HasOne
    {
        $now = now();

        return $this->hasOne(ProfessionalAbsence::class)
            ->where('starts_at', fn (QueryBuilder $earliest) => $earliest
                ->from('professional_absences as upcoming')
                ->selectRaw('min(upcoming.starts_at)')
                ->whereColumn('upcoming.clinic_id', 'professional_absences.clinic_id')
                ->whereColumn('upcoming.user_id', 'professional_absences.user_id')
                ->where('upcoming.starts_at', '>', $now));
    }

    public function seesFullPatientIdentity(): bool
    {
        return $this->can(PermissionName::PatientsViewIdentity->value);
    }

    public function seesAppointmentPrice(): bool
    {
        return $this->canAny([
            PermissionName::FinancialViewReports->value,
            PermissionName::AppointmentsViewAll->value,
            PermissionName::PatientsViewOwnPortal->value,
        ]);
    }
}
