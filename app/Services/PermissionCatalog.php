<?php

namespace App\Services;

class PermissionCatalog
{
    /**
     * The canonical list of every permission the system recognises.
     * Grouped by module; each entry is "<module>.<resource>.<action>".
     */
    public static function all(): array
    {
        return array_merge(
            self::module('gl', ['journal' => ['view', 'create', 'post', 'reverse'], 'account' => ['view', 'create', 'edit', 'delete'], 'period' => ['view', 'lock', 'unlock', 'close']]),
            self::module('ar', ['invoice' => ['view', 'create', 'edit', 'void'], 'payment' => ['view', 'create', 'edit'], 'customer' => ['view', 'create', 'edit', 'delete']]),
            self::module('ap', ['bill' => ['view', 'create', 'edit', 'void'], 'payment' => ['view', 'create', 'edit'], 'vendor' => ['view', 'create', 'edit', 'delete']]),
            self::module('inventory', ['item' => ['view', 'create', 'edit', 'delete'], 'stock' => ['view', 'adjust'], 'adjustment' => ['view', 'create', 'post']]),
            self::module('banking', ['account' => ['view', 'create', 'edit', 'delete'], 'statement' => ['view', 'import'], 'reconciliation' => ['view', 'create', 'complete']]),
            self::module('payroll', ['staff' => ['view', 'create', 'edit', 'delete'], 'salary' => ['view', 'create', 'post'], 'advance' => ['view', 'create', 'recover']]),
            self::module('fixed_assets', ['asset' => ['view', 'create', 'edit', 'dispose'], 'depreciation' => ['view', 'post']]),
            self::module('tax', ['rate' => ['view', 'create', 'edit', 'delete'], 'return' => ['view', 'generate']]),
            self::module('reports', ['financial' => ['view', 'export'], 'operational' => ['view', 'export']]),
            self::module('settings', ['module' => ['view', 'toggle'], 'company' => ['view', 'edit'], 'opening_balance' => ['set']]),
            self::module('admin', ['user' => ['view', 'invite', 'edit', 'deactivate'], 'role' => ['view', 'manage']]),
        );
    }

    /** Roles granted to a brand-new company, with the permissions they carry. */
    public static function defaultRoles(): array
    {
        return [
            'Owner' => self::all(),

            'Accountant' => array_values(array_diff(self::all(), self::module('admin', [
                'user' => ['invite', 'edit', 'deactivate'],
                'role' => ['manage'],
            ]), self::module('settings', ['module' => ['toggle']]))),

            'Bookkeeper' => array_filter(self::all(), static fn (string $p) => ! in_array($p, [
                'gl.journal.post', 'gl.journal.reverse',
                'gl.period.lock', 'gl.period.unlock', 'gl.period.close',
                'ar.invoice.void', 'ap.bill.void',
                'settings.module.toggle', 'settings.company.edit',
                'admin.user.invite', 'admin.user.edit', 'admin.user.deactivate',
                'admin.role.manage',
            ], true)),

            'Cashier' => [
                'banking.account.view', 'banking.statement.view',
                'ar.payment.view', 'ar.payment.create',
                'ap.payment.view', 'ap.payment.create',
                'payroll.advance.view',
                'reports.operational.view',
            ],

            'Viewer' => array_values(array_filter(self::all(), static fn (string $p) => str_ends_with($p, '.view'))),
        ];
    }

    private static function module(string $module, array $resources): array
    {
        $out = [];
        foreach ($resources as $resource => $actions) {
            foreach ($actions as $action) {
                $out[] = "{$module}.{$resource}.{$action}";
            }
        }

        return $out;
    }
}
