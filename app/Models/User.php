<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\UserFactory;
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
    use HasApiTokens, HasFactory, HasRoles, HasUuids, LogsActivity, Notifiable, SoftDeletes;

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
        ];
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
