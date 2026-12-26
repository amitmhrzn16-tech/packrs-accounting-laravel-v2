<?php

namespace App\Services\Dms\Invoices;

use App\Models\DmsSyncConfig;
use App\Services\Dms\ScrapingDmsClient;
use Carbon\CarbonImmutable;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use RuntimeException;

/**
 * Reads the DMS panel's "All Invoice" page. Reads only: it asks for the list
 * and for an invoice's own PDF, and never touches Paid, Generate or Delete.
 *
 * Cancelled and return invoices have a page of their own, numbered from the
 * same range, so one number there belongs to another vendor. `CANCELLED`
 * is that page's table, for `GenerateForm`, and the two are never mixed.
 */
class InvoiceReader
{
    private const PATH = '/dmsadmin/invoice';

    /** Far more than a fortnight of invoices. A full page means some are missing. */
    private const LIMIT = 5000;

    private const COLUMNS = ['proforma invoice id' => 'number'] + self::REST;

    private const REST = [
        'total package' => 'parcels',
        'date of issue' => 'issued_on',
        'vendor name' => 'vendor_name',
        'package charge' => 'cod',
        'pick up charge' => 'pickup_charge',
        'rider charge' => 'inside_charge',
        'courier charge' => 'outside_charge',
        'proforma invoice status' => 'paid_in_dms',
    ];

    /** The same table on the page for cancelled and return invoices, where the number has another heading. */
    public const CANCELLED = ['p. id' => 'number'] + self::REST;

    public function __construct(private readonly ScrapingDmsClient $panel) {}

    /**
     * Every invoice issued from one day to another.
     *
     * @return list<array{number: string, vendor_name: string, issued_on: string, parcels: int, cod: float, pickup_charge: float, inside_charge: float, outside_charge: float, paid_in_dms: bool}>
     */
    public function between(DmsSyncConfig $config, string $from, string $to): array
    {
        $page = $this->page($this->panel->openSession($config), $config, [
            'from_invoice_date' => $from, 'to_invoice_date' => $to, 'action' => 'search', 'limit' => self::LIMIT,
        ]);

        return $this->parse($page)['invoices'];
    }

    /**
     * A long stretch, three weeks to a page and all in one sign-in.
     *
     * @return list<array<string, mixed>>
     */
    public function inParts(DmsSyncConfig $config, string $from, string $to): array
    {
        $session = $this->panel->openSession($config);
        $found = [];
        for ($day = CarbonImmutable::parse($from), $end = CarbonImmutable::parse($to); $day->lte($end); $day = $day->addDays(21)) {
            $page = $this->page($session, $config, [
                'from_invoice_date' => $day->toDateString(), 'to_invoice_date' => $day->addDays(20)->min($end)->toDateString(),
                'action' => 'search', 'limit' => self::LIMIT,
            ]);
            array_push($found, ...$this->parse($page)['invoices']);
        }

        return $found;
    }

    /**
     * Some invoices by their numbers. One the DMS doesn't have is left out.
     *
     * @param  list<string>  $numbers
     * @return array<string, array<string, mixed>>
     */
    public function find(DmsSyncConfig $config, array $numbers): array
    {
        $session = $this->panel->openSession($config);
        $found = [];
        foreach ($numbers as $number) {
            $page = $this->page($session, $config, ['invoice_id' => $number, 'action' => 'search', 'limit' => 20]);
            foreach ($this->parse($page)['invoices'] as $invoice) {
                if ($invoice['number'] === $number) {
                    $found[$number] = $invoice;
                }
            }
        }

        return $found;
    }

    /** One invoice as the DMS prints it. The link has a part that changes, so it is looked up each time. */
    public function pdf(DmsSyncConfig $config, string $number): string
    {
        $session = $this->panel->openSession($config);
        $page = $this->page($session, $config, ['invoice_id' => $number, 'action' => 'search', 'limit' => 20]);
        $link = $this->parse($page)['links'][$number] ?? null;

        if ($link === null) {
            throw new InvoiceNotFound("The DMS has no invoice {$number}.");
        }

        $res = $session->get($this->base($config).$link);
        $this->answered($res);
        if (! str_starts_with($res->body(), '%PDF')) {
            throw new RuntimeException('The DMS did not send that invoice as a PDF.');
        }

        return $res->body();
    }

    /** @param  array<string, string|int>  $query */
    private function page(PendingRequest $session, DmsSyncConfig $config, array $query): string
    {
        $res = $session->get($this->base($config).self::PATH, $query);
        $this->answered($res);

        return $res->body();
    }

    private function answered(Response $res): void
    {
        if (! $res->successful()) {
            throw new RuntimeException("The DMS invoice page answered with HTTP {$res->status()}.");
        }
        if (str_contains(substr($res->body(), 0, 200_000), 'name="password"')) {
            throw new RuntimeException('The DMS asked us to sign in again instead of showing its invoices.');
        }
    }

    private function base(DmsSyncConfig $config): string
    {
        return rtrim((string) $config->dms_base_url, '/');
    }

    /**
     * The invoice table, by its headings and never by position, and held
     * against the panel's own total line. An invoice read wrongly would become
     * a wrong payment, so anything that does not add up stops the reading.
     *
     * @param  array<string, string>  $columns
     * @return array{invoices: list<array<string, mixed>>, links: array<string, string>}
     */
    public function parse(string $html, array $columns = self::COLUMNS): array
    {
        $before = libxml_use_internal_errors(true);
        $doc = new DOMDocument;
        $doc->loadHTML('<?xml encoding="utf-8" ?>'.$html);
        libxml_clear_errors();
        libxml_use_internal_errors($before);
        $xpath = new DOMXPath($doc);

        [$table, $cols] = $this->table($xpath, $columns);
        $invoices = $links = [];
        $total = null;

        // The panel writes its total line with heading cells, not ordinary ones.
        foreach ($xpath->query('.//tr[td or th]', $table) as $tr) {
            $cells = [];
            foreach ($xpath->query('./td | ./th', $tr) as $td) {
                $cells[] = $this->text($td->textContent);
            }

            if (preg_match('/No\. of Invoices:\s*([\d,]+)/i', implode(' ', $cells), $m)) {
                $total = (int) str_replace(',', '', $m[1]);

                continue;
            }

            $get = fn (string $field): string => $cells[$cols[$field]] ?? '';
            if (count($cells) < count($columns) || ! ctype_digit($get('number'))) {
                continue;
            }

            $number = $get('number');
            $invoices[] = [
                'number' => $number,
                'vendor_name' => $get('vendor_name'),
                'issued_on' => $this->day($get('issued_on'), $number),
                'parcels' => (int) $this->amount($get('parcels'), $number),
                'cod' => $this->amount($get('cod'), $number),
                'pickup_charge' => $this->amount($get('pickup_charge'), $number),
                'inside_charge' => $this->amount($get('inside_charge'), $number),
                'outside_charge' => $this->amount($get('outside_charge'), $number),
                'paid_in_dms' => strcasecmp($get('paid_in_dms'), 'Paid') === 0,
            ];

            foreach ($xpath->query('.//a[@href]', $tr) as $a) {
                $path = parse_url($a->getAttribute('href'), PHP_URL_PATH) ?: '';
                if (preg_match('#^/dmsadmin/invoice/download/[^/]+$#', $path)) {
                    $links[$number] = $path;
                }
            }
        }

        if ($total !== null && $total !== count($invoices)) {
            throw new RuntimeException("The DMS says it has {$total} invoices for these days, and ".count($invoices).' could be read. Nothing was changed.');
        }
        if ($total === null && $invoices !== []) {
            throw new RuntimeException('The DMS invoice page came without its total line, so some may be missing. Nothing was changed.');
        }
        if (count($invoices) >= self::LIMIT) {
            throw new RuntimeException('The DMS has more invoices for these days than one page holds. Nothing was changed.');
        }

        return ['invoices' => $invoices, 'links' => $links];
    }

    /**
     * @param  array<string, string>  $columns
     * @return array{DOMElement, array<string, int>}
     */
    private function table(DOMXPath $xpath, array $columns): array
    {
        foreach ($xpath->query('//table') as $table) {
            $cols = [];
            foreach ($xpath->query('(.//tr[th])[1]/th', $table) as $i => $th) {
                $field = $columns[strtolower($this->text($th->textContent))] ?? null;
                if ($field !== null) {
                    $cols[$field] = $i;
                }
            }
            if ($table instanceof DOMElement && count($cols) === count($columns)) {
                return [$table, $cols];
            }
        }

        throw new RuntimeException('The DMS answered without its invoice table, so the page may have changed. Nothing was changed.');
    }

    private function text(string $value): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $value));
    }

    private function amount(string $value, string $number): float
    {
        $clean = str_replace([',', ' '], '', $value);
        if ($clean !== '' && ! is_numeric($clean)) {
            throw new RuntimeException("An amount on DMS invoice {$number} could not be read. Nothing was changed.");
        }

        return round((float) $clean, 2);
    }

    private function day(string $value, string $number): string
    {
        try {
            return CarbonImmutable::createFromFormat('!Y-m-d', str_replace('/', '-', $value))->toDateString();
        } catch (\Throwable) {
            throw new RuntimeException("The date on DMS invoice {$number} could not be read. Nothing was changed.");
        }
    }
}
