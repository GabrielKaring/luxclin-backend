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
    | Lembretes de fim do teste (dias antes do fim, no fuso da clínica)
    |--------------------------------------------------------------------------
    |
    | A rotina diária manda um lembrete por marco. Se ela passar de um marco
    | sem rodar, só o mais próximo do fim sai. O lembrete do dia do fim sai
    | quando a rotina vence o teste.
    |
    */
    'ending_reminder_days' => [4, 1],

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
