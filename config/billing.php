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

    /*
    |--------------------------------------------------------------------------
    | Régua de acesso depois do fim do período pago (dias)
    |--------------------------------------------------------------------------
    |
    | Sem pagamento, a clínica mantém o acesso total por `grace_days` (past_due)
    | e depois só consulta por `read_only_days` (suspended), até o bloqueio. A
    | assinatura cancelada não tem tolerância: fica `read_only_days` em consulta
    | (canceled) a partir do fim do período e então é bloqueada.
    |
    */
    'grace_days' => 7,

    'read_only_days' => 30,

    /*
    |--------------------------------------------------------------------------
    | Checkout da assinatura
    |--------------------------------------------------------------------------
    |
    | `return_path` é a tela do frontend para onde o gateway devolve o owner
    | depois do pagamento (somada ao `app.frontend_url`); voltar por ela não
    | ativa nada. `retry_attempts` cobranças novas a cada `retry_every_days`
    | dias depois de uma falha cobrem a tolerância antes de o gateway cancelar
    | a assinatura.
    |
    */
    'checkout' => [
        'return_path' => '/billing/return',
        'retry_attempts' => 4,
        'retry_every_days' => 2,
    ],

    /*
    |--------------------------------------------------------------------------
    | Eventos do webhook do gateway
    |--------------------------------------------------------------------------
    |
    | Cada evento recebido fica registrado pelo id. O corpo dele traz nome,
    | e-mail e documento do pagador: depois de `payload_retention_days` dias a
    | rotina da assinatura apaga o corpo e mantém só o registro.
    |
    */
    'webhook' => [
        'payload_retention_days' => 90,
    ],

];
