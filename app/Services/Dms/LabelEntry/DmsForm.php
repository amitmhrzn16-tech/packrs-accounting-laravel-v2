<?php

namespace App\Services\Dms\LabelEntry;

use App\Models\DmsSyncConfig;
use App\Services\Dms\ScrapingDmsClient;
use App\Services\Dms\StatusReport\StatusReportPackage;
use App\Services\Dms\StatusReport\StatusReportParser;
use App\Services\Dms\VendorName;
use DateTimeImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Sleep;
use RuntimeException;

/**
 * The DMS's "Add Package" form, and the parcel list beside it.
 *
 * The only place in this app that writes a parcel into the DMS. It signs in
 * with its own session and asks one thing at a time: the panel answers one
 * request per session, and several at once have taken it down before.
 *
 * add() never tries twice. A request that got no answer may have been saved,
 * so the caller looks at the list before anything is sent again.
 */
class DmsForm
{
    private const PATH = '/dmsadmin/package';

    private const NEPAL = '153';

    private const INSIDE_VALLEY = '1';

    private const OUTSIDE_VALLEY = '2';

    /** "Receive": the parcel is with the office. */
    private const RECEIVE = '4';

    /** Without these the form is not the one this was written for. */
    private const NEEDED = [
        'branch', 'package_type', 'from_location', 'to_location', 'delivery_type', 'vendor', 'customer_first_name',
        'customer_primary_phone', 'customer_second_phone', 'customer_address1', 'customer_remarks', 'country',
        'is_paid', 'package_amount', 'package_weight', 'package_status', 'instant_package',
    ];

    private const PAUSE_MS = 400;

    private const PAGE_SIZE = 100;

    private ?PendingRequest $session = null;

    private string $base = '';

    /** How long one answer may take, and how often it is asked for. */
    private int $timeout = 180;

    private int $tries = 2;

    /** @var array<string, array<string, float>> town id => delivery type => rate */
    private array $rates = [];

    public function __construct(private readonly ScrapingDmsClient $panel) {}

    public function open(DmsSyncConfig $config): void
    {
        $this->base = rtrim((string) $config->dms_base_url, '/');
        $this->session = $this->panel->openSession($config);
        $this->rates = [];
    }

    /** Somebody waits at a screen: say soon that the DMS doesn't answer, and don't ask it twice. */
    public function hurry(int $seconds): self
    {
        [$this->timeout, $this->tries] = [$seconds, 1];

        return $this;
    }

    /**
     * What the form offers to choose from.
     *
     * @return array{vendors: array<string, string>, branches: array<string, string>, from: array<string, string>, towns: array<string, string>}
     */
    public function lists(): array
    {
        $form = $this->form();

        return [
            'vendors' => array_map(VendorName::withoutBranch(...), $this->options($form, 'vendor')),
            'branches' => $this->options($form, 'branch'),
            'from' => $this->options($form, 'from_location'),
            'towns' => $this->options($form, 'to_location'),
        ];
    }

    /** @return StatusReportPackage[] one client's parcels made between two days */
    public function parcelsOf(string $vendorId, DateTimeImmutable $from, DateTimeImmutable $to, int $pages = 10): array
    {
        return $this->search(['vendor' => $vendorId], $from, $to, $pages);
    }

    /** @return StatusReportPackage[] one page of a client's parcels made between two days, the newest first. Past the end the DMS gives the last page again. */
    public function somePage(string $vendorId, DateTimeImmutable $from, DateTimeImmutable $to, int $page, int $size): array
    {
        return $this->search(['vendor' => $vendorId], $from, $to, $page, $page, $size);
    }

    /** The parcel with this number, or null when the DMS has none. */
    public function withNumber(string $number): ?StatusReportPackage
    {
        foreach ($this->search(['package_id' => $number], null, null, 1) as $parcel) {
            if (strcasecmp($parcel->tracking, $number) === 0) {
                return $parcel;
            }
        }

        return null;
    }

    /** @return StatusReportPackage[] everybody's parcels made between two days */
    public function parcels(DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $most = 60;
        $found = $this->search([], $from, $to, $most);
        // Half a list would call the rest missing.
        if (count($found) >= $most * self::PAGE_SIZE) {
            throw new RuntimeException('The DMS has more parcels in these days than this can read.');
        }
        if ($found !== [] && array_filter($found, fn ($p) => $p->vendor !== '') === []) {
            throw new RuntimeException('The DMS list no longer says whose parcels they are, so the page may have changed.');
        }

        return $found;
    }

    /** @return StatusReportPackage[] every parcel with this phone, made on any day */
    public function withPhone(string $phone): array
    {
        return $this->search(['customer_phone' => $phone], null, null, 1);
    }

    /** @return StatusReportPackage[] */
    private function search(array $also, ?DateTimeImmutable $from, ?DateTimeImmutable $to, int $pages, int $first = 1, int $size = self::PAGE_SIZE): array
    {
        $parser = new StatusReportParser($from?->getTimezone() ?: new \DateTimeZone('Asia/Kathmandu'));
        $found = [];

        for ($page = $first; $page <= $pages; $page++) {
            $res = $this->ask(fn (PendingRequest $s) => $s->get($this->base.self::PATH, [
                'action' => 'search', ...$also,
                ...($from !== null && $to !== null ? ['from_date' => $from->format('Y-m-d'), 'to_date' => $to->format('Y-m-d')] : []),
                'limit' => $size, 'page' => $page,
            ]));
            $rows = $parser->packages($res->body())
                ?? throw new RuntimeException('The DMS answered without its packages table, so the page may have changed.');

            $before = count($found);
            foreach ($rows as $row) {
                $found[$row->tracking] = $row;
            }
            // Past the end the panel shows the last page again.
            if (count($rows) < $size || count($found) === $before) {
                break;
            }
        }

        return array_values($found);
    }

    /**
     * How a parcel outside the valley was entered: its town and delivery type. The DMS has some with no town, and it is empty then.
     *
     * @return array{town_id: string, town: string, delivery_type: string}|null
     */
    public function howItGoes(StatusReportPackage $parcel): ?array
    {
        if (! preg_match('#/dmsadmin/package/view/(\d+)$#', $parcel->url, $m)) {
            return null;
        }
        $xpath = $this->load($this->ask(fn (PendingRequest $s) => $s->get($this->base.self::PATH.'/edit/'.$m[1]))->body());
        $town = $xpath->query('//select[@name="to_location"]/option[@selected]')->item(0);
        $type = $xpath->query('//select[@name="delivery_type"]')->item(0);

        return $type instanceof \DOMElement
            ? ['town_id' => $town instanceof \DOMElement ? $town->getAttribute('value') : '', 'town' => trim($town->textContent ?? ''), 'delivery_type' => $type->getAttribute('data-default')]
            : null;
    }

    /** A parcel's own page, with its log. */
    public function pageOf(StatusReportPackage $parcel): string
    {
        if (! preg_match('#/dmsadmin/package/view/(\d+)$#', $parcel->url, $m)) {
            throw new RuntimeException('This parcel has no page in the DMS.');
        }

        return $this->ask(fn (PendingRequest $s) => $s->get($this->base.self::PATH.'/view/'.$m[1]))->body();
    }

    /** Whether the DMS sends this way to this town at all. "Normal branch" goes to a few. */
    public function goes(string $fromId, string $townId, string $deliveryType): bool
    {
        return isset($this->ratesTo($fromId, $townId)[$deliveryType]);
    }

    /**
     * Fill in the form and send it, once.
     *
     * @throws NotSaved when the DMS said no, so nothing was saved
     * @throws RuntimeException when it can't be known whether it was
     */
    public function add(NewParcel $parcel): void
    {
        // Fetched afresh each time: the form's token is good for one sending.
        $form = $this->form();
        foreach (['vendor' => $parcel->vendorId, 'branch' => $parcel->branchId] as $name => $value) {
            if (! isset($this->options($form, $name)[$value])) {
                throw new NotSaved("The DMS form no longer offers that {$name}.");
            }
        }
        $outside = $parcel->townId !== null;
        if ($outside && ! isset($this->options($form, 'to_location')[$parcel->townId])) {
            throw new NotSaved('The DMS form no longer offers that town.');
        }

        $fields = [
            'csrf_test_name' => $this->token($form),
            'action' => 'add_package',
            'branch' => $parcel->branchId,
            'package_type' => $outside ? self::OUTSIDE_VALLEY : self::INSIDE_VALLEY,
            'from_location' => $outside ? $parcel->fromId : '',
            'to_location' => $outside ? $parcel->townId : '',
            'delivery_type' => $outside ? $parcel->deliveryType : '',
            'instant_package' => '0',
            'vendor' => $parcel->vendorId,
            'customer_first_name' => $parcel->name,
            'customer_primary_phone' => $parcel->phone,
            'customer_second_phone' => $parcel->secondPhone ?? '',
            'customer_address1' => $parcel->address,
            'country' => self::NEPAL,
            'customer_remarks' => $parcel->remarks,
            'package_amount' => (string) $parcel->amount,
            'package_weight' => '1',
            'package_status' => self::RECEIVE,
        ];
        if ($parcel->amount === 0) {
            $box = $form->query('//*[@name="is_paid"]')->item(0);
            $fields['is_paid'] = $box instanceof \DOMElement && $box->hasAttribute('value') ? $box->getAttribute('value') : 'on';
        }
        if ($outside) {
            $rate = $this->ratesTo($parcel->fromId, $parcel->townId)[$parcel->deliveryType]
                ?? throw new NotSaved('The DMS has no rate for that town and way of delivery.');
            $fields['rate'] = number_format($rate, 2, '.', '');
        }

        Sleep::for(self::PAUSE_MS)->milliseconds();
        try {
            $res = $this->session()->timeout(180)->asMultipart()->post($this->base.self::PATH.'/add',
                array_map(fn ($name, $value) => ['name' => $name, 'contents' => (string) $value], array_keys($fields), $fields));
        } catch (ConnectionException) {
            throw new RuntimeException('The DMS did not answer after the parcel was sent.');
        }

        $body = $res->body();
        if (str_contains($body, 'New Package added successfully')) {
            return;
        }
        // The form back again, with what it didn't like.
        if ($res->successful() && str_contains($body, 'name="customer_primary_phone"')) {
            throw new NotSaved('The DMS did not take it'.(($said = $this->alert($body)) !== '' ? ": {$said}" : '.'));
        }

        throw new RuntimeException('The DMS gave an answer that doesn\'t say whether the parcel was saved.');
    }

    /** @return array<string, float> */
    private function ratesTo(string $fromId, string $townId): array
    {
        return $this->rates[$fromId.'>'.$townId] ??= (function () use ($fromId, $townId) {
            $res = $this->ask(fn (PendingRequest $s) => $s->asForm()
                ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
                ->post($this->base.self::PATH.'/getDeliveryType', ['from' => $fromId, 'to' => $townId]));
            $types = json_decode($res->body(), true);
            if (! is_array($types)) {
                throw new RuntimeException('The DMS did not say how parcels go to that town.');
            }

            return array_map(fn ($type) => (float) ($type['rate'] ?? 0), $types);
        })();
    }

    private function form(): \DOMXPath
    {
        $xpath = $this->load($this->ask(fn (PendingRequest $s) => $s->get($this->base.self::PATH.'/add'))->body());
        $missing = array_filter(self::NEEDED, fn (string $name) => $xpath->query("//*[@name=\"{$name}\"]")->length === 0);
        if ($missing !== []) {
            throw new RuntimeException('The DMS form has changed ('.implode(', ', $missing).' not found). Nothing is entered until this is looked at.');
        }

        return $xpath;
    }

    /** @return array<string, string> value => what the form shows */
    private function options(\DOMXPath $form, string $select): array
    {
        $options = [];
        foreach ($form->query("//select[@name=\"{$select}\"]/option") as $option) {
            if ($option instanceof \DOMElement && ($value = trim($option->getAttribute('value'))) !== '') {
                $options[$value] = trim((string) preg_replace('/\s+/u', ' ', $option->textContent));
            }
        }

        return $options;
    }

    private function token(\DOMXPath $form): string
    {
        $input = $form->query('//form[.//*[@name="customer_primary_phone"]]//input[@name="csrf_test_name"]')->item(0);

        return $input instanceof \DOMElement ? $input->getAttribute('value') : '';
    }

    private function alert(string $html): string
    {
        $node = $this->load($html)->query('//*[contains(@class, "alert-danger") or contains(@class, "error")]')->item(0);

        return mb_substr(trim((string) preg_replace('/\s+/u', ' ', $node?->textContent ?? '')), 0, 200);
    }

    /** Something that changes nothing, so it may be asked a second time. */
    private function ask(callable $request): Response
    {
        $why = '';
        for ($try = 1; $try <= $this->tries; $try++) {
            Sleep::for($try === 1 ? self::PAUSE_MS : 5000)->milliseconds();
            try {
                /** @var Response $res */
                $res = $request($this->session()->timeout($this->timeout));
            } catch (ConnectionException) {
                $why = 'The DMS did not answer in time.';

                continue;
            }
            if ($res->successful() && ! $this->signedOut($res->body())) {
                return $res;
            }
            $why = $res->successful() ? 'The DMS signed us out.' : 'The DMS answered with HTTP '.$res->status().'.';
        }

        throw new RuntimeException($why);
    }

    /** A copy: what one request adds, a header or a body type, must not stay for the next. The cookies are shared. */
    private function session(): PendingRequest
    {
        return clone ($this->session ?? throw new RuntimeException('Not signed in to the DMS.'));
    }

    private function signedOut(string $body): bool
    {
        return str_contains($body, 'name="password"')
            && ! str_contains($body, 'packages-list') && ! str_contains($body, 'customer_primary_phone');
    }

    private function load(string $html): \DOMXPath
    {
        $doc = new \DOMDocument;
        $was = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8">'.($html === '' ? '<p></p>' : $html));
        libxml_clear_errors();
        libxml_use_internal_errors($was);

        return new \DOMXPath($doc);
    }
}
