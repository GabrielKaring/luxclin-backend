<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

const ROUTE_MATRIX_ROLES = ['owner', 'admin', 'professional', 'receptionist', 'client'];

const ROUTE_MATRIX_ACCESS_BEFORE_PERMISSIONS = [
    'DELETE api/v1/clients/{client}' => ['owner', 'admin'],
    'DELETE api/v1/clients/{client}/alerts/{id}' => ['owner', 'admin', 'professional', 'receptionist'],
    'DELETE api/v1/clients/{client}/documents/{id}' => ['owner', 'admin', 'professional'],
    'DELETE api/v1/clients/{client}/notes/{id}' => ['owner', 'admin', 'professional'],
    'DELETE api/v1/equipment/{equipment}' => ['owner', 'admin'],
    'DELETE api/v1/maintenance-windows/{id}' => ['owner', 'admin'],
    'DELETE api/v1/procedures/{procedure}' => ['owner', 'admin'],
    'DELETE api/v1/professionals/{professional}/absences/{absence}' => ['owner', 'admin'],
    'DELETE api/v1/rooms/{room}' => ['owner', 'admin'],
    'GET api/v1/analytics/age-bands' => ['owner', 'admin'],
    'GET api/v1/analytics/procedure-propensity' => ['owner', 'admin'],
    'GET api/v1/analytics/procedure-propensity/clients/{client}' => ['owner', 'admin'],
    'GET api/v1/appointments' => ['owner', 'admin', 'receptionist'],
    'GET api/v1/appointments/availability' => ['owner', 'admin', 'receptionist'],
    'GET api/v1/clients' => ['owner', 'admin', 'receptionist'],
    'GET api/v1/clients/{client}' => ['owner', 'admin', 'professional', 'receptionist'],
    'GET api/v1/clients/{client}/alerts' => ['owner', 'admin', 'professional', 'receptionist'],
    'GET api/v1/clients/{client}/appointments' => ['owner', 'admin', 'professional', 'receptionist'],
    'GET api/v1/clients/{client}/compare' => ['owner', 'admin', 'professional'],
    'GET api/v1/clients/{client}/documents' => ['owner', 'admin', 'professional'],
    'GET api/v1/clients/{client}/medical-record.pdf' => ['owner', 'admin', 'professional'],
    'GET api/v1/clients/{client}/notes' => ['owner', 'admin', 'professional'],
    'GET api/v1/clients/{client}/summary' => ['owner', 'admin', 'professional', 'receptionist'],
    'GET api/v1/clients/{client}/timeline' => ['owner', 'admin', 'professional'],
    'GET api/v1/clinic/settings' => ['owner', 'admin', 'professional', 'receptionist'],
    'GET api/v1/clinical/applied-products' => ['owner', 'admin', 'professional'],
    'GET api/v1/commissions' => ['owner', 'admin', 'professional'],
    'GET api/v1/commissions/export' => ['owner', 'admin', 'professional'],
    'GET api/v1/dashboard' => ['owner', 'admin', 'receptionist'],
    'GET api/v1/dashboard/activity' => ['owner', 'admin', 'receptionist'],
    'GET api/v1/dashboard/professional' => ['professional'],
    'GET api/v1/equipment' => ['owner', 'admin'],
    'GET api/v1/equipment/lookup' => ['owner', 'admin'],
    'GET api/v1/financial/export' => ['owner', 'admin'],
    'GET api/v1/financial/revenue-by-procedure' => ['owner', 'admin'],
    'GET api/v1/financial/revenue-by-professional' => ['owner', 'admin'],
    'GET api/v1/financial/revenue-daily' => ['owner', 'admin'],
    'GET api/v1/financial/summary' => ['owner', 'admin'],
    'GET api/v1/maintenance-windows' => ['owner', 'admin'],
    'GET api/v1/portal/appointments' => ['client'],
    'GET api/v1/portal/availability' => ['client'],
    'GET api/v1/portal/procedures' => ['client'],
    'GET api/v1/portal/profile' => ['client'],
    'GET api/v1/privacy/requests/clients/{client}' => ['owner', 'admin'],
    'GET api/v1/procedures' => ['owner', 'admin'],
    'GET api/v1/procedures/{procedure}/professionals' => ['owner', 'admin', 'receptionist'],
    'GET api/v1/procedures/{procedure}/rooms' => ['owner', 'admin', 'receptionist'],
    'GET api/v1/professionals' => ['owner', 'admin', 'receptionist'],
    'GET api/v1/professionals/{professional}/absences' => ['owner', 'admin'],
    'GET api/v1/rooms' => ['owner', 'admin'],
    'GET api/v1/rooms/occupancy' => ['owner', 'admin'],
    'GET api/v1/users' => ['owner', 'admin'],
    'PATCH api/v1/appointments/{id}/cancel' => ['owner', 'admin', 'receptionist'],
    'PATCH api/v1/appointments/{id}/check-in' => ['owner', 'admin', 'professional', 'receptionist'],
    'PATCH api/v1/appointments/{id}/confirm' => ['owner', 'admin', 'receptionist'],
    'PATCH api/v1/appointments/{id}/no-show' => ['owner', 'admin', 'receptionist'],
    'PATCH api/v1/portal/appointments/{id}/cancel' => ['client'],
    'PATCH api/v1/portal/profile' => ['client'],
    'POST api/v1/appointments' => ['owner', 'admin', 'receptionist'],
    'POST api/v1/appointments/{appointment}/records' => ['owner', 'admin', 'professional'],
    'POST api/v1/appointments/{appointment}/records/{record}/photos' => ['owner', 'admin', 'professional'],
    'POST api/v1/clients' => ['owner', 'admin', 'receptionist'],
    'POST api/v1/clients/{client}/alerts' => ['owner', 'admin', 'professional', 'receptionist'],
    'POST api/v1/clients/{client}/documents' => ['owner', 'admin', 'professional'],
    'POST api/v1/clients/{client}/notes' => ['owner', 'admin', 'professional'],
    'POST api/v1/commissions/close' => ['owner', 'admin'],
    'POST api/v1/equipment' => ['owner', 'admin'],
    'POST api/v1/equipment/{equipment}/activate' => ['owner', 'admin'],
    'POST api/v1/equipment/{equipment}/deactivate' => ['owner', 'admin'],
    'POST api/v1/maintenance-windows' => ['owner', 'admin'],
    'POST api/v1/portal/appointments' => ['client'],
    'POST api/v1/privacy/requests/{dataSubjectRequest}/anonymize' => ['owner', 'admin'],
    'POST api/v1/privacy/requests/{dataSubjectRequest}/export' => ['owner', 'admin'],
    'POST api/v1/procedures' => ['owner', 'admin'],
    'POST api/v1/procedures/{procedure}/activate' => ['owner', 'admin'],
    'POST api/v1/procedures/{procedure}/deactivate' => ['owner', 'admin'],
    'POST api/v1/professionals' => ['owner', 'admin'],
    'POST api/v1/professionals/{professional}/absences' => ['owner', 'admin'],
    'POST api/v1/records/{record}/addenda' => ['owner', 'admin', 'professional'],
    'POST api/v1/records/{record}/finalize' => ['owner', 'admin', 'professional'],
    'POST api/v1/rooms' => ['owner', 'admin'],
    'POST api/v1/rooms/{room}/activate' => ['owner', 'admin'],
    'POST api/v1/rooms/{room}/deactivate' => ['owner', 'admin'],
    'POST api/v1/users' => ['owner', 'admin'],
    'PUT api/v1/appointments/{id}' => ['owner', 'admin', 'receptionist'],
    'PUT api/v1/clients/{client}' => ['owner', 'admin', 'receptionist'],
    'PUT api/v1/clients/{client}/alerts/{id}' => ['owner', 'admin', 'professional', 'receptionist'],
    'PUT api/v1/clients/{client}/notes/{id}' => ['owner', 'admin', 'professional'],
    'PUT api/v1/clinic/settings' => ['owner', 'admin'],
    'PUT api/v1/equipment/{equipment}' => ['owner', 'admin'],
    'PUT api/v1/maintenance-windows/{id}' => ['owner', 'admin'],
    'PUT api/v1/procedures/{procedure}' => ['owner', 'admin'],
    'PUT api/v1/professionals/{professional}' => ['owner', 'admin'],
    'PUT api/v1/professionals/{professional}/absences/{absence}' => ['owner', 'admin'],
    'PUT api/v1/records/{record}' => ['owner', 'admin', 'professional'],
    'PUT api/v1/rooms/{room}' => ['owner', 'admin'],
    'PUT api/v1/users/{user}' => ['owner', 'admin'],
];

const ROUTE_MATRIX_ROUTES_OPENED_TO_OWNER = ['GET api/v1/dashboard/professional'];

const ROUTE_MATRIX_ROUTES_OPENED_TO_PROFESSIONAL = ['GET api/v1/appointments', 'GET api/v1/clients'];

const ROUTE_MATRIX_ROUTES_CREATED_WITH_PERMISSIONS = [
    'GET api/v1/settings/permissions' => ['owner', 'admin'],
    'PUT api/v1/settings/permissions/{role}' => ['owner', 'admin'],
    'GET api/v1/clinic/setup-guide' => ['owner', 'admin', 'professional', 'receptionist'],
    'GET api/v1/analytics/next-procedure' => ['owner', 'admin'],
    'GET api/v1/analytics/next-procedure/clients/{client}' => ['owner', 'admin'],
    'GET api/v1/equipment/occupancy' => ['owner', 'admin'],
    'GET api/v1/billing/plans' => ['owner'],
    'GET api/v1/billing/subscription' => ['owner'],
    'POST api/v1/billing/checkout' => ['owner'],
    'POST api/v1/billing/checkout/verify' => ['owner'],
    'POST api/v1/billing/subscription/change' => ['owner'],
    'DELETE api/v1/billing/subscription/scheduled-change' => ['owner'],
    'POST api/v1/billing/subscription/cancel' => ['owner'],
    'GET api/v1/appointments/{id}' => ['owner', 'admin', 'professional', 'receptionist'],
    'GET api/v1/appointments/unfinished' => ['owner', 'admin', 'professional'],
    'POST api/v1/privacy/requests/clients/{client}' => ['owner', 'admin'],
    'POST api/v1/users/{user}/resend-invite' => ['owner', 'admin'],
    'DELETE api/v1/users/{user}' => ['owner', 'admin'],
    'DELETE api/v1/clients/{client}/account' => ['owner', 'admin'],
    'POST api/v1/clients/export' => ['owner', 'admin'],
    'GET api/v1/clients/exports/latest' => ['owner', 'admin'],
    'GET api/v1/clients/exports/{id}' => ['owner', 'admin'],
    'GET api/v1/clients/import/template' => ['owner', 'admin'],
    'POST api/v1/clients/imports' => ['owner', 'admin'],
    'GET api/v1/clients/imports/latest' => ['owner', 'admin'],
    'GET api/v1/clients/imports/{id}' => ['owner', 'admin'],
    'GET api/v1/clients/imports/{id}/rows' => ['owner', 'admin'],
    'POST api/v1/clients/imports/{id}/preview' => ['owner', 'admin'],
    'POST api/v1/clients/imports/{id}/confirm' => ['owner', 'admin'],
];

/**
 * @return array<string, User>
 */
function routeMatrixMembers(): array
{
    $clinic = Clinic::factory()->create();
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $members = [];

    foreach (ROUTE_MATRIX_ROLES as $role) {
        $member = User::factory()->create(['clinic_id' => $clinic->id]);
        $member->assignRole($role);
        $members[$role] = $member->fresh();
    }

    return $members;
}

/**
 * @return array<string, list<string>>
 */
function routeMatrixPermissionGatedRoutes(): array
{
    $routes = [];

    foreach (Route::getRoutes() as $route) {
        if (! str_starts_with($route->uri(), 'api/v1/')) {
            continue;
        }

        $gates = array_values(array_filter(
            $route->gatherMiddleware(),
            fn (mixed $entry): bool => is_string($entry) && (str_starts_with($entry, 'permission:') || str_starts_with($entry, 'role:')),
        ));

        if (array_filter($gates, fn (string $gate): bool => str_starts_with($gate, 'permission:')) === []) {
            continue;
        }

        foreach (array_diff($route->methods(), ['HEAD']) as $method) {
            $routes["{$method} {$route->uri()}"] = $gates;
        }
    }

    ksort($routes);

    return $routes;
}

/**
 * @param  list<string>  $gates
 */
function routeMatrixPasses(User $member, array $gates): bool
{
    foreach ($gates as $gate) {
        [$kind, $argument] = explode(':', $gate, 2);
        $names = explode('|', $argument);

        $passes = $kind === 'role' ? $member->hasAnyRole($names) : $member->canAny($names);

        if (! $passes) {
            return false;
        }
    }

    return true;
}

it('mantém o acesso de cada rota por papel igual ao de antes da troca por permissão, exceto o owner, que passa a abrir o painel do profissional, e o profissional, que passa a listar os pacientes que atendeu e a própria agenda, e abre as rotas nascidas depois só aos papéis com a permissão delas', function (): void {
    $members = routeMatrixMembers();

    $expected = ROUTE_MATRIX_ROUTES_CREATED_WITH_PERMISSIONS;

    foreach (ROUTE_MATRIX_ACCESS_BEFORE_PERMISSIONS as $route => $roles) {
        $withOwner = in_array($route, ROUTE_MATRIX_ROUTES_OPENED_TO_OWNER, true) ? [...$roles, 'owner'] : $roles;
        $opened = in_array($route, ROUTE_MATRIX_ROUTES_OPENED_TO_PROFESSIONAL, true) ? [...$withOwner, 'professional'] : $withOwner;
        $expected[$route] = array_values(array_intersect(ROUTE_MATRIX_ROLES, $opened));
    }

    ksort($expected);

    $actual = array_map(
        fn (array $gates): array => array_keys(array_filter(
            $members,
            fn (User $member): bool => routeMatrixPasses($member, $gates),
        )),
        routeMatrixPermissionGatedRoutes(),
    );

    expect($actual)->toBe($expected);
});

it('deixa o owner passar em toda rota com permission: que não seja do portal do paciente', function (): void {
    $owner = routeMatrixMembers()['owner'];

    $staffRoutes = array_filter(
        routeMatrixPermissionGatedRoutes(),
        fn (array $gates): bool => ! in_array('role:client', $gates, true),
    );

    $blocked = array_keys(array_filter(
        $staffRoutes,
        fn (array $gates): bool => ! routeMatrixPasses($owner, $gates),
    ));

    expect($staffRoutes)->not->toBeEmpty()
        ->and($blocked)->toBe([]);
});
