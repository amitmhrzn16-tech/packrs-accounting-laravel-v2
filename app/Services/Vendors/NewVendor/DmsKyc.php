<?php

namespace App\Services\Vendors\NewVendor;

use App\Models\DmsSyncConfig;
use App\Services\Dms\ScrapingDmsClient;
use App\Services\Dms\VendorName;
use App\Support\PhoneNormalizer;
use Illuminate\Support\Facades\Storage;

/**
 * A vendor's KYC in the DMS, made on its "Create KYC" form for the vendor's own
 * user there. It goes in as verified: an admin has checked it in marketing.
 *
 * A vendor can also send its KYC by itself in the DMS. One that is there stays
 * as it is.
 */
final class DmsKyc extends DmsPanel implements Place
{
    private const LIST = '/dmsadmin/kyc';

    private const NEEDED = ['user_id', 'full_name', 'father_name', 'grandfather_name', 'gender', 'nationality', 'occupation', 'email', 'phone_number',
        'address', 'temporary_address_same_as_address', 'temporary_address', 'identification_document_type', 'identification_document', 'kyc_status'];

    /** @param array<string, ?string> $kyc @param ?string $user the vendor's number in the DMS */
    public function __construct(ScrapingDmsClient $panel, ?DmsSyncConfig $config, private readonly array $kyc, private readonly ?string $user)
    {
        parent::__construct($panel, $config);
    }

    public function withPhone(string $key): array
    {
        $x = $this->page(self::LIST, ['action' => 'search', 'phone_number' => $key, 'limit' => 100]);
        $at = array_flip(array_map(fn ($h) => trim($h->textContent), iterator_to_array($x->query('//table//th'))));
        if (! isset($at['Vendor Name'], $at['Phone'], $at['Email'], $at['Status'])) {
            throw new NotReached('The DMS answered without its list of KYC.');
        }
        $rows = [];
        foreach ($x->query('//table/tbody/tr[td[2]]') as $tr) {
            $cells = array_map(fn ($c) => trim((string) preg_replace('/\s+/u', ' ', $c->textContent)), iterator_to_array($x->query('td', $tr)));
            $link = $x->query('.//a[contains(@href, "/kyc/")]/@href', $tr)->item(0)?->nodeValue ?? '';
            preg_match('#(\d+)/?$#', $link, $m);
            $rows[] = ['ref' => $m[1] ?? '', 'name' => VendorName::withoutBranch($cells[$at['Vendor Name']]).' ('.mb_strtolower($cells[$at['Status']]).')',
                'phone' => PhoneNormalizer::canonical($cells[$at['Phone']]) ?? '', 'email' => mb_strtolower($cells[$at['Email']])];
        }
        if (array_filter($rows, fn ($r) => $r['phone'] !== $key) !== []) {
            throw new NotReached('The DMS did not search by number, so it is not known whether the KYC is there.');
        }

        return $rows;
    }

    public function like(NewVendor $v): array
    {
        return [];
    }

    public function add(NewVendor $v): void
    {
        $k = $this->kyc;
        $disk = Storage::disk('local');
        if (! ($k['file'] ?? null) || ! $disk->exists($k['file'])) {
            throw new SaidNo('The picture of the document is not here any more. Send the KYC again from marketing.');
        }
        $x = $this->formWith(self::LIST.'/create', self::NEEDED);
        if ($this->user === null || $x->query("//select[@name=\"user_id\"]/option[@value=\"{$this->user}\"]")->length !== 1) {
            throw new SaidNo('The vendor can\'t be chosen on the DMS\'s KYC form. Nothing was sent.');
        }
        $now = trim((string) ($k['current_address'] ?? ''));
        $this->send(self::LIST.'/create', $x, [
            'csrf_test_name' => $this->value($x, 'father_name', 'csrf_test_name'), 'user_id' => $this->user,
            'full_name' => $k['full_name'], 'father_name' => $k['father_name'], 'grandfather_name' => $k['grandfather_name'],
            'gender' => $k['gender'], 'nationality' => $this->pick($x, 'nationality', $k['nationality']), 'occupation' => $k['occupation'],
            'email' => $v->email, 'phone_number' => $v->key(), 'address' => $k['address'],
            'temporary_address_same_as_address' => $now === '' ? '1' : '0', 'temporary_address' => $now === '' ? $k['address'] : $now,
            'identification_document_type' => $k['document_type'], 'kyc_status' => $this->pick($x, 'kyc_status', 'Verified'), 'rejection_reason' => '',
        ], 'father_name', 'KYC', ['identification_document' => [
            'name' => 'document.'.pathinfo($k['file'], PATHINFO_EXTENSION), 'type' => $disk->mimeType($k['file']) ?: 'application/octet-stream', 'contents' => (string) $disk->get($k['file']),
        ]]);
    }
}
