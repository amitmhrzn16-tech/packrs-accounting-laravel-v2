<?php

namespace App\Services\Dms\LabelEntry;

/**
 * The label report as Slack would show it: one message, and its replies.
 *
 * Names, areas and amounts come from labels, so they are text and nothing else:
 * no link, mention or formatting of theirs gets through. A phone shows its last
 * four digits, because everybody in the channel reads along. Pure.
 */
final class LabelReportText
{
    /** The replies: what they are called, and the list each shows. */
    private const REPLIES = [
        'phones' => 'Phones to correct in the DMS from the label',
        'ask' => 'Clients to ask for the right phone',
        'asked' => 'COD changes a client asked for, not made yet',
        'cod' => 'COD to check, nothing is changed',
        'fix' => 'For staff to look at',
        'older' => 'About older parcels',
        'unsure' => 'Not sure, please look',
    ];

    /** Slack cuts a long message. The page has them all. */
    private const LINES = 40;

    /**
     * @param  list<array{name: string, labels: int, entered: int, missing: list<string>, since: list<string>, phones: list<string>, ask: list<string>, cod: list<string>, asked: list<string>, fix: list<string>, older: list<string>, unsure: list<string>}>  $clients
     * @param  array{labels: int, groups: int}  $unmatched
     * @return list<string> the message, then its replies
     */
    public static function of(string $check, array $clients, array $unmatched, string $page): array
    {
        $sum = fn (string $key) => array_sum(array_column($clients, $key));
        $lines = fn (string $key) => array_merge([], ...array_map(
            fn (array $c) => array_map(fn (string $line) => "• *{$c['name']}*: {$line}", $c[$key]), $clients));

        $labels = $sum('labels');
        $missing = $labels - $sum('entered');
        $unsure = $lines('unsure');
        $head = match (true) {
            $labels === 0 => 'No new parcel labels yet.',
            $missing === 0 => 'Every new parcel is in the DMS.',
            $missing === 1 => '1 new parcel isn\'t in the DMS.',
            default => "{$missing} new parcels aren't in the DMS.",
        };
        $with = count(array_filter($clients, fn (array $c) => $c['labels'] > 0));

        $main = ["*{$head}* {$check}"];
        if ($labels > 0) {
            $main[] = self::many($labels, 'new label').' from '.self::many($with, 'client').": {$sum('entered')} in the DMS, {$missing} not entered, ".count($unsure).' not sure.';
        }
        $quiet = 0;
        foreach ($clients as $c) {
            if ($c['missing'] === [] && $c['since'] === []) {
                $quiet += $c['labels'] > 0 ? 1 : 0;

                continue;
            }
            $main[] = '';
            $main[] = "*{$c['name']}*: ".self::many($c['labels'], 'label').', '.($c['missing'] === [] ? 'all entered' : "{$c['entered']} entered");
            array_push($main, ...array_map(fn ($l) => "• Not entered: {$l}", $c['missing']),
                ...array_map(fn ($l) => "• Entered since the last check: {$l}", $c['since']));
        }
        if ($quiet > 0) {
            array_push($main, '', self::many($quiet, $quiet === $with ? 'client' : 'other client').': every new label is entered.');
        }
        if ($unmatched['labels'] > 0) {
            array_push($main, '', self::many($unmatched['labels'], 'label').' not checked: '.self::many($unmatched['groups'], 'group').' without a DMS client.');
        }

        if ($labels > 0) {
            array_push($main, '', "<{$page}|Full phones and addresses are on WhatsApp Labels>");
        }

        $all = [self::cut($main)];
        foreach (self::REPLIES as $key => $title) {
            if (($list = $lines($key)) !== []) {
                $all[] = self::cut(["*{$title}* (".count($list).')', ...$list]);
            }
        }

        return $all;
    }

    /** Words from a label or the DMS, as plain text. */
    public static function plain(string $words): string
    {
        $words = (string) preg_replace('/[*_~`\p{C}]+|\s+/u', ' ', $words);

        return str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], trim((string) preg_replace('/ +/', ' ', $words)));
    }

    /** @param list<string> $lines */
    private static function cut(array $lines): string
    {
        $more = count($lines) - self::LINES;

        return implode("\n", $more > 0 ? [...array_slice($lines, 0, self::LINES), "And {$more} more lines on the WhatsApp Labels page."] : $lines);
    }

    private static function many(int $n, string $what): string
    {
        return number_format($n)." {$what}".($n === 1 ? '' : 's');
    }
}
