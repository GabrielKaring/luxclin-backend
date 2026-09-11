<?php

declare(strict_types=1);

namespace App\Services\Observability;

use Illuminate\Log\Logger;
use Monolog\Handler\ProcessableHandlerInterface;

final class AttachPiiScrubToHandlers
{
    public function __invoke(Logger $logger): void
    {
        foreach ($logger->getLogger()->getHandlers() as $handler) {
            if ($handler instanceof ProcessableHandlerInterface) {
                $handler->pushProcessor(new ScrubPiiFromLogRecord);
            }
        }
    }
}
