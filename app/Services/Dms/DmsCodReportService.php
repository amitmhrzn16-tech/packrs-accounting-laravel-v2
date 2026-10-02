<?php

namespace App\Services\Dms;

use App\Models\DmsCodReportRow as StoredRow;
use App\Models\DmsSyncConfig;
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
     * @return array{ok: bool, fetched: int, stored: int, rows_seen: int, error: ?string, headers: array<int, string>}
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
                'headers' => [],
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
                'headers' => [],
                'error' => $message,
            ];
        }

        $range = "{$fromDate}..{$toDate}";
        $now = now();
        $stored = 0;

        DB::transaction(function () use ($result, $config, $vendorRef, $range, $now, &$stored) {
            foreach ($result['rows'] as $row) {
                StoredRow::updateOrCreate(
                    [
                        'company_id' => $config->company_id,
                        'package_no' => $row->packageNo,
                    ],
                    [
                        'vendor_ref' => $vendorRef,
                        'vendor_name' => $row->vendorName,
                        'branch' => $row->branch,
                        'customer' => $row->customer,
                        'date' => $row->date,
                        'status' => $row->status,
                        'cod_amount' => $row->codAmount,
                        'charge' => $row->charge,
                        // The report's own net where it states one, ours only
                        // where it does not. Its figure is the authority.
                        'net_amount' => $row->net(),
                        'raw' => $row->raw,
                        'fetched_range' => $range,
                        'fetched_at' => $now,
                    ],
                );
                $stored++;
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
            'rows_seen' => $result['rowsSeen'],
            'headers' => array_values(array_filter($result['headers'])),
            'error' => null,
        ];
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
