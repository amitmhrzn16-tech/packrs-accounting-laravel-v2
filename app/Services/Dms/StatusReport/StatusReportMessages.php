<?php

namespace App\Services\Dms\StatusReport;

/**
 * The report as Slack messages, laid out the way #dms-reporting is used to:
 * a summary, then one section after another, each split over as many messages
 * as it needs. Nothing is cut off.
 */
final class StatusReportMessages
{
    public const TITLE = 'DMS daily package check';

    /** Slack's limit for one section's text is 3000 characters. */
    private const SECTION_LIMIT = 2900;

    /** And 50 blocks to a message. */
    private const BLOCK_LIMIT = 45;

    /** Slack refuses a message whose blocks are too long together. */
    private const MESSAGE_LIMIT = 12000;

    /** @return list<array{text: string, blocks: list<array<string, mixed>>}> */
    public function build(StatusReport $report): array
    {
        $now = $report->generatedAt;
        $counts = [count($report->notWarehoused), count($report->outForDelivery), count($report->changed), count($report->open)];
        $summary = sprintf(
            '%s: %d not warehoused, %d in transit / ready to deliver, %d follow-ups changed, %d still open',
            self::TITLE, ...$counts,
        );

        $field = fn (string $label, int $n) => ['type' => 'mrkdwn', 'text' => "*{$label}*\n{$n}"];

        $messages = [[
            'text' => $summary,
            'blocks' => [
                $this->header(':package: '.self::TITLE),
                ['type' => 'context', 'elements' => [[
                    'type' => 'mrkdwn',
                    'text' => $now->format('Y-m-d H:i').' ('.$now->getTimezone()->getName().') · '
                        .$report->scanned.' packages scanned · full lists follow',
                ]]],
                ['type' => 'section', 'fields' => [
                    $field('1. Not warehoused (inside valley)', $counts[0]),
                    $field('2. In transit / ready to deliver', $counts[1]),
                    $field('3a. Follow-ups changed', $counts[2]),
                    $field('3b. Follow-ups still open', $counts[3]),
                ]],
            ],
        ]];

        $age = fn ($from) => StatusReport::age($from, $now);

        return array_merge(
            $messages,
            $this->section('1. Inside valley – not yet marked Warehouse', $counts[0], [
                array_map(fn ($p) => $this->packageLine($p, $age($p->since())), $report->notWarehoused),
            ], $summary),
            $this->section('2. In Transit / Ready to Deliver – by user', $counts[1], $this->perPerson(
                $report->outForDelivery,
                fn ($p) => $this->packageLine($p, $age($p->since())),
            ), $summary),
            $this->section('3a. Follow-ups that changed status', $counts[2], [
                array_map(fn ($i) => $this->changedLine($i), $report->changed),
            ], $summary),
            $this->section('3b. Call Not Received / Postponed / Cancelled – unchanged, by user', $counts[3], $this->perPerson(
                $report->open,
                fn ($i) => $this->openLine($i, $age($i->since)),
            ), $summary),
        );
    }

    /** One line per person with their count, then each person's parcels. */
    private function perPerson(array $rows, callable $line): array
    {
        $people = StatusReport::byPerson($rows);
        if ($people === []) {
            return [];
        }

        $groups = [[implode(' · ', array_map(
            fn ($g) => $this->escape($g['name']).' '.count($g['rows']),
            $people,
        ))]];

        foreach ($people as $g) {
            $groups[] = [
                ':bust_in_silhouette: *'.$this->escape($g['name']).'* – '.count($g['rows']),
                ...array_map($line, $g['rows']),
            ];
        }

        return $groups;
    }

    /**
     * @param  list<list<string>>  $groups  each starts a block of its own
     * @return list<array{text: string, blocks: list<array<string, mixed>>}>
     */
    private function section(string $title, int $total, array $groups, string $summary): array
    {
        $chunks = [];
        foreach ($groups as $lines) {
            $chunk = '';
            foreach ($lines as $line) {
                if ($chunk !== '' && mb_strlen($chunk) + mb_strlen($line) + 1 > self::SECTION_LIMIT) {
                    $chunks[] = $chunk;
                    $chunk = '';
                }
                $chunk .= ($chunk === '' ? '' : "\n").$line;
            }
            if ($chunk !== '') {
                $chunks[] = $chunk;
            }
        }

        $messages = [];
        $blocks = [];
        $length = 0;
        $flush = function () use (&$messages, &$blocks, &$length, $title, $total, $summary) {
            $part = count($messages) + 1;
            $messages[] = [
                'text' => $summary.' – '.$title,
                'blocks' => [$this->header("{$title} ({$total})".($part > 1 ? " – part {$part}" : '')), ...$blocks],
            ];
            $blocks = [];
            $length = 0;
        };

        foreach ($chunks ?: ['_None_ :tada:'] as $chunk) {
            if ($blocks !== []
                && (count($blocks) >= self::BLOCK_LIMIT || $length + mb_strlen($chunk) > self::MESSAGE_LIMIT)) {
                $flush();
            }
            // Verbatim, or Slack turns "Vibess.np" into a link.
            $blocks[] = ['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => $chunk, 'verbatim' => true]];
            $length += mb_strlen($chunk);
        }
        $flush();

        return $messages;
    }

    private function packageLine(StatusReportPackage $p, string $age): string
    {
        return '• '.$this->label($p->tracking, $p->url).'  `'.$this->escape($p->status).'`  '.$age.$this->tail($p);
    }

    private function changedLine(StatusReportFollowup $i): string
    {
        return ($i->good ? ':white_check_mark:' : ':arrows_counterclockwise:').' '.$this->label($i->tracking, $i->url)
            .'  `'.$this->escape($i->flaggedStatus).'` → `'.$this->escape((string) $i->newStatus).'`'
            .($i->by !== '' ? '  by '.$this->escape($i->by) : '')
            .$this->tail($i->package);
    }

    private function openLine(StatusReportFollowup $i, string $age): string
    {
        return ($i->stale ? ':warning:' : ':hourglass_flowing_sand:').' '.$this->label($i->tracking, $i->url)
            .'  `'.$this->escape($i->flaggedStatus).'` for '.$age
            .$this->tail($i->package)
            .($i->missing ? '  _(not in DMS list any more)_' : '');
    }

    private function tail(?StatusReportPackage $p): string
    {
        if ($p === null) {
            return '';
        }

        $who = array_filter([$p->customer, $p->phone, $p->address], fn ($v) => $v !== '');
        if ($p->amount !== '' && $p->amount !== '0') {
            $who[] = 'Rs '.$p->amount;
        }

        return ($p->vendor !== '' ? '  '.$this->escape($p->vendor) : '')
            .($who !== [] ? '  → '.$this->escape(mb_substr(implode(' · ', $who), 0, 400)) : '')
            .($p->remark !== '' ? '  _“'.$this->escape(mb_substr($p->remark, 0, 120)).'”_' : '');
    }

    private function label(string $tracking, string $url): string
    {
        $tracking = $this->escape($tracking);

        return $url !== '' ? "*<{$url}|{$tracking}>*" : "*{$tracking}*";
    }

    /** @return array<string, mixed> */
    private function header(string $text): array
    {
        return ['type' => 'header', 'text' => ['type' => 'plain_text', 'text' => mb_substr($text, 0, 150), 'emoji' => true]];
    }

    /** The three characters Slack reads as markup, so a customer's note can't mention anyone. */
    private function escape(string $text): string
    {
        return strtr($text, ['&' => '&amp;', '<' => '&lt;', '>' => '&gt;']);
    }
}
