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
    | Avisos por e-mail da régua (dias)
    |--------------------------------------------------------------------------
    |
    | Com o pagamento em atraso, o lembrete sai `grace_reminder_days` dias
    | depois do dia do fim do período pago, ainda na tolerância. O aviso de
    | bloqueio sai uma vez, `block_warning_days` dias antes do dia do bloqueio,
    | na régua do atraso e na da cancelada. Os dias são contados no fuso da
    | clínica.
    |
    | O aviso de um evento (pagamento, falha, cancelamento, troca de plano) que
    | não sai fica pendente, e a rotina diária tenta de novo uma vez por dia.
    | Na tentativa número `max_attempts` sem sucesso, contando a do evento, ele
    | é abandonado com alerta ao operador.
    |
    */
    'notices' => [
        'grace_reminder_days' => 5,
        'block_warning_days' => 7,
        'max_attempts' => 4,
    ],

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
    | Upgrade no meio do período
    |--------------------------------------------------------------------------
    |
    | O upgrade cobra na hora a diferença proporcional aos dias que faltam do
    | período (centavos). Abaixo de `min_proration_cents`, a cobrança avulsa
    | não compensa: o upgrade fica agendado e vale na renovação, já pelo preço
    | do plano novo. Nunca sai de graça.
    |
    */
    'min_proration_cents' => 500,

    /*
    |--------------------------------------------------------------------------
    | Troca agendada registrada no gateway na véspera da cobrança
    |--------------------------------------------------------------------------
    |
    | O gateway não tem como retirar uma troca de plano pedida. A troca agendada
    | para a renovação fica só no Luxclin, desfazível, até faltarem
    | `plan_change_lead_hours` horas para a próxima cobrança do gateway; aí a
    | reconciliação diária a registra lá. A janela é maior que um dia para que
    | a rotina diária sempre passe nela ao menos uma vez.
    |
    */
    'plan_change_lead_hours' => 36,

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
