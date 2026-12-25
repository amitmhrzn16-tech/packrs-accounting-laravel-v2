<?php

namespace App\Services\Dms\StatusReport;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Reads the DMS admin's All Packages table and a parcel's status log.
 *
 * Columns are found by their header text, never by position. A page without
 * the table answers null, so the caller can tell "no parcels" from "this is
 * not the page we asked for".
 */
final class StatusReportParser
{
    public function __construct(private readonly DateTimeZone $zone) {}

    /** 'Ready_To-Pick ' and 'ready to pick' are the same status. */
    public static function key(string $status): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', strtolower($status)));
    }

    /** @return StatusReportPackage[]|null null when the packages table is not on the page */
    public function packages(string $html): ?array
    {
        $xpath = $this->load($html);
        $table = $xpath?->query('//table[contains(concat(" ", normalize-space(@class), " "), " packages-list ")]')->item(0);
        if (! $table instanceof \DOMElement) {
            return null;
        }

        $cols = [];
        foreach ($xpath->query('(.//tr)[1]/*[self::th or self::td]', $table) as $i => $cell) {
            $cols[self::key($this->text($cell))] ??= $i;
        }
        foreach (['package id', 'status'] as $needed) {
            if (! isset($cols[$needed])) {
                return null;
            }
        }

        $packages = [];
        // The totals row at the foot has no link to a parcel.
        foreach ($xpath->query('.//tr[@data-href]', $table) as $tr) {
            $cells = [];
            foreach ($xpath->query('./td', $tr) as $td) {
                $cells[] = $this->text($td);
            }
            $get = fn (string $name): string => isset($cols[$name]) ? ($cells[$cols[$name]] ?? '') : '';

            if ($get('package id') === '') {
                continue;
            }

            $packages[] = new StatusReportPackage(
                tracking: $get('package id'),
                status: $get('status'),
                area: $get('package type'),
                createdAt: $this->date($get('created date')),
                vendor: $get('vendor name'),
                customer: $get('customer name'),
                phone: $get('customer mobile'),
                address: $get('customer address'),
                amount: $get('package amount'),
                url: $tr instanceof \DOMElement ? trim($tr->getAttribute('data-href')) : '',
            );
        }

        return $packages;
    }

    /** @return array<string, string> value => label of one dropdown of the search form */
    public function options(string $html, string $select): array
    {
        $options = [];
        foreach ($this->load($html)?->query('//select[@name="'.$select.'"]/option[@value!=""]') ?? [] as $option) {
            $options[$option->getAttribute('value')] = $this->text($option);
        }

        return $options;
    }

    /**
     * Fill in who set the parcel's current status, when, and their remark.
     *
     * The log is newest first. The newest entry for the status the parcel has
     * now is the one that matters; "Invoiced # 27215" is logged as "Invoiced".
     *
     * @return bool false when the page has no status log on it
     */
    public function applyLog(StatusReportPackage $package, string $html): bool
    {
        $entries = $this->log($html);
        if ($entries === null) {
            return false;
        }
        if ($entries === []) {
            return true;
        }

        $current = self::key($package->status);
        $match = $entries[0];
        foreach ($entries as $entry) {
            $logged = self::key($entry['status']);
            if ($logged !== '' && ($current === $logged || str_starts_with($current, $logged.' '))) {
                $match = $entry;
                break;
            }
        }

        $package->statusBy = $match['by'];
        $package->statusAt = $this->date($match['at']);
        $package->remark = $match['remark'];

        return true;
    }

    /** @return list<array{by: string, status: string, remark: string, at: string}>|null */
    public function log(string $html): ?array
    {
        $xpath = $this->load($html);
        if ($xpath === null) {
            return null;
        }

        foreach ($xpath->query('//table') as $table) {
            $cols = [];
            foreach ($xpath->query('.//th', $table) as $i => $th) {
                $cols[self::key($this->text($th))] ??= $i;
            }
            if (! isset($cols['package status'], $cols['date time'])) {
                continue;
            }

            $entries = [];
            foreach ($xpath->query('.//tr[td]', $table) as $tr) {
                $cells = [];
                foreach ($xpath->query('./td', $tr) as $td) {
                    $cells[] = $this->text($td);
                }
                if (! isset($cells[$cols['package status']], $cells[$cols['date time']])) {
                    continue;
                }
                $entries[] = [
                    'by' => $cells[$cols['user name'] ?? 0] ?? '',
                    'status' => $cells[$cols['package status']],
                    'remark' => isset($cols['remarks']) ? ($cells[$cols['remarks']] ?? '') : '',
                    'at' => $cells[$cols['date time']],
                ];
            }

            return $entries;
        }

        return null;
    }

    private function load(string $html): ?\DOMXPath
    {
        if (trim($html) === '') {
            return null;
        }

        $before = libxml_use_internal_errors(true);
        $doc = new \DOMDocument;
        $loaded = $doc->loadHTML('<?xml encoding="utf-8" ?>'.$html);
        libxml_clear_errors();
        libxml_use_internal_errors($before);

        return $loaded ? new \DOMXPath($doc) : null;
    }

    private function text(\DOMNode $node): string
    {
        // Decoded once more: some vendor names are stored already escaped, so
        // the page carries "Rashmila&amp;#039;s".
        $text = html_entity_decode($node->textContent, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace('/[\s\x{00A0}]+/u', ' ', $text));
    }

    /** A day or a time as the panel writes them, on its own clock. */
    public function date(string $value): ?DateTimeImmutable
    {
        if ($value === '') {
            return null;
        }

        foreach (['!Y/m/d', '!Y-m-d', '!F j, Y h:i A', '!Y-m-d H:i:s'] as $format) {
            $date = DateTimeImmutable::createFromFormat($format, $value, $this->zone);
            if ($date !== false) {
                return $date;
            }
        }

        return null;
    }
}
