<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

trait OccupiesInterval
{
    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeOverlapping(Builder $query, CarbonInterface $start, CarbonInterface $end): Builder
    {
        return $query
            ->where('starts_at', '<', $end)
            ->where('ends_at', '>', $start);
    }

    public function overlaps(CarbonInterface $start, CarbonInterface $end): bool
    {
        return $this->starts_at->lt($end) && $this->ends_at->gt($start);
    }
}
