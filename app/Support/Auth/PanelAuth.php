<?php

namespace App\Support\Auth;

use App\Models\Admin;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class PanelAuth
{
    public const GUARD_ADMIN = 'admin';

    public const GUARD_CHINA = 'china_warehouse';

    public const GUARD_TAJIKISTAN = 'tajikistan_warehouse';

    public static function userForGuard(string $guard): ?Admin
    {
        $guardUser = Auth::guard($guard)->user();

        if ($guardUser instanceof Admin) {
            return $guardUser;
        }

        if ($guard === self::GUARD_ADMIN) {
            return null;
        }

        // Preserve compatibility with tests and sessions that authenticate warehouse staff via `admin` guard.
        $fallback = Auth::guard(self::GUARD_ADMIN)->user();

        if (! $fallback instanceof Admin) {
            return null;
        }

        if ($guard === self::GUARD_CHINA && $fallback->isChinaWarehouseStaff()) {
            return $fallback;
        }

        if ($guard === self::GUARD_TAJIKISTAN && $fallback->isTajikistanWarehouseStaff()) {
            return $fallback;
        }

        return null;
    }

    public static function adminUser(): ?Admin
    {
        return self::userForGuard(self::GUARD_ADMIN);
    }

    public static function chinaUser(): ?Admin
    {
        return self::userForGuard(self::GUARD_CHINA);
    }

    public static function tajikistanUser(): ?Admin
    {
        return self::userForGuard(self::GUARD_TAJIKISTAN);
    }

    public static function userForComponent(object $component): ?Admin
    {
        $class = get_class($component);

        if (str_starts_with($class, 'App\\Livewire\\Warehouse\\China\\')) {
            return self::chinaUser();
        }

        if (str_starts_with($class, 'App\\Livewire\\Warehouse\\Tajikistan\\')) {
            return self::tajikistanUser();
        }

        return self::adminUser();
    }

    public static function guardForRequest(?Request $request = null): string
    {
        $request ??= request();

        if ($request->routeIs('china.*') || $request->is('china', 'china/*')) {
            return self::GUARD_CHINA;
        }

        if ($request->routeIs('tajikistan.*') || $request->is('tajikistan', 'tajikistan/*')) {
            return self::GUARD_TAJIKISTAN;
        }

        $referer = (string) $request->headers->get('referer', '');
        $path = trim((string) (parse_url($referer, PHP_URL_PATH) ?? ''), '/');

        if ($path === 'china' || str_starts_with($path, 'china/')) {
            return self::GUARD_CHINA;
        }

        if ($path === 'tajikistan' || str_starts_with($path, 'tajikistan/')) {
            return self::GUARD_TAJIKISTAN;
        }

        return self::GUARD_ADMIN;
    }

    public static function userForCurrentRequest(?Request $request = null): ?Admin
    {
        return self::userForGuard(self::guardForRequest($request));
    }

    public static function logoutPanelGuard(string $guard, ?Request $request = null): void
    {
        Auth::guard($guard)->logout();

        // Also clear legacy shared `admin` guard only if it currently holds that same warehouse role
        // (never kick out an active Super Admin session in another tab).
        if ($guard !== self::GUARD_ADMIN) {
            $fallback = Auth::guard(self::GUARD_ADMIN)->user();
            if ($fallback instanceof Admin && (
                ($guard === self::GUARD_CHINA && $fallback->isChinaWarehouseStaff())
                || ($guard === self::GUARD_TAJIKISTAN && $fallback->isTajikistanWarehouseStaff())
            )) {
                Auth::guard(self::GUARD_ADMIN)->logout();
            }
        }

        $request ??= request();
        if ($request->hasSession()) {
            $request->session()->forget('warehouse_impersonated_by.'.$guard);

            $hasAnyActiveSession = Auth::guard(self::GUARD_ADMIN)->check()
                || Auth::guard(self::GUARD_CHINA)->check()
                || Auth::guard(self::GUARD_TAJIKISTAN)->check();

            if (! $hasAnyActiveSession) {
                $request->session()->invalidate();
            }

            $request->session()->regenerateToken();
        }
    }
}
