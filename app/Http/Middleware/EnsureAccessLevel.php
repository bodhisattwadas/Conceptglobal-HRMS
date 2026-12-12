<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureAccessLevel
{
    public function handle(Request $request, Closure $next, string ...$levels): Response
    {
        $user = $request->user();

        if (! $user) {
            abort(403, 'You do not have permission to access this page.');
        }

        if (in_array($user->access_level, $levels, true) || $this->hasRouteModuleAccess($request)) {
            return $next($request);
        }

        abort(403, 'You do not have permission to access this page.');
    }

    private function hasRouteModuleAccess(Request $request): bool
    {
        $user = $request->user();
        $routeName = (string) $request->route()?->getName();

        if (str_starts_with($routeName, 'payroll.')) {
            return match (true) {
                $request->isMethod('get') => $user->hasAnyModulePermission(['payroll.view', 'payroll.manage', 'payroll.approve']),
                str_contains($routeName, '.approve') || str_contains($routeName, '.close') => $user->hasAnyModulePermission(['payroll.approve']),
                str_starts_with($routeName, 'payroll.deductions.') || $routeName === 'payroll.reimbursements.mark-paid' => $user->hasAnyModulePermission(['payroll.manage', 'payroll.approve']),
                default => $user->hasAnyModulePermission(['payroll.manage']),
            };
        }

        if (str_starts_with($routeName, 'loans.')) {
            return $request->isMethod('get')
                ? $user->hasAnyModulePermission(['payroll.view', 'payroll.manage', 'payroll.approve'])
                : $user->hasAnyModulePermission(['payroll.manage', 'payroll.approve']);
        }

        return false;
    }
}
