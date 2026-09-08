<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Enums\BounceClassification;
use App\Models\UndeliverableAddress;
use Illuminate\Support\Carbon;

interface UndeliverableAddressRepositoryInterface
{
    public function blocking(string $address): ?UndeliverableAddress;

    public function find(string $address, bool $lock = false): ?UndeliverableAddress;

    public function record(
        string $address,
        BounceClassification $classification,
        ?Carbon $blockedUntil,
    ): UndeliverableAddress;
}
