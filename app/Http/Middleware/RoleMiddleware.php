<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * Usage in routes: ->middleware('role:admin,accountant')
 * Admin always passes. The principal passes wherever the admin does, except on
 * routes that list "!principal" (school settings, user accounts, website, payment methods).
 */
class RoleMiddleware
{
    public function handle(Request $request, Closure $next, string ...$roles)
    {
        $user = $request->user();

        if (! $user) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        if (! $user->is_active) {
            return response()->json(['message' => 'Your account is inactive. Contact the administrator.'], 403);
        }

        $denied = array_map(fn ($r) => substr($r, 1), array_filter($roles, fn ($r) => str_starts_with($r, '!')));
        $allowed = array_values(array_filter($roles, fn ($r) => ! str_starts_with($r, '!')));
        $role = $user->role;

        $ok = ! in_array($role, $denied, true) && (
            $role === 'admin'
            || $role === 'principal'
            || ! $allowed
            || in_array($role, $allowed, true)
        );

        if (! $ok) {
            return response()->json(['message' => 'You do not have permission to perform this action.'], 403);
        }

        return $next($request);
    }
}
