<?php

namespace App\Http\Middleware;

use App\Support\RequestBudget;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Notes when a web request began, so its outbound calls can be held inside its time limit. */
class StartRequestBudget
{
    public function handle(Request $request, Closure $next): Response
    {
        RequestBudget::start($request);

        return $next($request);
    }
}
