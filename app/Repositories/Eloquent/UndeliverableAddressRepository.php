<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Models\UndeliverableAddress;
use App\Repositories\Contracts\UndeliverableAddressRepositoryInterface;
use App\Support\Email;

class UndeliverableAddressRepository implements UndeliverableAddressRepositoryInterface
{
    public function blocking(string $address): ?UndeliverableAddress
    {
        return UndeliverableAddress::query()
            ->where('address', Email::normalize($address))
            ->blocking()
            ->first();
    }
}
