<?php

declare(strict_types=1);

namespace App\Models;

use App\Repositories\Contracts\UserRepositoryInterface;
use App\Services\Mail\DeliverabilityGuard;
use App\Support\Email;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Hash;
use Laravel\Passport\HasApiTokens;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, HasRoles, HasUuids, LogsActivity, SoftDeletes;

    use Notifiable {
        notify as protected notifyWithoutDeliverabilityGuard;
        notifyNow as protected notifyNowWithoutDeliverabilityGuard;
    }

    protected string $guard_name = 'api';

    protected $fillable = [
        'name',
        'email',
        'password',
        'clinic_id',
        'is_active',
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
            'birth_date' => 'date',
            'anonymized_at' => 'datetime',
            'login_locked_at' => 'datetime',
        ];
    }

    protected function email(): Attribute
    {
        return Attribute::set(
            fn (?string $value): ?string => $value === null ? null : Email::normalize($value),
        );
    }

    /**
     * Gancho que o Passport chama no Password Grant em vez de casar `email` cru.
     */
    public function findForPassport(string $username): ?self
    {
        return app(UserRepositoryInterface::class)->findByEmail($username);
    }

    /**
     * Impede login de usuários inativados pelo admin.
     * Chamado pelo Passport no Password Grant.
     */
    public function validateForPassportPasswordGrant(string $password): bool
    {
        if (! $this->is_active) {
            return false;
        }

        return Hash::check($password, $this->getAuthPassword());
    }

    /**
     * Endereço que o provedor devolveu não recebe despacho novo. A guarda fica
     * aqui, e não no envio, porque o alvo é não enfileirar: notificação em fila
     * que só descobre o bloqueio dentro do job já pagou o trabalho.
     *
     * Devolve **falso quando a guarda descartou**, e é isso que permite ao
     * chamador desfazer o que só fazia sentido com o aviso entregue. Consultar
     * a guarda antes de agir não basta: o webhook pode bloquear o endereço
     * entre a consulta e o despacho, e nessa janela o descarte silencioso
     * deixaria, por exemplo, conta travada sem via de volta. Quem não se
     * importa com a entrega simplesmente ignora o retorno.
     */
    public function notify($instance): bool
    {
        if (! $this->acceptsMailOf($instance)) {
            return false;
        }

        $this->notifyWithoutDeliverabilityGuard($instance);

        return true;
    }

    public function notifyNow($instance, ?array $channels = null): bool
    {
        if (! $this->acceptsMailOf($instance)) {
            return false;
        }

        $this->notifyNowWithoutDeliverabilityGuard($instance, $channels);

        return true;
    }

    /**
     * Só o canal de e-mail passa pela guarda: notificação que também escreve em
     * banco ou vai para broadcast não pode ser descartada por causa de uma
     * caixa devolvida, que não tem relação com esses canais.
     */
    private function acceptsMailOf(object $instance): bool
    {
        $channels = method_exists($instance, 'via') ? (array) $instance->via($this) : [];

        if (! in_array('mail', $channels, true)) {
            return true;
        }

        $address = $this->routeNotificationFor('mail', $instance);

        // Rota que não é string (o framework aceita `[endereço => nome]`) passa
        // sem guarda, de propósito: o `User` não sobrescreve o roteamento de
        // e-mail, então o fallback do framework sempre devolve o endereço.
        return ! is_string($address)
            || app(DeliverabilityGuard::class)->allows($address, $instance::class);
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly([
                'name',
                'email',
                'clinic_id',
                'is_active',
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

    public function proceduresAsProfessional(): BelongsToMany
    {
        return $this->belongsToMany(Procedure::class, 'procedure_professional');
    }
}
