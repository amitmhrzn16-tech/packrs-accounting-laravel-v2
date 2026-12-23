<?php

namespace App\Services\VendorMessages;

use App\Models\DmsSyncConfig;
use App\Models\DmsVendorAccount;
use App\Services\Dms\ScrapingDmsClient;
use App\Services\Dms\StatusReport\StatusReportParser;
use App\Services\Dms\VendorName;
use App\Support\PhoneNormalizer;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Sleep;
use RuntimeException;

/**
 * Each vendor's own number, from the DMS's All Users page:
 *
 *   GET /dmsadmin/users?role=5&status=1&action=search&limit=100&page=N
 *   S.no. · Branch · Name · User Role · Vendor Name · Mobile Number · Email · …
 *
 * One page at a time, because the panel takes about half a minute for each.
 */
class VendorPhones
{
    private const PATH = '/dmsadmin/users';

    /** "Vendor" and "Active" in the page's own filter. */
    private const FILTER = ['role' => '5', 'status' => '1', 'action' => 'search', 'limit' => '100'];

    private const MAX_PAGES = 30;

    public function __construct(private readonly ScrapingDmsClient $panel) {}

    /** @return array{read: int, saved: int, unclear: int} */
    public function sync(string $companyId): array
    {
        $config = DmsSyncConfig::where('company_id', $companyId)->first();
        if ($config === null || blank($config->dms_base_url)) {
            throw new RuntimeException('The DMS connection is not set up.');
        }

        $phones = [];
        $read = 0;
        $session = $this->panel->openSession($config);
        for ($page = 1, $last = null; $page <= self::MAX_PAGES; $page++) {
            Sleep::for(250)->milliseconds();
            try {
                $res = $session->timeout(120)->get(rtrim($config->dms_base_url, '/').self::PATH, self::FILTER + ['page' => $page]);
            } catch (ConnectionException) {
                throw new RuntimeException('The DMS did not answer in time.');
            }
            $rows = $res->successful() ? $this->rows($res->body()) : null;
            if ($rows === null) {
                throw new RuntimeException('The DMS answered without its list of users, so the page may have changed.');
            }
            // Past the end the panel answers empty, or the last page again.
            if ($rows === [] || $rows === $last) {
                break;
            }
            $last = $rows;
            $read += count($rows);
            foreach ($rows as [$vendor, $phone]) {
                if ($phone !== null) {
                    $phones[VendorName::key($vendor)][$phone] = true;
                }
            }
            if (count($rows) < (int) self::FILTER['limit']) {
                break;
            }
        }
        // An empty list is a page that didn't work, not a courier without vendors.
        if ($read === 0) {
            throw new RuntimeException('The DMS showed no vendors.');
        }

        $saved = $unclear = 0;
        foreach (DmsVendorAccount::where('company_id', $companyId)->get() as $account) {
            $found = array_map(strval(...), array_keys($phones[VendorName::key($account->vendor_name)] ?? []));
            // Two logins with two numbers: which is the owner's is not ours to
            // guess when COD goes with it. The one already used stays if it is one of them.
            if (count($found) > 1) {
                $unclear++;
                $found = in_array($account->phone, $found, true) ? [$account->phone] : [];
            }
            $phone = $found[0] ?? null;
            if ($account->phone !== $phone) {
                $account->forceFill(['phone' => $phone])->save();
            }
            $saved += $phone === null ? 0 : 1;
        }

        return ['read' => $read, 'saved' => $saved, 'unclear' => $unclear];
    }

    /** @return list<array{string, ?string}>|null null when this is not the users page */
    private function rows(string $html): ?array
    {
        $before = libxml_use_internal_errors(true);
        $doc = new \DOMDocument;
        $loaded = trim($html) !== '' && $doc->loadHTML('<?xml encoding="utf-8" ?>'.$html);
        libxml_clear_errors();
        libxml_use_internal_errors($before);
        if (! $loaded) {
            return null;
        }

        $xpath = new \DOMXPath($doc);
        $text = fn (?\DOMNode $n) => trim((string) preg_replace('/[\s\x{00A0}]+/u', ' ', html_entity_decode((string) $n?->textContent, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        foreach ($xpath->query('//table') as $table) {
            $cols = [];
            foreach ($xpath->query('.//th', $table) as $i => $th) {
                $cols[StatusReportParser::key($text($th))] ??= $i;
            }
            if (! isset($cols['vendor name'], $cols['mobile number'], $cols['user role'])) {
                continue;
            }
            $rows = [];
            foreach ($xpath->query('.//tr[td]', $table) as $tr) {
                $cells = $xpath->query('./td', $tr);
                // Checked again here: if the filter ever stops working, a rider's
                // number must not end up on a vendor.
                if ($text($cells->item($cols['user role'])) !== 'Vendor' || $text($cells->item($cols['vendor name'])) === '') {
                    continue;
                }
                $rows[] = [$text($cells->item($cols['vendor name'])), PhoneNormalizer::canonical($text($cells->item($cols['mobile number'])))];
            }

            return $rows;
        }

        return null;
    }
}
