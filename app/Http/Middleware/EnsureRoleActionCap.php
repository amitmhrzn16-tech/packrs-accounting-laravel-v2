<?php

namespace App\Http\Middleware;

use App\Support\CompanyFeature;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Safety net that enforces a company role's action cap on every company-scoped
 * write request, even when no `feature:X,Y` middleware is wired up on the
 * route. Without this, viewer users could call any write endpoint that lacks
 * granular feature gating (transactions, comments, accounts, items, invoices,
 * bills, complaints, ...) and the only reason they'd get blocked is if the
 * specific route happened to declare `feature:` middleware.
 *
 * Pairs with EnsureFeatureAccess. The feature middleware checks per-user
 * module grants; this one only checks the role cap from CompanyFeature::
 * ROLE_ACTIONS, so a viewer can never write regardless of how the route is
 * wired up.
 *
 * Must run AFTER `company.access` so the company id is on the route and the
 * user's company role is resolvable.
 */
class EnsureRoleActionCap
{
    public function handle(Request $request, Closure $next, ?string $action = null)
    {
        $user = $request->user();
        if (! $user) {
            throw new AccessDeniedHttpException('Authentication required.');
        }

        if ($user->role === 'super_admin') {
            return $next($request);
        }

        $action ??= self::inferAction($request->getMethod());

        // Reads are always allowed by the cap — view is granted to every
        // system role. Skip the lookup so /companies/{id} GETs don't pay it.
        if ($action === 'view') {
            return $next($request);
        }

        $companyId = $request->route('companyId');
        if (! $companyId) {
            return $next($request);
        }

        $companyRole = $user->companyRole($companyId);
        if (! $companyRole) {
            throw new AccessDeniedHttpException('You do not have access to this company.');
        }

        if (! in_array($action, CompanyFeature::actionsForRole($companyRole), true)) {
            throw new AccessDeniedHttpException(
                "Your role does not permit {$action} actions in this company."
            );
        }

        return $next($request);
    }

    private static function inferAction(string $method): string
    {
        return match (strtoupper($method)) {
            'GET', 'HEAD', 'OPTIONS' => 'view',
            'POST' => 'add',
            'PUT', 'PATCH' => 'edit',
            'DELETE' => 'delete',
            default => 'view',
        };
    }
}
