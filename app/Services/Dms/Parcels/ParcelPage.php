<?php

namespace App\Services\Dms\Parcels;

use App\Services\Dms\StatusReport\StatusReportParser;
use DateTimeImmutable;
use DateTimeZone;
use DOMElement;
use DOMNode;
use DOMXPath;

/**
 * One parcel's own page in the DMS: what was entered, its log, the partner
 * courier's steps and the comments. It only reads what the page says.
 *
 * Everything is found by its words (a label, a heading, a time) and never by
 * its place, so a part that moves is still found and one that is gone is empty.
 */
final class ParcelPage
{
    private const TODAY = '/^\d{1,2}:\d{2}\s*[AP]M$/i';

    /** "Saturday,2nd January,2027 (02:09 PM)" */
    private const DAY = '/^[a-z]+,\s*(\d{1,2})(?:st|nd|rd|th)\s+([a-z]+),\s*(\d{4})\s*\((\d{1,2}:\d{2}\s*[AP]M)\)$/i';

    private readonly StatusReportParser $parser;

    public function __construct(private readonly DateTimeZone $zone)
    {
        $this->parser = new StatusReportParser($zone);
    }

    /**
     * @return array{number: string, details: list<array{name: string, value: string}>, log: list<array{by: string, status: string, remark: string, at: ?string}>,
     *   partner: list<array{status: string, at: ?string}>, comments: list<array{by: string, text: string, at: ?string}>}|null null when this is not a parcel's page
     */
    public function read(string $html): ?array
    {
        $log = $this->parser->log($html);
        $xpath = $this->load($html);
        $title = '';
        foreach ($xpath->query('//h1 | //h2 | //h3') as $h) {
            if (preg_match('/^Package Details\s*#\s*([A-Z0-9]{4,20})$/i', $this->text($h), $m)) {
                $title = strtoupper($m[1]);
                break;
            }
        }
        if ($log === null || $title === '') {
            return null;
        }

        return [
            'number' => $title,
            'details' => $this->details($xpath),
            'log' => array_map(fn (array $e) => ['by' => $e['by'], 'status' => $e['status'], 'remark' => $e['remark'], 'at' => $this->iso($this->parser->date($e['at']))], $log),
            'partner' => $this->partner($xpath),
            'comments' => $this->comments($xpath),
        ];
    }

    /** @return list<array{name: string, value: string}> in the page's own words and order */
    private function details(DOMXPath $xpath): array
    {
        $found = [];
        foreach ($xpath->query('//label[not(ancestor::form)]') as $label) {
            [$name, $value] = array_pad(array_map('trim', explode(':', $this->text($label), 2)), 2, '');
            // Some values stand beside their label and not in it.
            if ($value === '' && $name !== '') {
                for ($next = $label->nextSibling; $next !== null && $value === ''; $next = $next->nextSibling) {
                    if ($next instanceof DOMElement && $next->nodeName === 'label') {
                        break;
                    }
                    $value = $this->text($next);
                }
            }
            if ($name !== '' && $value !== '' && ! isset($found[$name])) {
                $found[$name] = ['name' => $name, 'value' => mb_substr($value, 0, 500)];
            }
        }

        return array_values($found);
    }

    /** "Order Status": each step is a heading, and its time the next one. @return list<array{status: string, at: ?string}> */
    private function partner(DOMXPath $xpath): array
    {
        $steps = [];
        $in = false;
        foreach ($xpath->query('//h1 | //h2 | //h3 | //h4 | //h5 | //h6') as $h) {
            $text = $this->text($h);
            if (! $in) {
                $in = $text === 'Order Status';

                continue;
            }
            if ($text === 'Comments') {
                break;
            }
            $at = $this->parser->date($text);
            if ($at === null && $text !== '') {
                $steps[] = ['status' => mb_substr($text, 0, 200), 'at' => null];
            } elseif ($at !== null && $steps !== []) {
                $steps[array_key_last($steps)]['at'] = $this->iso($at);
            }
        }

        return $steps;
    }

    /**
     * Who wrote, when, and the words: three texts after one another, so the time
     * shows where a comment begins. Today's have the time only.
     *
     * @return list<array{by: string, text: string, at: ?string}> as the page has them: the newest first, an answer after what it answers
     */
    private function comments(DOMXPath $xpath): array
    {
        $texts = [];
        foreach ($xpath->query('//h1 | //h2 | //h3 | //h4 | //h5 | //h6') as $h) {
            if ($this->text($h) === 'Comments') {
                $after = './following::text()[normalize-space() and not(ancestor::form or ancestor::button or ancestor::script or ancestor::style or ancestor::footer or ancestor::textarea or preceding::footer)]';
                foreach ($xpath->query($after, $h) as $node) {
                    $texts[] = $this->text($node);
                }
                break;
            }
        }

        $comments = [];
        $times = array_keys(array_filter($texts, fn (string $t) => $this->when($t) !== null));
        foreach ($times as $n => $i) {
            if ($i === 0) {
                continue;
            }
            $end = isset($times[$n + 1]) ? $times[$n + 1] - 1 : count($texts);
            $words = trim(implode("\n", array_slice($texts, $i + 1, max(0, $end - $i - 1))));
            $comments[] = ['by' => mb_substr($texts[$i - 1], 0, 160), 'text' => mb_substr($words, 0, 4000), 'at' => $this->iso($this->when($texts[$i]))];
        }

        return $comments;
    }

    private function when(string $text): ?DateTimeImmutable
    {
        if (preg_match(self::TODAY, $text)) {
            return DateTimeImmutable::createFromFormat('!Y-m-d g:i A', now($this->zone)->format('Y-m-d').' '.strtoupper($text), $this->zone) ?: null;
        }
        if (preg_match(self::DAY, $text, $m)) {
            return DateTimeImmutable::createFromFormat('!j F Y g:i A', "{$m[1]} {$m[2]} {$m[3]} ".strtoupper($m[4]), $this->zone) ?: null;
        }

        return null;
    }

    private function iso(?DateTimeImmutable $at): ?string
    {
        return $at?->format(DATE_ATOM);
    }

    private function text(DOMNode $node): string
    {
        // Some names are stored already escaped, so the page has them escaped twice.
        return trim((string) preg_replace('/[\s\x{00A0}]+/u', ' ', html_entity_decode($node->textContent, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }

    private function load(string $html): DOMXPath
    {
        $doc = new \DOMDocument;
        $was = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8">'.($html === '' ? '<p></p>' : $html));
        libxml_clear_errors();
        libxml_use_internal_errors($was);

        return new DOMXPath($doc);
    }
}
