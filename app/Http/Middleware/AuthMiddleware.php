<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class AuthMiddleware
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! Auth::check()) {
            return redirect('/');
        }

        $response = $next($request);

        // SSE must keep no-transform so proxies do not buffer/re-encode events.
        if ($request->routeIs('lms.office.abuso.export.stream')) {
            $response->headers->set('Cache-Control', 'no-cache, no-transform');
        } else {
            $response->headers->set('Cache-Control', 'no-cache, no-store, max-age=0, must-revalidate');
        }

        $response->headers->set('Pragma', 'no-cache');
        $response->headers->set('Expires', 'Sat, 01 Jan 1990 00:00:00 GMT');

        return $response;
    }
}
