<?php

namespace App\Http\Middleware;

use App\Support\OwnDriverTools;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureOwnDriverTools
{
    /**
     * Keeps the staff of a pharmacy without the software subscription out of the pages for
     * managing its own drivers. Everyone else goes on to the page's own checks.
     */
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(OwnDriverTools::allowedFor($request->user()), 403, OwnDriverTools::REFUSAL);

        return $next($request);
    }
}
