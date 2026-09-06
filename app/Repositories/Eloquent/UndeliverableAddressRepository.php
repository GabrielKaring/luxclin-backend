<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Enums\BounceClassification;
use App\Models\UndeliverableAddress;
use App\Repositories\Contracts\UndeliverableAddressRepositoryInterface;
use App\Support\Email;
use Illuminate\Support\Carbon;

class UndeliverableAddressRepository implements UndeliverableAddressRepositoryInterface
{
    public function blocking(string $address): ?UndeliverableAddress
    {
        return UndeliverableAddress::query()
            ->where('address', Email::normalize($address))
            ->blocking()
            ->first();
    }

    public function find(string $address, bool $lock = false): ?UndeliverableAddress
    {
        return UndeliverableAddress::query()
            ->where('address', Email::normalize($address))
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->first();
    }

    public function record(
        string $address,
        BounceClassification $classification,
        ?Carbon $blockedUntil,
    ): UndeliverableAddress {
        return UndeliverableAddress::updateOrCreate(
            ['address' => Email::normalize($address)],
            [
                'classification' => $classification,
                'blocked_until' => $blockedUntil,
                'reported_at' => now(),
            ],
        );
    }
}
