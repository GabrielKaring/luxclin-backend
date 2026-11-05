<?php

declare(strict_types=1);

namespace App\Services\Observability;

use DateTimeInterface;
use Illuminate\Queue\Failed\CountableFailedJobProvider;
use Illuminate\Queue\Failed\FailedJobProviderInterface;
use Illuminate\Queue\Failed\PrunableFailedJobProvider;
use LogicException;
use Throwable;

final class PiiScrubbingFailedJobProvider implements CountableFailedJobProvider, FailedJobProviderInterface, PrunableFailedJobProvider
{
    public function __construct(
        private readonly FailedJobProviderInterface $failer,
    ) {}

    /**
     * @param  string  $connection
     * @param  string  $queue
     * @param  string  $payload
     * @param  Throwable  $exception
     */
    public function log($connection, $queue, $payload, $exception)
    {
        return $this->failer->log($connection, $queue, $payload, PiiScrubber::throwableReport($exception));
    }

    public function ids($queue = null)
    {
        return $this->failer->ids($queue);
    }

    public function all()
    {
        return $this->failer->all();
    }

    public function find($id)
    {
        return $this->failer->find($id);
    }

    public function forget($id)
    {
        return $this->failer->forget($id);
    }

    public function flush($hours = null)
    {
        $this->failer->flush($hours);
    }

    public function count($connection = null, $queue = null)
    {
        if (! $this->failer instanceof CountableFailedJobProvider) {
            throw new LogicException(sprintf('O registro de jobs falhos %s não conta as linhas.', $this->failer::class));
        }

        return $this->failer->count($connection, $queue);
    }

    public function prune(DateTimeInterface $before)
    {
        if (! $this->failer instanceof PrunableFailedJobProvider) {
            throw new LogicException(sprintf('O registro de jobs falhos %s não permite prune.', $this->failer::class));
        }

        return $this->failer->prune($before);
    }
}
