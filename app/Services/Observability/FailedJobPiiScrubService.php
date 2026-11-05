<?php

declare(strict_types=1);

namespace App\Services\Observability;

use App\Repositories\Contracts\FailedJobRepositoryInterface;

class FailedJobPiiScrubService
{
    public function __construct(private readonly FailedJobRepositoryInterface $failedJobs) {}

    public function scrub(bool $dryRun): int
    {
        $changed = 0;

        foreach ($this->failedJobs->exceptions() as $id => $exception) {
            $scrubbed = PiiScrubber::exceptionReport($exception);

            if ($scrubbed === $exception) {
                continue;
            }

            $changed++;

            if (! $dryRun) {
                $this->failedJobs->updateException($id, $scrubbed);
            }
        }

        return $changed;
    }
}
