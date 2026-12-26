<?php

namespace App\Mcp;

use App\Services\Vendors\VendorShopPuller;

/**
 * Every list and report the app has a screen for and the connector had no tool
 * for, gathered by the part of the business it belongs to.
 *
 * Each answers from the screen's own route, so its figures are the screen's
 * figures and its gates the screen's gates. Not here, on purpose: people's
 * logins, roles and sessions, connector and integration secrets, DMS and NCM
 * credentials, chat, uploaded files, and riders' positions on a map. What is
 * here still loses phones, emails, addresses, account and ID numbers on the way
 * out (PrivateDetails).
 *
 * Every person-to-screen rule is on the route; see ScreenView for the few
 * routes that have none.
 */
final class ScreenReads
{
    /** @return list<ScreenTool> */
    public static function all(): array
    {
        return [
            self::vendorsAndPayables(),
            self::cashAndBank(),
            self::codAndDailyCash(),
            self::peopleAndPay(),
            self::dmsAndNcm(),
            self::ledgerBooks(),
            self::managementReports(),
            self::billingStockAssets(),
            self::recordsAndHistory(),
        ];
    }

    private const DATES = ['from' => 'start_date', 'to' => 'end_date'];

    private const FROM_TO = ['from' => 'from', 'to' => 'to'];

    private static function vendorsAndPayables(): ScreenTool
    {
        return new ScreenTool('vendors_and_payables', 'Vendors, dues and loans',
            'Vendors and what is owed to and by them, scheduled payments, and the company\'s loans and payables.', [
                new ScreenView('vendors', 'every vendor or supplier, with payment days and spend.', '/vendors',
                    ['search' => 'search', 'active' => 'is_active', 'type' => 'vendor_type'],
                    drop: ['notes']),
                new ScreenView('vendor_statement', 'one vendor\'s settlements or purchases line by line, with totals.',
                    '/vendors/{id}/statement', ['id' => '{id}'] + self::DATES, ['id'], paged: false),
                new ScreenView('vendor_dues', 'money vendors owe the company. status: outstanding, collected, cancelled.',
                    '/creditors', ['status' => 'status', 'vendor_id' => 'vendor_id'] + self::DATES),
                new ScreenView('scheduled_payments', 'payments due to vendors on a schedule. status: active, paused, completed, cancelled.',
                    '/scheduled-payments', ['status' => 'status', 'vendor_id' => 'vendor_id']),
                new ScreenView('loans_and_payables', 'loans borrowed and other payables, with what is repaid.'
                    .' type: loan_borrowed, payable. status: outstanding, paid, cancelled.',
                    '/liabilities', ['type' => 'type', 'status' => 'status'] + self::DATES),
            ]);
    }

    private static function cashAndBank(): ScreenTool
    {
        return new ScreenTool('cash_and_bank', 'Cash, wallets and bank',
            'What is in each cash box, wallet and bank account by the app\'s own books, and what moved between them.', [
                new ScreenView('balances', 'the balance of each payment method now, and what is promised out of it.',
                    '/payment-methods/balances', paged: false,
                    needs: ['bank_recon', 'contra', 'cash_reconciliation', 'cod_cashout', 'expenses', 'expense_vouchers']),
                new ScreenView('bank_accounts', 'the company\'s bank accounts by name.', '/bank-accounts',
                    drop: ['bank_transactions', 'bank_reconciliations'], paged: false),
                new ScreenView('bank_transactions', 'imported bank statement lines, and the entry each is matched to.',
                    '/bank-reconciliation',
                    ['bank_account_id' => 'bank_account_id', 'matched' => 'is_matched'] + self::DATES,
                    drop: ['import_batch'], maskNumbers: true),
                new ScreenView('bank_matches', 'what needs a look on a bank statement: likely matches, amounts that differ,'
                    .' possible double payments, lines with no entry and settlements with no payment. Certain matches are'
                    .' only counted. The last 31 days of the statement unless dates are given. Confirmed in the app.',
                    '/bank-reconciliation/review', ['bank_account_id' => 'bank_account_id'] + self::DATES,
                    paged: false, maskNumbers: true, prepare: fn (array $query) => $query + ['exceptions_only' => 1]),
                new ScreenView('money_check', 'the nightly check of the DMS, riders\' entries, Fonepay and the bank against each other: what does'
                    .' not agree, by rider or vendor, and what it cannot tell yet. enabled says whether it is on, last_run_at when it'
                    .' last looked. feeds says up to which day each statement is here, and what Fonepay\'s and CorporatePAY\'s mails and the'
                    .' Slack channel last gave. A difference is a question, not a charge.', '/money-check', drop: ['explained'], paged: false),
                new ScreenView('contra_entries', 'transfers between cash, wallets and banks.', '/contra-entries', self::DATES),
                new ScreenView('cash_counts', 'daily cash reconciliations: counted against expected.', '/cash-reconciliations', self::DATES),
                new ScreenView('intercompany', 'entries between the group\'s companies.', '/intercompany', drop: ['company']),
            ]);
    }

    private static function codAndDailyCash(): ScreenTool
    {
        return new ScreenTool('cod_and_daily_cash', 'COD settlements and rider cash',
            'COD cashouts one by one, what riders hand in, and what is still waiting for approval.', [
                new ScreenView('rider_collections', 'what each rider submitted from the rider app: parcels, cash, Fonepay.'
                    .' status: pending, approved, rejected.', '/daily-collections',
                    ['status' => 'status', 'staff_id' => 'staff_id'] + self::DATES),
                new ScreenView('daily_cash_list', 'daily cash entries. status: pending, approved, rejected.', '/daily-cash',
                    ['date' => 'date', 'staff_id' => 'staff_id', 'status' => 'status']),
                new ScreenView('cod_cashouts_list', 'COD cashouts one by one with every charge. status: pending, completed, cancelled.',
                    '/cod-cashouts', ['status' => 'status', 'vendor_name' => 'vendor_name', 'staff_id' => 'staff_id'] + self::DATES),
                new ScreenView('cod_payment_calendar', 'which vendors are due their COD, for the week from a day: due by a DMS invoice, or expected on a usual day. schedule has every vendor\'s payment days.',
                    '/cod-cashouts/payment-calendar', ['date' => 'date'], paged: false),
                new ScreenView('cod_flow', 'COD collected against COD paid out, by payment method.', '/cod-flow', self::DATES, paged: false),
                new ScreenView('cod_in_the_books', 'how much of the COD charges has reached the books.',
                    '/cod-cashouts/ledger-reconciliation', self::DATES, paged: false),
                new ScreenView('late_cash_penalties', 'penalties for daily cash not submitted. status: active, waived.',
                    '/daily-cash-penalties', ['month' => 'month', 'staff_id' => 'staff_id', 'status' => 'status'],
                    prepare: function (array $query) {
                        if (isset($query['month'])) {
                            if (! preg_match('/^(\d{4})-(\d{2})$/', (string) $query['month'], $m)) {
                                throw new \InvalidArgumentException('"month" must be YYYY-MM.');
                            }
                            $query['year'] = (int) $m[1];
                            $query['month'] = (int) $m[2];
                        }

                        return $query;
                    }),
            ]);
    }

    private static function peopleAndPay(): ScreenTool
    {
        return new ScreenTool('people_and_pay', 'Attendance, leave and salaries',
            'Who was in, who is on leave, what riders delivered, and what people are paid.', [
                new ScreenView('attendance_days', 'attendance day by day. status: present, absent, half_day, leave, holiday, weekend.',
                    '/attendance', self::FROM_TO + ['staff_id' => 'staff_id', 'status' => 'status']),
                new ScreenView('leave_requests', 'leave asked for. status: pending, approved, rejected.',
                    '/leave-requests', ['status' => 'status', 'staff_id' => 'staff_id']),
                new ScreenView('leave_summary', 'leave by type and person. Needs a month, or from and to.',
                    '/hr/leave-summary', ['month' => 'month'] + self::DATES, paged: false),
                new ScreenView('attendance_corrections', 'corrections people asked for. status: pending, approved, rejected.',
                    '/attendance/change-requests', ['status' => 'status']),
                new ScreenView('fingerprint_punches', 'punches from the fingerprint device.', '/biometric/punches',
                    self::FROM_TO + ['staff_id' => 'staff_id']),
                new ScreenView('riders_out_today', 'riders on shift today: when last seen and how far they have gone, not where.',
                    '/live-locations', paged: false),
                new ScreenView('rider_performance', 'parcels, earnings and cost per rider. `expenses` are approved and come off net; `expenses_pending` are claims still waiting and do not.',
                    '/hr/rider-performance', self::DATES, paged: false),
                new ScreenView('salary_payments', 'salary entries. status: pending, paid, cancelled.', '/salary-payments',
                    ['month' => 'month', 'status' => 'status', 'staff_id' => 'staff_id', 'search' => 'search']),
                new ScreenView('payroll_by_month', 'payroll totals for every month.', '/payroll-summary', paged: false),
                new ScreenView('pay_for_attendance', 'what one person\'s attendance comes to for a month.',
                    '/salary-payments/attendance-payable', ['staff_id' => 'staff_id', 'month' => 'month'], ['staff_id', 'month'], paged: false),
                new ScreenView('payroll_against_attendance', 'salary entered against what attendance comes to. Needs a month, or from and to.',
                    '/hr/payroll-vs-attendance', ['month' => 'month'] + self::DATES, needs: ['salary'], paged: false),
                new ScreenView('letters_issued', 'HR letters made in the app, by title. Not their text.', '/documents',
                    ['search' => 'search', 'staff_id' => 'staff_id'] + self::FROM_TO),
                new ScreenView('complaints', 'staff complaints by subject. What was written is only in the app.'
                    .' status: open, acknowledged, resolved, dismissed.', '/complaints',
                    ['status' => 'status', 'staff_id' => 'staff_id'], adminModule: 'complaints', drop: ['body', 'review_comment']),
            ]);
    }

    private static function dmsAndNcm(): ScreenTool
    {
        return new ScreenTool('dms_and_ncm', 'Parcels, DMS, NCM and vendor shops',
            'What was last synced from the DMS, from NCM and from vendors\' own shops. Nothing here fetches live.', [
                new ScreenView('parcels', 'parcels from the DMS, by delivery date.', '/dms-sync/packages',
                    self::FROM_TO + ['vendor_name' => 'vendor', 'rider' => 'rider', 'status' => 'status', 'search' => 'search']),
                new ScreenView('parcel_status', 'every parcel of the shops followed under DMS Sync, by the day it was made: prepaid ones, returns,'
                    .' Verified and Invoiced too, with the DMS invoice in invoice_no. read_at says when. search takes several phones, names or parcel numbers with commas'
                    .' between them, and each row says which it matched.',
                    '/dms-sync/parcel-status', self::FROM_TO + ['vendor_name' => 'vendor', 'status' => 'status', 'search' => 'search']),
                new ScreenView('dms_vendors', 'vendors in the DMS with parcels, COD and balance.', '/dms-sync/vendors', self::FROM_TO, paged: false),
                new ScreenView('dms_vendor_statement', 'one DMS vendor\'s running balance.', '/dms-sync/vendors/{vendorAccountId}/statement',
                    ['id' => '{vendorAccountId}'] + self::FROM_TO, ['id'], paged: false),
                new ScreenView('rider_cod_check', 'per rider and day: COD delivered in the DMS against what was handed in.',
                    '/dms-sync/rider-settlements', self::FROM_TO + ['rider' => 'rider', 'status' => 'status'],
                    drop: ['staff_choices', 'candidates'], paged: false),
                new ScreenView('rider_parcels', 'the parcels behind a rider\'s day.', '/dms-sync/rider-assignments',
                    ['date' => 'date', 'rider' => 'rider', 'staff_id' => 'staff_id']),
                new ScreenView('busy_days', 'how many parcels to expect today, tomorrow and on the next busy day, with the festival, the valley and'
                    .' outside parts, the riders needed and expected, and yesterday\'s prediction beside what came. ready says whether it can answer,'
                    .' yesterday_read_whole whether it has all of yesterday. Counts only.', '/parcel-forecast/daily', paged: false),
                new ScreenView('dms_sync_history', 'when the DMS was last read, and what failed.', '/dms-sync/logs'),
                new ScreenView('ncm_orders', 'orders sent through Nepal Can Move. status: in_transit, cod_pending, released, cancelled, unknown.',
                    '/ncm/orders', self::FROM_TO + ['status' => 'bucket', 'search' => 'search']),
                new ScreenView('ncm_summary', 'NCM orders and COD in total.', '/ncm/summary', self::FROM_TO, paged: false),
                new ScreenView('ncm_against_cashouts', 'NCM\'s COD matched against the vendor cashouts.', '/ncm/reconciliation', self::FROM_TO, paged: false),
                new ScreenView('ncm_cod_transfers', 'COD NCM has paid over.', '/ncm/cod-transfers', self::FROM_TO + ['search' => 'search']),
                new ScreenView('ncm_in_the_books', 'NCM\'s transfers against the books, month by month: COD, charges and rebate on both sides, and what differs.',
                    '/ncm/cod-transfers/books', self::FROM_TO, ['from', 'to'], paged: false),
                new ScreenView('ncm_cod_transfer', 'one NCM transfer, order by order.', '/ncm/cod-transfers/{id}', ['id' => '{id}'], ['id'], paged: false),
                new ScreenView('exchange_orders', 'exchange parcels riders logged. status: pending, verified, rejected.', '/exchange-orders',
                    ['status' => 'status', 'vendor_name' => 'vendor', 'staff_id' => 'staff_id', 'search' => 'search'] + self::FROM_TO,
                    drop: ['attachments']),
                new ScreenView('vendor_shop_totals', 'orders, stock and purchases pulled from vendors\' shops, in total.',
                    '/vendor-shop-data/summary', ['vendor_id' => 'vendor_id'], paged: false),
                new ScreenView('vendor_shop_list', 'one of those lists. dataset: '.implode(', ', VendorShopPuller::DATASETS).'.',
                    '/vendor-shop-data/{dataset}',
                    ['dataset' => '{dataset}', 'vendor_id' => 'vendor_id', 'search' => 'search', 'from' => 'from_date', 'to' => 'to_date'],
                    ['dataset']),
                new ScreenView('integrations', 'which outside systems are connected and when each last ran.', '/integrations', paged: false),
            ]);
    }

    private static function ledgerBooks(): ScreenTool
    {
        return new ScreenTool('ledger_books', 'Accounts and journal',
            'The double-entry books themselves: chart of accounts, journal entries, one account\'s ledger, and the VAT books.', [
                new ScreenView('accounts', 'the chart of accounts.', '/accounts', permission: 'gl.account.view', paged: false),
                new ScreenView('journal_entries', 'journal entries with their lines, posted and draft.', '/journal-entries',
                    self::FROM_TO, permission: 'gl.journal.view'),
                new ScreenView('account_ledger', 'every movement on one account.', '/reports/ledger/{accountId}',
                    ['id' => '{accountId}'] + self::FROM_TO, ['id', 'from', 'to'], permission: 'reports.financial.view', paged: false),
                new ScreenView('fiscal_years', 'fiscal years and which periods are locked.', '/fiscal-years',
                    needs: ['general_ledger'], permission: 'gl.period.view', paged: false),
                new ScreenView('sales_book', 'the VAT sales book.', '/reports/sales-book', self::FROM_TO, ['from', 'to'],
                    needs: ['general_ledger'], permission: 'tax.return.view', paged: false),
                new ScreenView('purchase_book', 'the VAT purchase book.', '/reports/purchase-book', self::FROM_TO, ['from', 'to'],
                    needs: ['general_ledger'], permission: 'tax.return.view', paged: false),
            ]);
    }

    private static function managementReports(): ScreenTool
    {
        return new ScreenTool('management_reports', 'Management reports',
            'The app\'s dashboard and logistics reports.', [
                new ScreenView('dashboard', 'the company dashboard\'s figures. This month unless from and to are given.',
                    '/dashboard', self::FROM_TO, needs: ['reports'], paged: false),
                new ScreenView('income_and_expense', 'income and expense entries by month, category and payment method, whatever their status.',
                    '/reports', self::DATES, ['from', 'to'], paged: false),
                new ScreenView('cod_reconciliation', 'COD collected, charged and paid out, by vendor and by rider.',
                    '/reports/cod-reconciliation', self::DATES, paged: false),
                new ScreenView('delivery_profitability', 'delivery income against delivery costs over time.',
                    '/reports/delivery-profitability', self::DATES + ['period' => 'period'], ['from', 'to'], paged: false),
                new ScreenView('rider_usual_expenses', 'what each rider usually claims a day, by kind of expense, and how often they went above it. The last 90 days unless from and to are given.',
                    '/expense-vouchers/rider-usual', ['from' => 'from_date', 'to' => 'to_date'], paged: false),
                new ScreenView('vehicle_costs', 'what each vehicle has cost.', '/reports/vehicle-costs', self::DATES, paged: false),
            ]);
    }

    private static function billingStockAssets(): ScreenTool
    {
        return new ScreenTool('billing_stock_assets', 'Invoices, bills, stock and assets',
            'Customer invoices, supplier bills, inventory and fixed assets.', [
                new ScreenView('customers', 'customers.', '/customers', ['search' => 'q'], permission: 'ar.customer.view'),
                new ScreenView('invoices', 'customer invoices.', '/invoices', ['status' => 'status'] + self::FROM_TO, permission: 'ar.invoice.view'),
                new ScreenView('customer_payments', 'payments from customers.', '/customer-payments', permission: 'ar.payment.view'),
                new ScreenView('receivables_by_age', 'unpaid invoices by how late they are.', '/reports/ar-aging',
                    ['as_of' => 'as_of'], permission: 'ar.invoice.view', paged: false),
                new ScreenView('bills', 'supplier bills.', '/bills', ['status' => 'status', 'vendor_id' => 'vendor_id'] + self::FROM_TO, permission: 'ap.bill.view'),
                new ScreenView('vendor_payments', 'payments to suppliers against bills.', '/vendor-payments', permission: 'ap.payment.view'),
                new ScreenView('payables_by_age', 'unpaid bills by how late they are.', '/reports/ap-aging',
                    ['as_of' => 'as_of'], permission: 'ap.bill.view', paged: false),
                new ScreenView('items', 'inventory items.', '/items', ['search' => 'q', 'type' => 'type'], permission: 'inventory.item.view'),
                new ScreenView('warehouses', 'warehouses.', '/warehouses', permission: 'inventory.item.view', paged: false),
                new ScreenView('stock_movements', 'stock in and out.', '/stock-movements', self::FROM_TO, permission: 'inventory.stock.view'),
                new ScreenView('stock_value', 'what the stock is worth.', '/reports/stock-valuation', permission: 'inventory.stock.view', paged: false),
                new ScreenView('fixed_assets', 'fixed assets.', '/fixed-assets'),
                new ScreenView('asset_register', 'book value of every asset still held.', '/reports/asset-register', paged: false),
            ]);
    }

    private static function recordsAndHistory(): ScreenTool
    {
        return new ScreenTool('records_and_history', 'Categories and history',
            'Income and expense categories, and who did what in the app, including through this connector.', [
                new ScreenView('categories', 'income and expense categories. type: income, expense.', '/categories',
                    ['type' => 'type'], needs: ['income', 'expenses', 'transactions', 'expense_vouchers'], paged: false),
                new ScreenView('voucher_history', 'everything done to one expense voucher.', '/expense-vouchers/{id}/log',
                    ['id' => '{id}'], ['id'], paged: false),
                new ScreenView('audit_log', 'every change, who made it and through what (`via` is mcp for a Claude connector).',
                    '/entry-logs', ['module' => 'module', 'action' => 'action'] + self::DATES, adminModule: 'audit_log',
                    drop: ['company', 'performed_by_user'],
                    // The route answers for every company unless told which.
                    prepare: fn (array $query) => ['company_id' => app('currentCompany')->id] + $query),
                new ScreenView('deleted_entries', 'what was deleted or rejected, and why.', '/deleted-entries',
                    ['module' => 'module', 'search' => 'search'] + self::DATES, adminModule: 'deleted_entries'),
            ]);
    }
}
