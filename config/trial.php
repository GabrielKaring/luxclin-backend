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

    /*
    |--------------------------------------------------------------------------
    | Antecedência do aviso de eliminação ao owner (dias)
    |--------------------------------------------------------------------------
    |
    | Também é o intervalo mínimo entre o aviso e a eliminação: se a rotina
    | avisar com atraso, a eliminação espera esse prazo a partir do aviso real.
    |
    */
    'warning_days' => (int) env('TRIAL_WARNING_DAYS', 7),

    /*
    |--------------------------------------------------------------------------
    | Chave das impressões de e-mail e CNPJ que já passaram por uma clínica
    |--------------------------------------------------------------------------
    |
    | Sem chave própria, vale a APP_KEY. Trocar a chave em uso faz o sistema
    | esquecer quem já teve teste: as impressões antigas deixam de casar. Por
    | isso a chave própria existe, para a APP_KEY poder ser rotacionada sem
    | levar a antifraude junto, desde que ela seja preenchida antes da
    | primeira impressão gravada: preenchê-la depois também é trocar a chave.
    |
    */
    'fingerprint_key' => env('TRIAL_FINGERPRINT_KEY') ?: env('APP_KEY'),

];
