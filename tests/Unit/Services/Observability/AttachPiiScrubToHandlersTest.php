<?php

declare(strict_types=1);

use App\Services\Observability\AttachPiiScrubToHandlers;
use App\Services\Observability\ScrubPiiFromLogRecord;
use Illuminate\Log\Logger;
use Monolog\Handler\HandlerInterface;
use Monolog\Handler\NullHandler;
use Monolog\Handler\ProcessableHandlerInterface;
use Monolog\Handler\StreamHandler;
use Monolog\Logger as Monolog;

function processorsOf(HandlerInterface $handler): array
{
    $property = new ReflectionProperty($handler, 'processors');
    $property->setAccessible(true);

    return $property->getValue($handler);
}

it('empurra o ScrubPiiFromLogRecord em cada handler processável do logger', function (): void {
    $handler = new StreamHandler('php://memory');
    $logger = new Logger(new Monolog('test', [$handler]));

    (new AttachPiiScrubToHandlers)($logger);

    expect(processorsOf($handler))->toHaveCount(1)
        ->and(processorsOf($handler)[0])->toBeInstanceOf(ScrubPiiFromLogRecord::class);
});

it('empurra o processor só no handler processável quando a lista mistura os dois tipos', function (): void {
    $processable = new StreamHandler('php://memory');
    $notProcessable = new NullHandler;
    $logger = new Logger(new Monolog('test', [$processable, $notProcessable]));

    (new AttachPiiScrubToHandlers)($logger);

    expect($notProcessable)->not->toBeInstanceOf(ProcessableHandlerInterface::class)
        ->and(processorsOf($processable))->toHaveCount(1);
});

it('não quebra quando o logger não tem handler nenhum', function (): void {
    $logger = new Logger(new Monolog('test', []));

    (new AttachPiiScrubToHandlers)($logger);

    expect($logger->getLogger()->getHandlers())->toBe([]);
});
