<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Duração do teste gratuito (dias)
    |--------------------------------------------------------------------------
    */
    'duration_days' => (int) env('TRIAL_DURATION_DAYS', 14),

    /*
    |--------------------------------------------------------------------------
    | Prazo até a eliminação da conta não convertida (dias após o fim do teste)
    |--------------------------------------------------------------------------
    */
    'purge_after_days' => (int) env('TRIAL_PURGE_AFTER_DAYS', 90),

];
