<?php

declare(strict_types=1);

$enforceModules = env('BILLING_ENFORCE_MODULES');
$enforceModules = $enforceModules === null || $enforceModules === ''
    ? null
    : filter_var($enforceModules, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);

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

    /*
    |--------------------------------------------------------------------------
    | Módulos pagos limitados pelo plano
    |--------------------------------------------------------------------------
    |
    | Ligada, cada clínica usa só os módulos do plano efetivo. Desligada, toda
    | clínica tem todos os módulos. Sem valor booleano (ausente, vazio ou
    | ilegível), liga só em produção: esquecer a variável no servidor não
    | libera módulo pago.
    |
    */
    'enforce_modules' => $enforceModules ?? env('APP_ENV', 'production') === 'production',

];
