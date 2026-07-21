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
    public const TEMPLATES = ['service', 'retail', 'clothing', 'manufacturing', 'logistics', 'personal', 'blank'];

    public static function get(string $key): array
    {
        return match ($key) {
            'service' => self::serviceTemplate(),
            'retail' => self::retailTemplate(),
            'clothing' => self::clothingTemplate(),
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

    private static function clothingTemplate(): array
    {
        return array_merge(self::core(), [
            ['code' => '1170', 'name_en' => 'Clothing Inventory', 'type' => 'asset', 'subtype' => 'current_asset', 'is_control' => true, 'control_type' => 'inventory'],
            ['code' => '4100', 'name_en' => 'Clothing Sales Revenue', 'type' => 'income', 'subtype' => 'operating_revenue'],
            ['code' => '4110', 'name_en' => 'Online Sales Revenue', 'type' => 'income', 'subtype' => 'operating_revenue'],
            ['code' => '4150', 'name_en' => 'Sales Returns & Allowances', 'type' => 'income', 'subtype' => 'operating_revenue'],
            ['code' => '4160', 'name_en' => 'Sales Discounts', 'type' => 'income', 'subtype' => 'operating_revenue'],
            ['code' => '5000', 'name_en' => 'Cost of Goods Sold', 'type' => 'expense', 'subtype' => 'cost_of_sales'],
            ['code' => '5100', 'name_en' => 'Freight & Customs Duty', 'type' => 'expense', 'subtype' => 'cost_of_sales'],
            ['code' => '5200', 'name_en' => 'Inventory Shrinkage & Damages', 'type' => 'expense', 'subtype' => 'cost_of_sales'],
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
     * Personal finance for an individual (non-business) user. Built on the
     * system-only core so business accounts like Salary Expense or AP detail
     * accounts don't clutter a personal ledger; the freed 6xxx codes are
     * reused for personal spending categories.
     */
    private static function personalTemplate(): array
    {
        return array_merge(self::blankTemplate(), [
            // Assets
            ['code' => '1150', 'name_en' => 'Savings & Investments', 'type' => 'asset', 'subtype' => 'current_asset'],
            ['code' => '1160', 'name_en' => 'Money Lent to Others', 'type' => 'asset', 'subtype' => 'current_asset'],

            // Liabilities
            ['code' => '2130', 'name_en' => 'Personal Loans', 'type' => 'liability', 'subtype' => 'current_liability'],
            ['code' => '2140', 'name_en' => 'Credit Card Payable', 'type' => 'liability', 'subtype' => 'current_liability'],

            // Income
            ['code' => '4100', 'name_en' => 'Salary Income', 'type' => 'income', 'subtype' => 'operating_revenue'],
            ['code' => '4110', 'name_en' => 'Freelance & Side Income', 'type' => 'income', 'subtype' => 'operating_revenue'],
            ['code' => '4120', 'name_en' => 'Interest & Dividend Income', 'type' => 'income', 'subtype' => 'operating_revenue'],
            ['code' => '4130', 'name_en' => 'Rental Income', 'type' => 'income', 'subtype' => 'operating_revenue'],

            // Personal spending categories
            ['code' => '6100', 'name_en' => 'Rent & Housing', 'type' => 'expense', 'subtype' => 'operating_expense'],
            ['code' => '6200', 'name_en' => 'Food & Groceries', 'type' => 'expense', 'subtype' => 'operating_expense'],
            ['code' => '6300', 'name_en' => 'Utilities & Bills', 'type' => 'expense', 'subtype' => 'operating_expense'],
            ['code' => '6400', 'name_en' => 'Transportation & Fuel', 'type' => 'expense', 'subtype' => 'operating_expense'],
            ['code' => '6500', 'name_en' => 'Health & Medical', 'type' => 'expense', 'subtype' => 'operating_expense'],
            ['code' => '6600', 'name_en' => 'Education', 'type' => 'expense', 'subtype' => 'operating_expense'],
            ['code' => '6700', 'name_en' => 'Shopping & Clothing', 'type' => 'expense', 'subtype' => 'operating_expense'],
            ['code' => '6800', 'name_en' => 'Entertainment & Subscriptions', 'type' => 'expense', 'subtype' => 'operating_expense'],
            ['code' => '6900', 'name_en' => 'Family Support & Donations', 'type' => 'expense', 'subtype' => 'operating_expense'],
        ]);
    }

    private static function blankTemplate(): array
    {
        return array_filter(self::core(), fn (array $a) => $a['is_system'] ?? false);
    }
}
