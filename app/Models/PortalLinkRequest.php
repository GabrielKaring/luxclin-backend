<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\PortalLinkRequestStatus;
use App\Models\Concerns\HasTenantScope;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/**
 * Cadastro do portal cujo CPF bateu com uma ficha da clínica que ainda não tem
 * acesso. A ficha só ganha e-mail e senha quando a equipe aprova o pedido.
 */
class PortalLinkRequest extends Model
{
    use HasFactory, HasTenantScope, HasUuids, LogsActivity;

    protected $fillable = [
        'clinic_id',
        'client_id',
        'name',
        'email',
        'phone',
        'password_hash',
        'status',
        'decided_by',
        'decided_at',
    ];

    protected $hidden = [
        'password_hash',
    ];

    protected function casts(): array
    {
        return [
            'password_hash' => 'hashed',
            'status' => PortalLinkRequestStatus::class,
            'decided_at' => 'datetime',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['clinic_id', 'client_id', 'name', 'email', 'phone', 'status', 'decided_by', 'decided_at'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(User::class, 'client_id')->withTrashed();
    }

    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by')->withTrashed();
    }

    public function isPending(): bool
    {
        return $this->status === PortalLinkRequestStatus::Pending;
    }
}
