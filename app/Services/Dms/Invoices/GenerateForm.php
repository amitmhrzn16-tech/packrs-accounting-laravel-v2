<?php

namespace App\Services\Dms\Invoices;

use App\Models\DmsSyncConfig;
use App\Services\Dms\ScrapingDmsClient;
use App\Services\Dms\StatusReport\StatusReportParser;
use App\Services\Dms\VendorName;
use DateTimeZone;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Http\Client\PendingRequest;
use RuntimeException;

/**
 * The DMS's "Generate Invoice" page for one vendor: its Verified parcels, and
 * the one button there.
 *
 * send() posts once and never again. An answer that got lost may still have
 * made the invoice, so the caller looks at the invoice list before anybody is
 * told to press again. The page beside it, for cancelled and return invoices,
 * is not touched.
 */
class GenerateForm
{
    private const PATH = '/dmsadmin/invoice/generate-invoice';

    private const SEND = '/dmsadmin/invoice/insertInvoicePackages';

    /** The panel's list of all parcels, and its number for Verified. */
    private const PARCELS = '/dmsadmin/package';

    private const VERIFIED = '9';

    private const CANCELLED = '/dmsadmin/invoice/cancelled-invoice';

    /** More than any vendor has. A full page is said to be one. */
    private const LIMIT = 500;

    private const COLUMNS = [
        'p. id' => 'number',
        'vendor name' => 'vendor',
        'customer name' => 'customer',
        'customer address' => 'address',
        'p. amount' => 'cod',
        'pick up charge' => 'pickup',
        'delivery charge' => 'delivery',
        'status' => 'status',
    ];

    private ?PendingRequest $session = null;

    private string $base = '';

    /** The page before a vendor is picked, for its list of vendors. */
    private ?DOMXPath $blank = null;

    private string $token = '';

    private string $cancelled = '';

    public function __construct(private readonly ScrapingDmsClient $panel) {}

    public function open(DmsSyncConfig $config): self
    {
        $this->base = rtrim((string) $config->dms_base_url, '/');
        $this->session = $this->panel->openSession($config);
        $this->blank = null;

        return $this;
    }

    /**
     * One vendor's parcels that can be invoiced now, or those of some dates,
     * as the page's own From and To filter them.
     *
     * @return array{vendor: string, parcels: list<array{number: string, customer: string, address: string, cod: float, pickup: float, delivery: float}>, more: bool}
     */
    public function parcels(string $vendor, ?string $from = null, ?string $to = null): array
    {
        $this->blank ??= $this->page([]);
        [$id, $name] = $this->vendor($this->blank, $vendor);
        $page = $this->page([
            'package_type' => '', 'vendor' => $id, 'from_date' => $from ?? '', 'to_date' => $to ?? '', 'action' => 'search', 'limit' => self::LIMIT,
        ]);
        $this->token = $this->hidden($page, '//input[@name="csrf_test_name"]');
        $this->cancelled = $this->hidden($page, '//input[@name="cancelled"]', required: false);

        $rows = $this->rows($page);
        $parcels = [];
        foreach ($rows as $row) {
            // The panel's filters fall open now and then. Another shop's parcel must never be on this invoice.
            if (! VendorName::same($row['vendor'], $name)) {
                throw new RuntimeException('The DMS showed parcels of another vendor as well. Nothing was changed.');
            }
            if (strcasecmp($row['status'], 'Verified') === 0) {
                $parcels[] = array_diff_key($row, ['vendor' => 1, 'status' => 1]);
            }
        }

        return ['vendor' => $name, 'parcels' => $parcels, 'more' => count($rows) >= self::LIMIT];
    }

    /**
     * The day each of a vendor's Verified parcels was created. The page above
     * has no date on it, so they come from the DMS's own parcel list, which is
     * slower. A parcel it leaves out simply has no date.
     *
     * @return array<string, string> parcel number => day
     */
    public function createdDates(string $vendor, string $from, string $to): array
    {
        $this->blank ??= $this->page([]);
        [$id, $name] = $this->vendor($this->blank, $vendor);
        $res = $this->session()->timeout(120)->get($this->base.self::PARCELS, [
            // Without dates of its own the list shows only the last month.
            'action' => 'search', 'match_with' => 'created', 'from_date' => $from, 'to_date' => $to,
            'vendor' => $id, 'package_status' => [self::VERIFIED], 'limit' => self::LIMIT, 'page' => 1,
        ]);
        $rows = $res->successful() ? (new StatusReportParser(new DateTimeZone('Asia/Kathmandu')))->packages($res->body()) : null;
        if ($rows === null) {
            throw new RuntimeException('The DMS did not show when these parcels were created.');
        }

        $dates = [];
        foreach ($rows as $row) {
            if ($row->createdAt !== null && VendorName::same($row->vendor, $name)) {
                $dates[$row->tracking] = $row->createdAt->format('Y-m-d');
            }
        }

        return $dates;
    }

    /**
     * The vendor's cancelled and return invoices the DMS calls Unpaid. Their
     * COD never came in, so only their charges mean anything here.
     *
     * @return list<array<string, mixed>>
     */
    public function unpaidCancelled(string $vendor): array
    {
        $this->blank ??= $this->page([]);
        [$id, $name] = $this->vendor($this->blank, $vendor);
        $res = $this->session()->get($this->base.self::CANCELLED, ['vendor' => $id, 'status' => 'Unpaid', 'action' => 'search', 'limit' => 5000]);
        if (! $res->successful()) {
            throw new RuntimeException("The DMS page for cancelled invoices answered with HTTP {$res->status()}.");
        }

        // Its filters are not trusted: another shop's charge must never be taken off this one.
        return array_values(array_filter(app(InvoiceReader::class)->parse($res->body(), InvoiceReader::CANCELLED)['invoices'],
            fn (array $i) => ! $i['paid_in_dms'] && VendorName::same($i['vendor_name'], $name)));
    }

    /**
     * Press Generate for these parcels, once. What the DMS answers is not
     * taken as proof either way.
     *
     * @param  list<string>  $numbers
     */
    public function send(array $numbers): void
    {
        if ($this->token === '' || $numbers === []) {
            throw new RuntimeException('The DMS page has to be read before anything is sent.');
        }
        $fields = ['csrf_test_name' => $this->token, 'invoice_package_numbers' => $numbers, 'cancelled' => $this->cancelled];
        // One page, one sending.
        $this->token = '';
        $this->session()->asForm()->timeout(120)
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])->post($this->base.self::SEND, $fields);
    }

    private function session(): PendingRequest
    {
        return $this->session ?? throw new RuntimeException('The DMS is not open.');
    }

    /** @param  array<string, string|int>  $query */
    private function page(array $query): DOMXPath
    {
        $res = $this->session()->get($this->base.self::PATH, $query);
        if (! $res->successful()) {
            throw new RuntimeException("The DMS invoice page answered with HTTP {$res->status()}.");
        }
        if (str_contains(substr($res->body(), 0, 200_000), 'name="password"')) {
            throw new RuntimeException('The DMS asked us to sign in again instead of showing the parcels.');
        }
        $before = libxml_use_internal_errors(true);
        $doc = new DOMDocument;
        $doc->loadHTML('<?xml encoding="utf-8" ?>'.$res->body());
        libxml_clear_errors();
        libxml_use_internal_errors($before);

        return new DOMXPath($doc);
    }

    /** @return array{string, string} the panel's id for a vendor, and its name there */
    private function vendor(DOMXPath $page, string $vendor): array
    {
        $exact = $same = [];
        foreach ($page->query('//select[@name="vendor"]/option') as $option) {
            $label = $this->text($option->textContent);
            $id = $option instanceof DOMElement ? trim($option->getAttribute('value')) : '';
            if ($id === '') {
                continue;
            }
            if (mb_strtolower($label) === mb_strtolower($this->text($vendor))) {
                $exact[$id] = $label;
            } elseif (VendorName::same($label, $vendor)) {
                $same[$id] = $label;
            }
        }
        $found = $exact ?: $same;
        if (count($found) !== 1) {
            throw new RuntimeException($found === [] ? 'The DMS has no vendor by that name.' : 'The DMS has two vendors by that name, so make this invoice there.');
        }

        return [(string) array_key_first($found), reset($found)];
    }

    /** @return list<array<string, mixed>> */
    private function rows(DOMXPath $page): array
    {
        $boxes = $page->query('//input[@name="invoice_package_numbers[]"][string-length(@value) > 0]');
        if ($boxes->length === 0) {
            return [];
        }
        [$table, $cols] = $this->table($page);

        $rows = [];
        foreach ($page->query('.//tr[td][.//input[@name="invoice_package_numbers[]"]]', $table) as $tr) {
            $cells = [];
            foreach ($page->query('./td', $tr) as $td) {
                $cells[] = $this->text($td->textContent);
            }
            $number = trim($page->query('.//input[@name="invoice_package_numbers[]"]', $tr)->item(0)->getAttribute('value'));
            $get = fn (string $field): string => $cells[$cols[$field]] ?? '';
            // The box and the row have to name the same parcel, or a column has moved.
            if (! preg_match('/^[A-Za-z0-9]{4,20}$/', $number) || strcasecmp($get('number'), $number) !== 0) {
                throw new RuntimeException('The DMS parcel list could not be read, so the page may have changed. Nothing was changed.');
            }
            $rows[$number] = [
                'number' => $number, 'vendor' => $get('vendor'), 'customer' => $get('customer'), 'address' => $get('address'),
                'cod' => $this->amount($get('cod')), 'pickup' => $this->amount($get('pickup')), 'delivery' => $this->amount($get('delivery')),
                'status' => $get('status'),
            ];
        }
        if (count($rows) !== $boxes->length) {
            throw new RuntimeException('Some parcels on the DMS page could not be read. Nothing was changed.');
        }

        return array_values($rows);
    }

    /** @return array{DOMElement, array<string, int>} */
    private function table(DOMXPath $page): array
    {
        foreach ($page->query('//table[.//input[@name="invoice_package_numbers[]"]]') as $table) {
            $cols = [];
            foreach ($page->query('(.//tr[th])[1]/th', $table) as $i => $th) {
                $field = self::COLUMNS[strtolower($this->text($th->textContent))] ?? null;
                if ($field !== null) {
                    $cols[$field] = $i;
                }
            }
            if ($table instanceof DOMElement && count($cols) === count(self::COLUMNS)) {
                return [$table, $cols];
            }
        }

        throw new RuntimeException('The DMS answered without its parcel list, so the page may have changed. Nothing was changed.');
    }

    private function hidden(DOMXPath $page, string $query, bool $required = true): string
    {
        $input = $page->query($query)->item(0);
        $value = $input instanceof DOMElement ? $input->getAttribute('value') : '';
        if ($required && $value === '') {
            throw new RuntimeException('The DMS page came without its token, so the page may have changed. Nothing was changed.');
        }

        return $value;
    }

    private function text(string $value): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $value));
    }

    private function amount(string $value): float
    {
        $clean = str_replace([',', ' ', 'Rs.', 'Rs'], '', $value);
        if ($clean !== '' && $clean !== '-' && ! is_numeric($clean)) {
            throw new RuntimeException('An amount on the DMS parcel list could not be read. Nothing was changed.');
        }

        return round((float) $clean, 2);
    }
}
