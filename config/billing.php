<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | E-mail do operador para alertas
    |--------------------------------------------------------------------------
    |
    | Quem recebe o alerta de situação que exige ação manual (clínica retida sem
    | destinatário, pagamento divergente). O alerta sempre sai no log em nível
    | de erro; sem endereço configurado, é só isso.
    |
    */
    'operator_alert_email' => env('OPERATOR_ALERT_EMAIL'),

];
