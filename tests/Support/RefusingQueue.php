<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Queue\Connectors\ConnectorInterface;
use Illuminate\Queue\NullQueue;
use RuntimeException;

/**
 * Fila que recusa toda publicação, imitando o broker fora do ar no momento do
 * dispatch. Não reproduz recusa parcial nem timeout: falha na hora, sempre.
 */
final class RefusingQueue extends NullQueue implements ConnectorInterface
{
    public function connect(array $config): static
    {
        return $this;
    }

    public function push($job, $data = '', $queue = null)
    {
        throw new RuntimeException('fila indisponível');
    }

    public function later($delay, $job, $data = '', $queue = null)
    {
        throw new RuntimeException('fila indisponível');
    }
}
