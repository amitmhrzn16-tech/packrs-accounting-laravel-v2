<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Gives the oldest tables the `company_id` index the rest of the schema has.
 *
 * Every read in this app is tenant-scoped — `where('company_id', $id)` is the
 * first clause of practically every query — and the tables added since have
 * been indexed for it: `transactions`, `cod_cashouts`, `journal_entries` and
 * `entry_logs` all lead on `company_id`. The ten tables here came from the
 * original 2024_01_01_* migrations, which created them with a primary key and
 * nothing else. So `GET /companies/{id}/staff` scans every staff row in the
 * install, `/salary-payments` scans every payment ever made, and the cost of
 * one company's page grows with every other company's data. Nothing is wrong
 * with the answers; they just get slower for reasons a tenant can't see and
 * can't do anything about.
 *
 * The second column of each index is the filter that most often rides along
 * with `company_id` in this codebase, so the common listing is served by the
 * index alone rather than by a scan of one tenant's slice:
 *
 *   staff                   is_active   — every staff list hides leavers
 *   categories              type        — income vs expense pickers
 *   advance_payments        date        — filtered and ordered by date
 *   salary_payments         status      — payroll boards group by status
 *   daily_cash_payments     date        — the daily cash page is a day at a time
 *   bank_reconciliations    bank_account_id, reconciliation_date
 *   dms_synced_transactions match_status — the reconciliation view's whole job
 *
 * `bank_accounts` gets `company_id` alone: the table is small and always read
 * whole for a company.
 *
 * `chat_messages` is indexed on the pair a direct message is looked up by, in
 * both directions, because the conversation query asks for either ordering.
 *
 * `company_users` already has a unique on (user_id, company_id), which serves
 * "may this user see this company" but not "who is in this company" — the
 * users-and-permissions screen. Hence the reversed pair.
 *
 * Deliberately left alone: `audit_logs`, `recurring_entries` and
 * `import_batches`. Nothing in the application reads or writes them any more
 * (the audit trail moved to spatie/activitylog's `activity_log`), and an index
 * on a table nobody queries is write cost with no read to pay for it.
 *
 * Written with a guard on each index so it is safe on an install where one was
 * already added by hand.
 */
return new class extends Migration
{
    /**
     * @var array<string, array<string, list<string>>> table => index name => columns
     */
    private const INDEXES = [
        'staff' => [
            'staff_company_active_idx' => ['company_id', 'is_active'],
        ],
        'categories' => [
            'categories_company_type_idx' => ['company_id', 'type'],
        ],
        'bank_accounts' => [
            'bank_accounts_company_idx' => ['company_id'],
        ],
        'advance_payments' => [
            'advance_payments_company_date_idx' => ['company_id', 'date'],
            'advance_payments_company_staff_idx' => ['company_id', 'staff_id'],
        ],
        'salary_payments' => [
            'salary_payments_company_status_idx' => ['company_id', 'status'],
            'salary_payments_company_staff_idx' => ['company_id', 'staff_id'],
        ],
        'daily_cash_payments' => [
            'daily_cash_company_date_idx' => ['company_id', 'date'],
            'daily_cash_company_status_idx' => ['company_id', 'status'],
        ],
        'bank_reconciliations' => [
            'bank_recon_company_account_date_idx' => ['company_id', 'bank_account_id', 'reconciliation_date'],
        ],
        'dms_synced_transactions' => [
            'dms_synced_company_match_idx' => ['company_id', 'match_status'],
            'dms_synced_log_idx' => ['sync_log_id'],
        ],
        'chat_messages' => [
            'chat_messages_company_created_idx' => ['company_id', 'created_at'],
            'chat_messages_sender_recipient_idx' => ['sender_id', 'recipient_id'],
            'chat_messages_recipient_sender_idx' => ['recipient_id', 'sender_id'],
        ],
        'company_users' => [
            'company_users_company_user_idx' => ['company_id', 'user_id'],
        ],
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $table => $indexes) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            $existing = $this->indexNames($table);

            Schema::table($table, function (Blueprint $blueprint) use ($table, $indexes, $existing) {
                foreach ($indexes as $name => $columns) {
                    if (in_array($name, $existing, true)) {
                        continue;
                    }

                    // A column named in the index but missing from the table
                    // (an install that never ran one of the extend_* migrations)
                    // would abort the whole migration for the sake of one index.
                    foreach ($columns as $column) {
                        if (! Schema::hasColumn($table, $column)) {
                            continue 2;
                        }
                    }

                    $blueprint->index($columns, $name);
                }
            });
        }
    }

    public function down(): void
    {
        foreach (self::INDEXES as $table => $indexes) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            $existing = $this->indexNames($table);

            Schema::table($table, function (Blueprint $blueprint) use ($indexes, $existing) {
                foreach (array_keys($indexes) as $name) {
                    if (in_array($name, $existing, true)) {
                        $blueprint->dropIndex($name);
                    }
                }
            });
        }
    }

    /** @return list<string> */
    private function indexNames(string $table): array
    {
        return array_map(
            static fn (array $index): string => (string) $index['name'],
            Schema::getIndexes($table),
        );
    }
};
