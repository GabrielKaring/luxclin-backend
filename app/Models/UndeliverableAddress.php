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


class UndeliverableAddress extends Model
{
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

    protected function address(): Attribute
    {
        return Attribute::set(fn (string $address): string => Email::normalize($address));
    }

    public function scopeBlocking(Builder $query): Builder
    {
        return $query->where(function (Builder $blocking): void {
            $blocking->whereNull('blocked_until')
                ->orWhere('blocked_until', '>', now());
        });
    }
}
