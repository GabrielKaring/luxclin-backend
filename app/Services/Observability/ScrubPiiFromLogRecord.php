<?php

declare(strict_types=1);

namespace App\Services\Observability;

use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

final class ScrubPiiFromLogRecord implements ProcessorInterface
{
    public function __invoke(LogRecord $record): LogRecord
    {
        return $record->with(
            message: PiiScrubber::text($record->message),
            context: PiiScrubber::values($record->context, describeThrowables: true),
            extra: PiiScrubber::values($record->extra, describeThrowables: true),
        );
    }
}
