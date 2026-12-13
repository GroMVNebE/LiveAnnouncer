<?php

namespace App\Http;

use Closure;
use Illuminate\Http\Request;

final class ActiveAccount
{
    public function handle(Request $request, Closure $next)
    {
        abort_if($request->user()?->disabled, 403);
        return $next($request);
    }
}
