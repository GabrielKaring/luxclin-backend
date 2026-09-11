<?php

declare(strict_types=1);

use App\Exceptions\ResourceConflictException;
use Illuminate\Contracts\Debug\ExceptionHandler;

it('não reporta ResourceConflictException, porque conflito de agenda é fluxo normal de uso', function (): void {
    $handler = app(ExceptionHandler::class);

    expect($handler->shouldReport(new ResourceConflictException('conflito de horário')))->toBeFalse();
});
