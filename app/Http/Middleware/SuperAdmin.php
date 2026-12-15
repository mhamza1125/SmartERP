<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/** Only the one main admin account (User::isSuperAdmin): Settings > Reset Test Data. */
class SuperAdmin
{
    public function handle(Request $request, Closure $next)
    {
        abort_unless($request->user()?->isSuperAdmin(), 403);

        return $next($request);
    }
}
