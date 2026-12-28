<?php

namespace App\Services\Dms;

use App\Models\DmsCodReportVendor;
use App\Models\DmsSyncConfig;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Fetches the DMS panel's COD report and keeps it.
 *
 * Kept, rather than fetched per view, for two reasons. The panel is scraped —
 * each read is a login and a handful of paged requests — so a screen that
 * fetched live would be slow and would hammer somebody else's admin panel. And
 * the report is evidence of what the panel said on a date; once a figure moves,
 * having yesterday's answer is how a disagreement gets noticed at all.
 */
class DmsCodReportService
{
    public function __construct(private readonly DmsVendorClient $client) {}

    /**
     * Pull a date range and upsert it.
     *
     * @return array{ok: bool, fetched: int, stored: int, rows_seen: int, error: ?string}
     */
    public function refresh(
        DmsSyncConfig $config,
        string $fromDate,
        string $toDate,
        ?string $vendorRef = null,
    ): array {
        if (! $this->client instanceof ScrapingDmsClient) {
            return [
                'ok' => false,
                'fetched' => 0,
                'stored' => 0,
                'rows_seen' => 0,
                'error' => 'The COD report is a page on the DMS admin panel, so it needs the '
                    .'scraping driver. This connection is configured for a JSON API.',
            ];
        }

        try {
            $result = $this->client->fetchCodReport($config, $fromDate, $toDate, $vendorRef);
        } catch (\Throwable $e) {
            /*
             | Recorded where the screen can read it, not only in a log file.
             |
             | This is the mistake the NCM COD sync made for weeks: every way it
             | could fail was caught a layer above and written to storage/logs,
             | so from the screen a refused login, a blocked IP and a genuinely
             | empty report were one indistinguishable blank. The messages were
             | always good; they were being thrown away.
             |
             | Throwable, not RuntimeException. Catching the one type the client
             | throws deliberately left every other way this can fail — a
             | connection timing out, TLS being refused, a parse hitting
             | something unexpected — to escape as a 500 with no reason stored
             | and nothing on the screen. Which is the exact failure this block
             | exists to prevent, reintroduced by being too specific about it.
             |
             | An unexpected type is named, because "what kind of failure" is
             | the thing a message alone does not say: a ConnectionException
             | means the server could not reach the panel at all, and that is a
             | different problem from the panel answering with something we
             | could not read.
             */
            $message = $e instanceof RuntimeException
                ? $e->getMessage()
                : class_basename($e).': '.$e->getMessage();

            $config->forceFill([
                'cod_report_last_error' => $message,
                'cod_report_last_attempted_at' => now(),
            ])->save();

            Log::warning('DMS COD report fetch failed', [
                'company_id' => $config->company_id,
                'range' => "{$fromDate}..{$toDate}",
                'exception' => $e::class,
                'error' => $e->getMessage(),
            ]);

            return [
                'ok' => false,
                'fetched' => 0,
                'stored' => 0,
                'rows_seen' => 0,
                'error' => $message,
            ];
        }

        $now = now();
        $stored = 0;
        $kept = [];

        DB::transaction(function () use ($result, $config, $fromDate, $toDate, $now, &$stored, &$kept) {
            foreach ($result['rows'] as $line) {
                $name = trim(VendorName::plain((string) $line['vendor_name']));
                // Case and spacing only. The loose key used for matching a typed
                // name also folds repeated letters and digits, which would make
                // "Shop 1" and "Shop 11" one vendor here.
                $key = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $name)));

                $values = [
                    'vendor_name' => $name,
                    'last_package_created_date' => $this->date($line['last_package_created_date'] ?? null),
                    'raw' => $line,
                    'fetched_at' => $now,
                ];
                foreach (DmsCodReportVendor::countColumns() as $column) {
                    $values[$column] = $this->number($line[$column] ?? null, true);
                }
                foreach (DmsCodReportVendor::amountColumns() as $column) {
                    $values[$column] = $this->number($line[$column] ?? null, false);
                }

                // Looked up by day, not by the raw string: a date column is
                // stored with a time on some databases, and an exact match on
                // "2026-12-01" would miss it and write the line twice.
                $existing = DmsCodReportVendor::where('company_id', $config->company_id)
                    ->whereDateOn('from_date', $fromDate)
                    ->whereDateOn('to_date', $toDate)
                    ->where('vendor_key', $key)
                    ->first();

                ($existing ?? new DmsCodReportVendor([
                    'company_id' => $config->company_id,
                    'from_date' => $fromDate,
                    'to_date' => $toDate,
                    'vendor_key' => $key,
                ]))->fill($values)->save();
                $kept[] = $key;
                $stored++;
            }

            // A whole-report pull is the panel's word on the range: a vendor it
            // no longer lists for these dates is dropped from them. A pull for
            // one vendor says nothing about the others.
            if ($result['vendor'] === null) {
                DmsCodReportVendor::where('company_id', $config->company_id)
                    ->whereDateOn('from_date', $fromDate)
                    ->whereDateOn('to_date', $toDate)
                    ->when($kept !== [], fn ($q) => $q->whereNotIn('vendor_key', $kept))
                    ->delete();
            }
        });

        $config->forceFill([
            'cod_report_last_error' => null,
            'cod_report_last_attempted_at' => $now,
        ])->save();

        return [
            'ok' => true,
            'fetched' => count($result['rows']),
            'stored' => $stored,
            'rows_seen' => $result['total_rows'],
            'vendor' => $result['vendor'],
            'error' => null,
        ];
    }

    private function number(mixed $value, bool $whole): int|float|null
    {
        if ($value === null || $value === '') {
            return null;
        }

        $clean = str_replace([',', ' '], '', (string) $value);
        if (! is_numeric($clean)) {
            return null;
        }

        return $whole ? (int) round((float) $clean) : round((float) $clean, 2);
    }

    private function date(mixed $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '' || $value === '-') {
            return null;
        }

        try {
            return CarbonImmutable::parse(str_replace('/', '-', $value))->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * What the report's header row actually says.
     *
     * @return array<string, mixed>
     */
    public function probe(
        DmsSyncConfig $config,
        string $fromDate,
        string $toDate,
        ?string $vendorRef = null,
    ): array {
        if (! $this->client instanceof ScrapingDmsClient) {
            throw new RuntimeException('The COD report needs the scraping driver.');
        }

        return $this->client->probeCodReport($config, $fromDate, $toDate, $vendorRef);
    }
}
