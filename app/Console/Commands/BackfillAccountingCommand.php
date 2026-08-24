<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Services\Accounting\BackfillService;
use App\Services\Accounting\CompanyProvisioningService;
use Illuminate\Console\Command;

class BackfillAccountingCommand extends Command
{
    protected $signature = 'accounting:backfill
        {--company= : Company ID; omit to run for every company}
        {--template=logistics : CoA template to provision if company has no accounts yet}
        {--dry-run : Run inside a transaction that rolls back at the end}
    ';

    protected $description = 'Convert legacy transactions/salary/advances/cod into balanced journal entries.';

    public function handle(
        BackfillService $backfill,
        CompanyProvisioningService $provisioner,
    ): int {
        $companyId = $this->option('company');
        $template = (string) $this->option('template');
        $dryRun = (bool) $this->option('dry-run');

        $query = Company::query()->withoutTrashed();
        if ($companyId) {
            $query->where('id', $companyId);
        }

        $companies = $query->get();

        if ($companies->isEmpty()) {
            $this->warn('No companies matched.');

            return self::SUCCESS;
        }

        if ($dryRun) {
            $this->warn('Dry run — all changes will roll back.');
            \DB::beginTransaction();
        }

        $total = [
            'companies' => 0,
            'migrated' => 0,
            'skipped' => 0,
            'errors' => 0,
        ];

        foreach ($companies as $company) {
            $this->info("→ {$company->name} ({$company->id})");
            app()->instance('currentCompany', $company);
            setPermissionsTeamId($company->id);

            if ($company->accounts()->count() === 0) {
                $this->line("  provisioning CoA [{$template}] + default modules");
                $provisioner->provision(
                    $company,
                    $template,
                    CompanyProvisioningService::DEFAULT_ENABLED_MODULES,
                );
            }

            $result = $backfill->run($company);
            foreach ($result as $source => $counts) {
                $this->line(sprintf(
                    '  %-22s migrated=%d skipped=%d errors=%d',
                    $source,
                    $counts['migrated'],
                    $counts['skipped'],
                    count($counts['errors']),
                ));
                $total['migrated'] += $counts['migrated'];
                $total['skipped'] += $counts['skipped'];
                $total['errors'] += count($counts['errors']);

                foreach ($counts['errors'] as $err) {
                    $this->warn("    ! {$source} #{$err['id']}: {$err['error']}");
                }
            }
            $total['companies']++;
        }

        if ($dryRun) {
            \DB::rollBack();
            $this->warn('Dry run rolled back.');
        }

        $this->newLine();
        $this->info("Done. {$total['companies']} companies, {$total['migrated']} migrated, {$total['skipped']} skipped, {$total['errors']} errors.");

        return $total['errors'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
