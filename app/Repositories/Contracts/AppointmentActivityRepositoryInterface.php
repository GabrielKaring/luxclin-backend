<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Spatie\Activitylog\Models\Activity;

interface AppointmentActivityRepositoryInterface
{
    /**
     * @param  list<string>  $statusValues
     * @return Collection<int, Activity>
     */
    public function recentForClinic(string $clinicId, CarbonInterface $since, int $limit, array $statusValues): Collection;
}
