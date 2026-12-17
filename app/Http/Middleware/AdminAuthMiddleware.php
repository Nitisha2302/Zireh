<?php

namespace App\Http\Middleware;

use App\Models\Admin;
use App\Models\LoginLog;
use App\Support\Auth\PanelAuth;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AdminAuthMiddleware
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next, $guard = null)
    {
        $resolvedGuard = is_string($guard) && $guard !== '' ? $guard : PanelAuth::GUARD_ADMIN;
        $isPanelGuard = in_array($resolvedGuard, [
            PanelAuth::GUARD_ADMIN,
            PanelAuth::GUARD_CHINA,
            PanelAuth::GUARD_TAJIKISTAN,
        ], true);

        $authorizedPanelUser = $isPanelGuard
            ? PanelAuth::userForGuard($resolvedGuard)
            : auth($resolvedGuard)->user();

        $panelUser = $authorizedPanelUser;
        if (! $panelUser && $isPanelGuard && $resolvedGuard !== PanelAuth::GUARD_ADMIN) {
            // Preserve 403 role-enforcement behavior when an active `admin` guard session hits another panel directly.
            $panelUser = auth(PanelAuth::GUARD_ADMIN)->user();
        }

        if (! $panelUser) {
            if ($request->expectsJson()) {
                return response()->json(['error' => 'Unauthenticated.'], 401);
            }

            if ($isPanelGuard) {
                $loginRoute = match (true) {
                    $resolvedGuard === PanelAuth::GUARD_CHINA || $request->routeIs('china.*') => 'china.login',
                    $resolvedGuard === PanelAuth::GUARD_TAJIKISTAN || $request->routeIs('tajikistan.*') => 'tajikistan.login',
                    default => 'login',
                };

                return redirect()->guest(route($loginRoute));
            }
        }

        if ($isPanelGuard && $authorizedPanelUser instanceof Admin) {
            LoginLog::touchCurrentSession($authorizedPanelUser, $resolvedGuard, $request);
        }

        return $next($request);
    }
}
