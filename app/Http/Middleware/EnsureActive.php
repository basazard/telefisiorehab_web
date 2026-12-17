<?php

namespace App\Http\Middleware;

use App\Livewire\Actions\Logout;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureActive
{
    /**
     * A deactivated account, or an account of a deactivated clinic, is logged out at its next request (PRD 09 S4.3,
     * PRD 12), also inside an open session.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $reason = $request->user()?->lockOutReason();

        if ($reason !== null) {
            app(Logout::class)();

            if ($request->hasHeader('X-Livewire') || $request->expectsJson()) {
                abort(403, $reason);
            }

            return redirect()->route('login')->with('status', $reason);
        }

        return $next($request);
    }
}
