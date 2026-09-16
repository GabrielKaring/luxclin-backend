<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('ml:build-features')
    ->dailyAt('03:10')
    ->withoutOverlapping()
    ->onOneServer()
    ->onFailure(function (): void {
        Log::error('A materialização da feature store falhou.');
    });
