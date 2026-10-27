<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;

function clinicAccessGatesMissingByRoute(): array
{
    $missing = [];

    foreach (Route::getRoutes() as $route) {
        $middleware = array_diff(array_filter($route->gatherMiddleware(), 'is_string'), $route->excludedMiddleware());

        if (! str_starts_with($route->uri(), 'api/') || ! in_array('auth:api', $middleware, true)) {
            continue;
        }

        $absent = array_values(array_diff(['clinic.readable', 'clinic.writable'], $middleware));

        foreach (array_diff($route->methods(), ['HEAD']) as $method) {
            if ($absent !== []) {
                $missing["{$method} {$route->uri()}"] = $absent;
            }
        }
    }

    return $missing;
}

it('passa toda rota autenticada pelos portões de leitura e de escrita da clínica, menos a própria conta, o canal de tempo real, a assinatura, o cadastro inicial, a LGPD e as saídas de dados', function (): void {
    $bothGates = ['clinic.readable', 'clinic.writable'];
    $readGate = ['clinic.readable'];

    expect(clinicAccessGatesMissingByRoute())->toEqual([
        'POST api/v1/auth/logout' => $bothGates,
        'POST api/v1/auth/change-password' => $bothGates,
        'GET api/v1/auth/sessions' => $bothGates,
        'DELETE api/v1/auth/sessions' => $bothGates,
        'DELETE api/v1/auth/sessions/{id}' => $bothGates,
        'GET api/v1/me' => $bothGates,
        'POST api/v1/me/setup-tour/complete' => $bothGates,
        'POST api/v1/me/email-change' => $bothGates,
        'POST api/v1/me/email-change/resend' => $bothGates,
        'POST api/v1/broadcasting/auth' => $bothGates,
        'GET api/v1/billing/plans' => $bothGates,
        'GET api/v1/billing/subscription' => $bothGates,
        'POST api/v1/billing/checkout' => $bothGates,
        'POST api/v1/billing/checkout/verify' => $bothGates,
        'POST api/v1/billing/subscription/change' => $bothGates,
        'DELETE api/v1/billing/subscription/scheduled-change' => $bothGates,
        'POST api/v1/billing/subscription/cancel' => $bothGates,
        'POST api/v1/onboarding/password' => $bothGates,
        'POST api/v1/onboarding/profile' => $bothGates,
        'POST api/v1/onboarding/clinic' => $bothGates,
        'POST api/v1/onboarding/preferences' => $bothGates,
        'GET api/v1/privacy/requests' => $bothGates,
        'POST api/v1/privacy/requests' => $bothGates,
        'GET api/v1/privacy/requests/clients/{client}' => $bothGates,
        'POST api/v1/privacy/requests/clients/{client}' => $bothGates,
        'POST api/v1/privacy/requests/{dataSubjectRequest}/export' => $bothGates,
        'POST api/v1/privacy/requests/{dataSubjectRequest}/anonymize' => $bothGates,
        'POST api/v1/clients/export' => $bothGates,
        'GET api/v1/clients/exports/latest' => $bothGates,
        'GET api/v1/clients/exports/{id}' => $bothGates,
        'GET api/v1/clients' => $readGate,
        'GET api/v1/clients/{client}/medical-record.pdf' => $readGate,
        'GET api/v1/commissions/export' => $readGate,
        'GET api/v1/financial/export' => $readGate,
    ]);
});
