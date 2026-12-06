<?php

namespace App\Http\Middleware;

use App\Enums\Role;
use App\Support\AccessMessages;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A hub employee works at the hub and nowhere else in the dashboard: the hub's pages, their own
 * profile, and signing in and out. Every other page is refused, whether or not it names roles
 * of its own, so a page added later is closed to them until it is listed here.
 */
class KeepHubEmployeeAtTheHub
{
    /** Signing in and out, the second sign-in step, and the account's own profile. */
    private const array OPEN = ['login', 'logout', '2fa', '2fa/*', 'password/*', 'back-to-superadmin-user', 'profile'];

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->role !== Role::Hub->value) {
            return $next($request);
        }
        if ($request->is('/', 'home')) {
            return redirect('/hub');
        }
        abort_unless($request->is('hub', 'hub/*', ...self::OPEN), 403, AccessMessages::NO_PERMISSION);

        return $next($request);
    }
}
