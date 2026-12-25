<?php

namespace App\Services\Vendors\NewVendor;

use App\Models\DmsSyncConfig;
use App\Services\Dms\ScrapingDmsClient;
use App\Services\Dms\VendorName;
use App\Support\PhoneNormalizer;
use GuzzleHttp\Psr7\MultipartStream;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Sleep;
use RuntimeException;

/**
 * Vendors in the DMS. There, a vendor is a user with the role Vendor, made on
 * the "Add User" form, so making one also makes a sign-in.
 *
 * That form's first role is Admin. The role is therefore looked up by its name
 * each time, and without exactly one "Vendor" nothing is sent.
 */
final class DmsUsers implements Place
{
    private const LIST = '/dmsadmin/users';

    /** Without these it is not the form this was written for. */
    private const NEEDED = ['first_name', 'last_name', 'email', 'mobile_number', 'phone_country_code', 'street_address', 'country', 'province',
        'city', 'designation', 'user_role', 'branch', 'vendor_name', 'status', 'sms_status', 'can_receive_daily_report', 'action'];

    /** The panel answers one request per session, and slowly. */
    private const PAUSE_MS = 400;

    private const SECONDS = 180;

    private ?PendingRequest $session = null;

    /** @param bool $messages whether the DMS may send this vendor SMS and the daily report from the first day */
    public function __construct(
        private readonly ScrapingDmsClient $panel,
        private readonly ?DmsSyncConfig $config,
        private readonly bool $messages = false,
    ) {}

    public function withPhone(string $key): array
    {
        $rows = $this->rows(['mobile_number' => $key]);
        // Asked for one number and given others: the search did not work, so "not there" would be a guess.
        if (array_filter($rows, fn ($x) => $x['phone'] !== $key) !== []) {
            throw new NotReached('The DMS did not search by number, so it is not known whether the vendor is there.');
        }

        return $rows;
    }

    /** What can be chosen on the form, for the form in marketing. @return array{cities: list<string>, branches: list<string>} */
    public function choices(): array
    {
        $x = $this->form();
        $names = fn (string $select) => array_values(array_filter(array_map(fn ($o) => trim($o->textContent),
            array_filter(iterator_to_array($x->query("//select[@name=\"{$select}\"]/option")), fn ($o) => $o->getAttribute('value') !== ''))));

        return ['cities' => $names('city'), 'branches' => $names('branch')];
    }

    public function like(NewVendor $v): array
    {
        // By the first word, so "Test Threads" also finds "test thread Nepal".
        $rows = $this->rows(['vendor' => explode(' ', $v->shop)[0]]);
        $rows = array_filter($rows, fn ($x) => VendorName::distance($x['name'], $v->shop) <= BooksVendors::slips($v->shop));
        foreach ($this->rows(['email' => $v->email]) as $x) {
            if ($x['email'] === $v->email) {
                $rows[] = $x;
            }
        }

        return array_values(array_column($rows, null, 'ref'));
    }

    public function add(NewVendor $v): void
    {
        $x = $this->form();
        $fields = [
            'csrf_test_name' => $this->value($x, 'csrf_test_name'), 'action' => $this->value($x, 'action'),
            'first_name' => $v->firstName, 'middle_name' => '', 'last_name' => $v->lastName,
            'email' => $v->email, 'phone_country_code' => $this->value($x, 'phone_country_code'), 'mobile_number' => $v->key(), 'phone_number' => '',
            'street_address' => $v->address, 'postal_code' => '', 'vendor_name' => $v->shop,
            'country' => $this->pick($x, 'country', 'Nepal'), 'province' => $this->pick($x, 'province', 'Bagmati'),
            'city' => $this->pick($x, 'city', $v->city), 'branch' => $this->pick($x, 'branch', $v->branch),
            'designation' => $this->pick($x, 'designation', 'Vendor'), 'user_role' => $this->pick($x, 'user_role', 'Vendor'),
            'status' => $this->pick($x, 'status', 'Active'),
            'sms_status' => $this->pick($x, 'sms_status', $this->messages ? 'Active' : 'Inactive'),
            'can_receive_daily_report' => $this->pick($x, 'can_receive_daily_report', $this->messages ? 'Active' : 'Inactive'),
        ];
        $body = $this->asSentByABrowser($x, $fields);
        Sleep::for(self::PAUSE_MS)->milliseconds();
        try {
            // Named here in full: signing in left its own content type on the session, and the DMS then reads no field at all.
            $res = $this->session()->withBody($body, 'multipart/form-data; boundary='.$body->getBoundary())->post($this->base().self::LIST.'/add');
        } catch (ConnectionException) {
            throw new NoAnswer('The DMS did not answer after the vendor was sent.');
        }
        [$status, $body] = [$res->status(), $res->body()];
        // The form again, with what it did not like. Anything else is settled by looking at the list.
        if ($status === 200 && str_contains($body, 'name="first_name"')) {
            $said = trim((string) $this->load($body)->query('//*[contains(@class, "alert-danger") or contains(@class, "error")]')->item(0)?->textContent);
            if ($said !== '') {
                throw new SaidNo("The DMS did not take it: {$said}");
            }
        }
        if ($status >= 500) {
            throw new NoAnswer("The DMS answered with error {$status}.");
        }
    }

    /** The form has room for pictures. A browser sends those fields too, empty. */
    private function asSentByABrowser(\DOMXPath $x, array $fields): MultipartStream
    {
        $parts = array_map(fn ($name, $value) => ['name' => $name, 'contents' => (string) $value], array_keys($fields), $fields);
        foreach ($x->query('//form[.//*[@name="first_name"]]//input[@type="file"]/@name') as $file) {
            $name = addcslashes($file->nodeValue, '"\\');
            $parts[] = ['name' => $file->nodeValue, 'contents' => '', 'headers' => [
                'Content-Disposition' => "form-data; name=\"{$name}\"; filename=\"\"", 'Content-Type' => 'application/octet-stream']];
        }

        return new MultipartStream($parts);
    }

    private function form(): \DOMXPath
    {
        $x = $this->page(self::LIST.'/add');
        $missing = array_filter(self::NEEDED, fn ($n) => $x->query("//*[@name=\"{$n}\"]")->length === 0);
        if ($missing !== []) {
            throw new SaidNo('The DMS form has changed ('.implode(', ', $missing).' not found). Nothing was sent.');
        }

        return $x;
    }

    /** The one choice with this name, or nothing is sent. */
    private function pick(\DOMXPath $x, string $select, string $name): string
    {
        $hits = [];
        foreach ($x->query("//select[@name=\"{$select}\"]/option") as $o) {
            if (mb_strtolower(trim($o->textContent)) === mb_strtolower($name)) {
                $hits[] = $o->getAttribute('value');
            }
        }

        return count($hits) === 1 && $hits[0] !== '' ? $hits[0]
            : throw new SaidNo("The DMS form has no single \"{$name}\" to choose under {$select}. Nothing was sent.");
    }

    private function rows(array $by): array
    {
        $x = $this->page(self::LIST, ['action' => 'search', 'role' => '5', 'limit' => 100] + $by);
        $heads = array_map(fn ($h) => trim($h->textContent), iterator_to_array($x->query('//table//th')));
        $at = array_flip($heads);
        if (! isset($at['Vendor Name'], $at['Mobile Number'], $at['Email'], $at['User Role'])) {
            throw new NotReached('The DMS answered without its list of users.');
        }
        $rows = [];
        foreach ($x->query('//table/tbody/tr[td[2]]') as $tr) {
            $cells = array_map(fn ($c) => trim((string) preg_replace('/\s+/u', ' ', $c->textContent)), iterator_to_array($x->query('td', $tr)));
            if (($cells[$at['User Role']] ?? '') !== 'Vendor') {
                continue;
            }
            $link = $x->query('.//a[contains(@href, "/users/")]/@href', $tr)->item(0)?->nodeValue ?? '';
            preg_match('#(\d+)/?$#', $link, $m);
            $rows[] = ['ref' => $m[1] ?? '', 'name' => VendorName::withoutBranch($cells[$at['Vendor Name']]),
                'phone' => PhoneNormalizer::canonical($cells[$at['Mobile Number']]) ?? '', 'email' => mb_strtolower($cells[$at['Email']])];
        }

        return $rows;
    }

    private function page(string $path, array $query = []): \DOMXPath
    {
        Sleep::for(self::PAUSE_MS)->milliseconds();
        try {
            /** @var Response $res */
            $res = $this->session()->get($this->base().$path, $query);
        } catch (ConnectionException) {
            throw new NotReached('The DMS did not answer in time.');
        }
        if (! $res->successful()) {
            throw new NotReached("The DMS answered with error {$res->status()}.");
        }
        if (str_contains($res->body(), 'name="password"')) {
            $this->session = null;
            throw new NotReached('The DMS signed us out.');
        }

        return $this->load($res->body());
    }

    private function base(): string
    {
        return rtrim((string) $this->config?->dms_base_url, '/');
    }

    /** A copy: what one request adds must not stay for the next. The cookies are shared. */
    private function session(): PendingRequest
    {
        if ($this->base() === '') {
            throw new SaidNo('The DMS is not set up under DMS Sync.');
        }
        try {
            $this->session ??= $this->panel->openSession($this->config);
        } catch (RuntimeException|ConnectionException) {
            throw new NotReached('Signing in to the DMS did not work.');
        }

        return (clone $this->session)->timeout(self::SECONDS);
    }

    private function value(\DOMXPath $x, string $name): string
    {
        return $x->query("//form[.//*[@name=\"first_name\"]]//input[@name=\"{$name}\"]/@value")->item(0)?->nodeValue ?? '';
    }

    private function load(string $html): \DOMXPath
    {
        $doc = new \DOMDocument;
        $was = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8">'.($html ?: '<p></p>'));
        libxml_clear_errors();
        libxml_use_internal_errors($was);

        return new \DOMXPath($doc);
    }
}
