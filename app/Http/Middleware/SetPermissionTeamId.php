<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpFoundation\Response;

class SetPermissionTeamId
{
    public function __construct(private readonly PermissionRegistrar $registrar) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user('api');

        if ($user && $user->clinic_id) {
            $this->registrar->setPermissionsTeamId($user->clinic_id);
        }

        return $next($request);
    }
}
