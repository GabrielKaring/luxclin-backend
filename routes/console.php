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
    ->sentryMonitor('ml-build-features')
    ->onFailure(function (): void {
        Log::error('A materialização da feature store falhou.');
    });

Schedule::command('clinic:process-trials')
    ->dailyAt('04:00')
    ->withoutOverlapping()
    ->onOneServer()
    ->sentryMonitor('clinic-process-trials')
    ->onFailure(function (): void {
        Log::error('A rotina do teste gratuito falhou.');
    });

Schedule::command('billing:reconcile')
    ->dailyAt('04:05')
    ->withoutOverlapping()
    ->onOneServer()
    ->sentryMonitor('billing-reconcile')
    ->onFailure(function (): void {
        Log::error('A reconciliação diária com o gateway de pagamento falhou.');
    });

Schedule::command('billing:process')
    ->dailyAt('04:15')
    ->withoutOverlapping()
    ->onOneServer()
    ->sentryMonitor('billing-process')
    ->onFailure(function (): void {
        Log::error('A rotina da régua de acesso por assinatura falhou.');
    });

Schedule::command('clinic:discard-expired-registrations')
    ->dailyAt('04:30')
    ->withoutOverlapping()
    ->onOneServer()
    ->sentryMonitor('clinic-discard-expired-registrations')
    ->onFailure(function (): void {
        Log::error('O descarte das intenções de cadastro vencidas falhou.');
    });

Schedule::command('portal:discard-expired-registrations')
    ->dailyAt('04:35')
    ->withoutOverlapping()
    ->onOneServer()
    ->sentryMonitor('portal-discard-expired-registrations')
    ->onFailure(function (): void {
        Log::error('O descarte das intenções de autocadastro do portal vencidas falhou.');
    });
