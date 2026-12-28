<?php

namespace App\Services\Vendors\NewVendor;

use App\Models\DmsSyncConfig;
use App\Services\Dms\ScrapingDmsClient;
use App\Services\Dms\VendorName;
use App\Support\PhoneNormalizer;

/**
 * Vendors in the DMS. There, a vendor is a user with the role Vendor, made on
 * the "Add User" form, so making one also makes a sign-in.
 *
 * That form's first role is Admin. The role is therefore looked up by its name
 * each time, and without exactly one "Vendor" nothing is sent.
 */
final class DmsUsers extends DmsPanel implements Place
{
    private const LIST = '/dmsadmin/users';

    /** Without these it is not the form this was written for. */
    private const NEEDED = ['first_name', 'last_name', 'email', 'mobile_number', 'phone_country_code', 'street_address', 'country', 'province',
        'city', 'designation', 'user_role', 'branch', 'vendor_name', 'status', 'sms_status', 'can_receive_daily_report', 'action'];

    /** @param bool $messages whether the DMS may send this vendor SMS and the daily report from the first day */
    public function __construct(ScrapingDmsClient $panel, ?DmsSyncConfig $config, private readonly bool $messages = false)
    {
        parent::__construct($panel, $config);
    }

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
            'csrf_test_name' => $this->value($x, 'first_name', 'csrf_test_name'), 'action' => $this->value($x, 'first_name', 'action'),
            'first_name' => $v->firstName, 'middle_name' => $v->middleName, 'last_name' => $v->lastName,
            'email' => $v->email, 'phone_country_code' => $this->value($x, 'first_name', 'phone_country_code'), 'mobile_number' => $v->key(), 'phone_number' => $v->otherPhone,
            'street_address' => $v->address, 'postal_code' => $v->postalCode, 'vendor_name' => $v->shop,
            'country' => $this->pick($x, 'country', 'Nepal'), 'province' => $this->pick($x, 'province', 'Bagmati'),
            'city' => $this->pick($x, 'city', $v->city), 'branch' => $this->pick($x, 'branch', $v->branch),
            'designation' => $this->pick($x, 'designation', 'Vendor'), 'user_role' => $this->pick($x, 'user_role', 'Vendor'),
            'status' => $this->pick($x, 'status', 'Active'),
            'sms_status' => $this->pick($x, 'sms_status', $this->messages ? 'Active' : 'Inactive'),
            'can_receive_daily_report' => $this->pick($x, 'can_receive_daily_report', $this->messages ? 'Active' : 'Inactive'),
        ];
        $this->send(self::LIST.'/add', $x, $fields, 'first_name', 'vendor');
    }

    private function form(): \DOMXPath
    {
        return $this->formWith(self::LIST.'/add', self::NEEDED);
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
}
