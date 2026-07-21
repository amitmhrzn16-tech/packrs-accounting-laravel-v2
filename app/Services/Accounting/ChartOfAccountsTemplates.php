<?php

namespace App\Services\Accounting;

/**
 * Canonical CoA templates applied at company creation. Each template is a
 * flat list of accounts; parents are resolved by account code prefix on
 * provisioning.
 *
 * Code schema: 1xxx Assets, 2xxx Liabilities, 3xxx Equity, 4xxx Income, 5xxx
 * COGS, 6xxx Operating Expenses, 7xxx Other.
 */
class ChartOfAccountsTemplates
{
    public const TEMPLATES = ['service', 'retail', 'manufacturing', 'logistics', 'personal', 'blank'];

    public static function get(string $key): array
    {
        return match ($key) {
            'service' => self::serviceTemplate(),
            'retail' => self::retailTemplate(),
            'manufacturing' => self::manufacturingTemplate(),
            'logistics' => self::logisticsTemplate(),
            'personal' => self::personalTemplate(),
            'blank' => self::blankTemplate(),
            default => self::blankTemplate(),
        };
    }

    /** Core accounts every company needs regardless of template. */
    private static function core(): array
    {
        return [
            // Assets
            ['code' => '1000', 'name_en' => 'Assets', 'type' => 'asset', 'subtype' => null, 'is_system' => true],
            ['code' => '1100', 'name_en' => 'Current Assets', 'type' => 'asset', 'subtype' => 'current_asset', 'is_system' => true],
            ['code' => '1110', 'name_en' => 'Cash on Hand', 'type' => 'asset', 'subtype' => 'current_asset', 'is_system' => true, 'is_control' => true, 'control_type' => 'cash'],
            ['code' => '1120', 'name_en' => 'Bank Accounts', 'type' => 'asset', 'subtype' => 'current_asset', 'is_system' => true, 'is_control' => true, 'control_type' => 'bank'],
            ['code' => '1130', 'name_en' => 'Accounts Receivable', 'type' => 'asset', 'subtype' => 'current_asset', 'is_system' => true, 'is_control' => true, 'control_type' => 'ar'],
            ['code' => '1140', 'name_en' => 'VAT Input Receivable', 'type' => 'asset', 'subtype' => 'current_asset', 'is_system' => true, 'is_control' => true, 'control_type' => 'vat_input'],
            ['code' => '1150', 'name_en' => 'Advances to Staff', 'type' => 'asset', 'subtype' => 'current_asset'],
            ['code' => '1160', 'name_en' => 'Prepaid Expenses', 'type' => 'asset', 'subtype' => 'current_asset'],

            ['code' => '1500', 'name_en' => 'Non-Current Assets', 'type' => 'asset', 'subtype' => 'non_current_asset', 'is_system' => true],
            ['code' => '1510', 'name_en' => 'Property, Plant & Equipment', 'type' => 'asset', 'subtype' => 'non_current_asset'],
            ['code' => '1520', 'name_en' => 'Accumulated Depreciation', 'type' => 'asset', 'subtype' => 'non_current_asset'],

            // Liabilities
            ['code' => '2000', 'name_en' => 'Liabilities', 'type' => 'liability', 'subtype' => null, 'is_system' => true],
            ['code' => '2100', 'name_en' => 'Current Liabilities', 'type' => 'liability', 'subtype' => 'current_liability', 'is_system' => true],
            ['code' => '2110', 'name_en' => 'Accounts Payable', 'type' => 'liability', 'subtype' => 'current_liability', 'is_system' => true, 'is_control' => true, 'control_type' => 'ap'],
            ['code' => '2120', 'name_en' => 'VAT Output Payable', 'type' => 'liability', 'subtype' => 'current_liability', 'is_system' => true, 'is_control' => true, 'control_type' => 'vat_output'],
            ['code' => '2130', 'name_en' => 'Salaries Payable', 'type' => 'liability', 'subtype' => 'current_liability'],
            ['code' => '2140', 'name_en' => 'Accrued Expenses', 'type' => 'liability', 'subtype' => 'current_liability'],

            // Equity
            ['code' => '3000', 'name_en' => 'Equity', 'type' => 'equity', 'subtype' => 'equity', 'is_system' => true],
            ['code' => '3100', 'name_en' => 'Owner\'s Capital', 'type' => 'equity', 'subtype' => 'equity'],
            ['code' => '3200', 'name_en' => 'Retained Earnings', 'type' => 'equity', 'subtype' => 'equity', 'is_system' => true],
            ['code' => '3300', 'name_en' => 'Current Year Earnings', 'type' => 'equity', 'subtype' => 'equity', 'is_system' => true],

            // Income
            ['code' => '4000', 'name_en' => 'Income', 'type' => 'income', 'subtype' => 'operating_revenue', 'is_system' => true],

            // Other revenue & FX
            ['code' => '4900', 'name_en' => 'Other Income', 'type' => 'income', 'subtype' => 'other_revenue'],
            ['code' => '4910', 'name_en' => 'FX Gain', 'type' => 'income', 'subtype' => 'other_revenue', 'is_system' => true],

            // Operating expenses
            ['code' => '6000', 'name_en' => 'Operating Expenses', 'type' => 'expense', 'subtype' => 'operating_expense', 'is_system' => true],
            ['code' => '6100', 'name_en' => 'Salary Expense', 'type' => 'expense', 'subtype' => 'operating_expense'],
            ['code' => '6110', 'name_en' => 'Staff Bonus', 'type' => 'expense', 'subtype' => 'operating_expense'],
            ['code' => '6200', 'name_en' => 'Rent', 'type' => 'expense', 'subtype' => 'operating_expense'],
            ['code' => '6300', 'name_en' => 'Utilities', 'type' => 'expense', 'subtype' => 'operating_expense'],
            ['code' => '6400', 'name_en' => 'Office Supplies', 'type' => 'expense', 'subtype' => 'operating_expense'],
            ['code' => '6500', 'name_en' => 'Travel & Transport', 'type' => 'expense', 'subtype' => 'operating_expense'],
            ['code' => '6600', 'name_en' => 'Professional Fees', 'type' => 'expense', 'subtype' => 'operating_expense'],
            ['code' => '6700', 'name_en' => 'Bank Charges', 'type' => 'expense', 'subtype' => 'operating_expense'],
            ['code' => '6800', 'name_en' => 'Depreciation Expense', 'type' => 'expense', 'subtype' => 'operating_expense'],
            ['code' => '6900', 'name_en' => 'Miscellaneous Expense', 'type' => 'expense', 'subtype' => 'operating_expense'],

            // Other expenses & FX
            ['code' => '7900', 'name_en' => 'FX Loss', 'type' => 'expense', 'subtype' => 'other_expense', 'is_system' => true],
        ];
    }

    private static function serviceTemplate(): array
    {
        return array_merge(self::core(), [
            ['code' => '4100', 'name_en' => 'Service Revenue', 'type' => 'income', 'subtype' => 'operating_revenue'],
            ['code' => '4200', 'name_en' => 'Consulting Revenue', 'type' => 'income', 'subtype' => 'operating_revenue'],
        ]);
    }

    private static function retailTemplate(): array
    {
        return array_merge(self::core(), [
            ['code' => '1170', 'name_en' => 'Inventory', 'type' => 'asset', 'subtype' => 'current_asset', 'is_control' => true, 'control_type' => 'inventory'],
            ['code' => '4100', 'name_en' => 'Sales Revenue', 'type' => 'income', 'subtype' => 'operating_revenue'],
            ['code' => '4150', 'name_en' => 'Sales Returns & Allowances', 'type' => 'income', 'subtype' => 'operating_revenue'],
            ['code' => '5000', 'name_en' => 'Cost of Goods Sold', 'type' => 'expense', 'subtype' => 'cost_of_sales'],
        ]);
    }

    private static function manufacturingTemplate(): array
    {
        return array_merge(self::core(), [
            ['code' => '1170', 'name_en' => 'Raw Materials', 'type' => 'asset', 'subtype' => 'current_asset', 'is_control' => true, 'control_type' => 'inventory'],
            ['code' => '1180', 'name_en' => 'Work-in-Progress', 'type' => 'asset', 'subtype' => 'current_asset'],
            ['code' => '1190', 'name_en' => 'Finished Goods', 'type' => 'asset', 'subtype' => 'current_asset'],
            ['code' => '4100', 'name_en' => 'Product Sales Revenue', 'type' => 'income', 'subtype' => 'operating_revenue'],
            ['code' => '5000', 'name_en' => 'Cost of Goods Sold', 'type' => 'expense', 'subtype' => 'cost_of_sales'],
            ['code' => '5100', 'name_en' => 'Direct Labor', 'type' => 'expense', 'subtype' => 'cost_of_sales'],
            ['code' => '5200', 'name_en' => 'Manufacturing Overhead', 'type' => 'expense', 'subtype' => 'cost_of_sales'],
        ]);
    }

    private static function logisticsTemplate(): array
    {
        return array_merge(self::core(), [
            ['code' => '1171', 'name_en' => 'Packaging Materials', 'type' => 'asset', 'subtype' => 'current_asset', 'is_control' => true, 'control_type' => 'inventory'],
            ['code' => '1300', 'name_en' => 'COD Receivable', 'type' => 'asset', 'subtype' => 'current_asset'],
            ['code' => '4100', 'name_en' => 'Delivery Revenue', 'type' => 'income', 'subtype' => 'operating_revenue'],
            ['code' => '4110', 'name_en' => 'Packaging Revenue', 'type' => 'income', 'subtype' => 'operating_revenue'],
            ['code' => '4120', 'name_en' => 'COD Commission', 'type' => 'income', 'subtype' => 'operating_revenue'],
            ['code' => '5000', 'name_en' => 'Direct Delivery Costs', 'type' => 'expense', 'subtype' => 'cost_of_sales'],
            ['code' => '5100', 'name_en' => 'Inside Valley Charges', 'type' => 'expense', 'subtype' => 'cost_of_sales'],
            ['code' => '5200', 'name_en' => 'Outside Valley Charges', 'type' => 'expense', 'subtype' => 'cost_of_sales'],
            ['code' => '5300', 'name_en' => 'Courier Cancellation Charges', 'type' => 'expense', 'subtype' => 'cost_of_sales'],
            ['code' => '5400', 'name_en' => 'Banking Charges (COD)', 'type' => 'expense', 'subtype' => 'cost_of_sales'],
        ]);
    }

    /**
     * Personal / household accounting. Adds income streams and everyday
     * spending accounts a person tracks (as opposed to a business). Granular
     * day-to-day breakdown lives in Categories (see
     * CompanyProvisioningService::DEFAULT_PERSONAL_CATEGORIES); these accounts
     * are the GL buckets those categories roll up into.
     */
    private static function personalTemplate(): array
    {
        return array_merge(self::core(), [
            // Personal income streams (parent to 4000 Income by code prefix).
            ['code' => '4100', 'name_en' => 'Salary & Wages', 'type' => 'income', 'subtype' => 'operating_revenue'],
            ['code' => '4200', 'name_en' => 'Business & Freelance Income', 'type' => 'income', 'subtype' => 'operating_revenue'],
            ['code' => '4300', 'name_en' => 'Investment & Interest Income', 'type' => 'income', 'subtype' => 'other_revenue'],
            ['code' => '4400', 'name_en' => 'Rental Income', 'type' => 'income', 'subtype' => 'other_revenue'],
            ['code' => '4500', 'name_en' => 'Gifts & Other Income', 'type' => 'income', 'subtype' => 'other_revenue'],

            // Household spending sub-accounts that nest cleanly under existing
            // 6x00 parents by code prefix: 63xx -> 6300 Utilities, 65xx -> 6500
            // Travel & Transport. Finer breakdown (food, health, education,
            // etc.) is expressed as Categories, which is what the income/expense
            // form groups by — see CompanyProvisioningService.
            ['code' => '6310', 'name_en' => 'Electricity & Water', 'type' => 'expense', 'subtype' => 'operating_expense'],
            ['code' => '6320', 'name_en' => 'Internet & Mobile', 'type' => 'expense', 'subtype' => 'operating_expense'],
            ['code' => '6510', 'name_en' => 'Fuel & Vehicle', 'type' => 'expense', 'subtype' => 'operating_expense'],
            ['code' => '6520', 'name_en' => 'Public Transport', 'type' => 'expense', 'subtype' => 'operating_expense'],
        ]);
    }

    private static function blankTemplate(): array
    {
        return array_filter(self::core(), fn (array $a) => $a['is_system'] ?? false);
    }
}
