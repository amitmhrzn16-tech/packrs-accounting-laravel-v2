<?php

namespace App\Services\Dms\StatusReport;

use DateTimeImmutable;

/**
 * Reads reports back out of the Slack channel.
 *
 * Two uses. Whether this slot's report is already there (the Mac mini posts
 * the same one while it is still running), and which parcels the last report
 * left open, so the next one can say what changed since then no matter which
 * machine posted it.
 */
final class StatusReportHistory
{
    /** A report's messages arrive within this long of each other. */
    private const SPREAD_SECONDS = 600;

    /**
     * The newest report's start time, whether its last section arrived, and
     * its open follow-ups.
     *
     * @param  array<int, array<string, mixed>>  $messages  as conversations.history returns them
     *
     * `open` is null when the list could not be read back whole.
     *
     * @return array{at: DateTimeImmutable, complete: bool, open: ?list<StatusReportFollowup>}|null
     */
    public function latest(array $messages): ?array
    {
        $messages = array_values(array_filter($messages, fn ($m) => is_numeric($m['ts'] ?? null)));
        usort($messages, fn ($a, $b) => (float) $a['ts'] <=> (float) $b['ts']);

        $start = null;
        foreach ($messages as $i => $message) {
            if ($this->isSummary($message)) {
                $start = $i;
            }
        }
        if ($start === null) {
            return null;
        }

        $startTs = (float) $messages[$start]['ts'];
        $at = (new DateTimeImmutable)->setTimestamp((int) $startTs);

        $expected = null;
        $open = [];
        $by = ''; // carried over: a person's parcels can run on into the next part
        foreach (array_slice($messages, $start + 1) as $message) {
            if ((float) $message['ts'] - $startTs > self::SPREAD_SECONDS) {
                break;
            }
            $header = $this->headerText($message);
            if (! str_starts_with($header, '3b.')) {
                continue;
            }
            if (preg_match('/\((\d+)\)/', $header, $m)) {
                $expected = (int) $m[1];
            }
            array_push($open, ...$this->openLines($message, $at, $by));
        }

        return [
            'at' => $at,
            'complete' => $expected !== null,
            'open' => $expected === count($open) ? $open : null,
        ];
    }

    /** @param array<string, mixed> $message */
    private function isSummary(array $message): bool
    {
        return str_contains($this->headerText($message), StatusReportMessages::TITLE)
            && str_contains(json_encode($message['blocks'] ?? [], JSON_UNESCAPED_UNICODE) ?: '', 'packages scanned');
    }

    /** @param array<string, mixed> $message */
    private function headerText(array $message): string
    {
        foreach ($message['blocks'] ?? [] as $block) {
            if (($block['type'] ?? '') === 'header') {
                return (string) ($block['text']['text'] ?? '');
            }
        }

        return '';
    }

    /**
     * @param  array<string, mixed>  $message
     * @return list<StatusReportFollowup>
     */
    private function openLines(array $message, DateTimeImmutable $at, string &$by): array
    {
        $open = [];
        foreach ($message['blocks'] ?? [] as $block) {
            // The Mac mini's version may set names in a block of their own.
            $texts = [$block['text']['text'] ?? '', ...array_column($block['elements'] ?? [], 'text')];

            foreach (explode("\n", implode("\n", array_filter($texts, 'is_string'))) as $line) {
                if (preg_match('/^(?::bust_in_silhouette:|👤)\s*\*?(.+?)\*?\s+–\s+\d+\s*$/u', $line, $m)) {
                    $by = $this->unescape($m[1]);

                    continue;
                }
                if (! preg_match('/\*(?:<([^|>\s]+)\|([^>]+)>|([^*\s]+))\*\s+`([^`]+)`\s+for\s+(\d+)([mhd])\b/u', $line, $m)) {
                    continue;
                }
                $unit = ['m' => 60, 'h' => 3600, 'd' => 86400][$m[6]];
                $open[] = new StatusReportFollowup(
                    tracking: $this->unescape($m[2] !== '' ? $m[2] : $m[3]),
                    flaggedStatus: $this->unescape($m[4]),
                    since: $at->setTimestamp($at->getTimestamp() - (int) $m[5] * $unit),
                    by: $by === '(not known)' ? '' : $by,
                    url: $this->unescape($m[1]),
                );
            }
        }

        return $open;
    }

    private function unescape(string $text): string
    {
        return strtr($text, ['&lt;' => '<', '&gt;' => '>', '&amp;' => '&']);
    }
}
