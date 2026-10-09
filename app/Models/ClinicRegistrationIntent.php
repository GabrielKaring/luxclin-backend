<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Email;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ClinicRegistrationIntent extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = [
        'clinic_name',
        'owner_name',
        'email',
        'token_hash',
        'terms_version',
        'terms_accepted_at',
        'terms_accepted_ip',
        'expires_at',
    ];

    protected $hidden = [
        'token_hash',
    ];

    protected function casts(): array
    {
        return [
            'terms_accepted_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    protected function email(): Attribute
    {
        return Attribute::set(fn (string $email): string => Email::normalize($email));
    }
}
