<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\BounceClassification;
use App\Support\Email;
use Database\Factories\UndeliverableAddressFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Endereço que o provedor devolveu e que não recebe mais despacho.
 *
 * Não usa `HasTenantScope`, ao contrário do resto dos models de negócio: o
 * registro é do provedor de e-mail, não da clínica. A justificativa está na
 * migration.
 */
class UndeliverableAddress extends Model
{
    /** @use HasFactory<UndeliverableAddressFactory> */
    use HasFactory, HasUuids;

    protected $fillable = [
        'address',
        'classification',
        'blocked_until',
        'reported_at',
    ];

    protected function casts(): array
    {
        return [
            'classification' => BounceClassification::class,
            'blocked_until' => 'datetime',
            'reported_at' => 'datetime',
        ];
    }

    /**
     * O endereço é guardado na forma canônica para que a comparação por
     * igualdade, e o índice único da coluna, valham.
     */
    protected function address(): Attribute
    {
        return Attribute::set(fn (string $address): string => Email::normalize($address));
    }

    /**
     * Registros que bloqueiam agora: os sem prazo e os cujo prazo ainda não
     * venceu. O que venceu fica na tabela como histórico, e volta a receber.
     */
    public function scopeBlocking(Builder $query): Builder
    {
        return $query->where(function (Builder $blocking): void {
            $blocking->whereNull('blocked_until')
                ->orWhere('blocked_until', '>', now());
        });
    }
}
