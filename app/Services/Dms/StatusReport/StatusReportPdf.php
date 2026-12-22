<?php

namespace App\Services\Dms\StatusReport;

/** The same report as a PDF, for printing and for working through by hand. */
final class StatusReportPdf
{
    private const BLUE = [0.11, 0.31, 0.85];

    private const GREY = [0.42, 0.45, 0.50];

    public static function filename(StatusReport $report): string
    {
        return 'dms-report-'.$report->generatedAt->format('Y-m-d-Hi').'.pdf';
    }

    public function render(StatusReport $report): string
    {
        $now = $report->generatedAt;
        $pdf = new PdfTables(StatusReportMessages::TITLE.' · '.$now->format('Y-m-d H:i'));

        $pdf->line(StatusReportMessages::TITLE, 18, true, after: 2);
        $pdf->line(
            $now->format('l j F Y, H:i').' ('.$now->getTimezone()->getName().') · '.$report->scanned.' packages scanned',
            9, color: self::GREY, after: 10,
        );

        $stale = count(array_filter($report->open, fn ($i) => $i->stale));
        $pdf->table([['Section', 330], ['Packages', 70]], [
            ['1. Inside valley – not yet marked Warehouse', (string) count($report->notWarehoused)],
            ['2. In Transit / Ready to Deliver', (string) count($report->outForDelivery)],
            ['3a. Follow-ups that changed status', (string) count($report->changed)],
            ['3b. Call Not Received / Postponed / Cancelled – still open', (string) count($report->open)],
            ['of which open longer than '.StatusReportChecks::STALE_DAYS.' days', (string) $stale],
        ]);

        foreach ([
            'In Transit / Ready to Deliver by user' => $report->outForDelivery,
            'Open follow-ups by user' => $report->open,
        ] as $title => $rows) {
            if ($rows === []) {
                continue;
            }
            $pdf->space(12);
            $pdf->line($title, 11, true, keepWith: 40);
            $pdf->table([['User', 330], ['Packages', 70]], array_map(
                fn ($g) => [$g['name'], (string) count($g['rows'])],
                StatusReport::byPerson($rows),
            ));
        }

        $pdf->space(18);
        $this->heading($pdf, '1. Inside valley – not yet marked Warehouse', count($report->notWarehoused));
        $this->packages($pdf, $report->notWarehoused, $report);

        $pdf->space(18);
        $this->heading($pdf, '2. In Transit / Ready to Deliver – by user', count($report->outForDelivery));
        foreach (StatusReport::byPerson($report->outForDelivery) as $g) {
            $this->person($pdf, $g);
            $this->packages($pdf, $g['rows'], $report);
        }

        $pdf->space(18);
        $this->heading($pdf, '3a. Follow-ups that changed status', count($report->changed));
        if ($report->changed !== []) {
            $pdf->table([
                ['Package', 56], ['Was', 68], ['Now', 78], ['By', 82], ['Vendor', 92], ['Customer', 88],
                ['Phone', 58], ['Address', 128], ['Amount', 46], ['Remark', 89],
            ], array_map(fn ($i) => [
                $i->tracking, $i->flaggedStatus, (string) $i->newStatus, $i->by,
                ...$this->parcel($i->package),
            ], $report->changed));
        }

        $pdf->space(18);
        $this->heading($pdf, '3b. Call Not Received / Postponed / Cancelled – still open, by user', count($report->open));
        if ($report->open !== []) {
            $pdf->line('Rows in orange have been open longer than '.StatusReportChecks::STALE_DAYS.' days.', 8, color: self::GREY);
        }
        foreach (StatusReport::byPerson($report->open) as $g) {
            $this->person($pdf, $g);
            $pdf->table([
                ['Package', 56], ['Status', 74], ['Open for', 38], ['Since', 74], ['Vendor', 96], ['Customer', 92],
                ['Phone', 58], ['Address', 138], ['Amount', 46], ['Remark', 113],
            ], array_map(function ($i) use ($now) {
                $row = [
                    $i->tracking, $i->flaggedStatus, StatusReport::age($i->since, $now),
                    $i->since->setTimezone($now->getTimezone())->format('Y-m-d H:i'),
                    ...$this->parcel($i->package),
                ];
                if ($i->missing) {
                    $row[9] = 'not in DMS list any more';
                }

                return $row;
            }, $g['rows']), array_map(fn ($i) => $i->stale, $g['rows']));
        }

        return $pdf->output();
    }

    private function heading(PdfTables $pdf, string $title, int $count): void
    {
        $pdf->line("{$title} ({$count})", 13, true, self::BLUE, 6, 40);
        if ($count === 0) {
            $pdf->line('None', 9, color: self::GREY);
        }
    }

    /** @param array{name: string, rows: array<int, mixed>} $group */
    private function person(PdfTables $pdf, array $group): void
    {
        $pdf->space(6);
        $pdf->line($group['name'].' – '.count($group['rows']), 10.5, true, after: 3, keepWith: 40);
    }

    /** @param StatusReportPackage[] $packages */
    private function packages(PdfTables $pdf, array $packages, StatusReport $report): void
    {
        if ($packages === []) {
            return;
        }

        $pdf->table([
            ['Package', 56], ['Status', 74], ['Age', 30], ['Status set', 74], ['Vendor', 98], ['Customer', 92],
            ['Phone', 58], ['Address', 144], ['Amount', 46], ['Remark', 113],
        ], array_map(fn ($p) => [
            $p->tracking, $p->status, StatusReport::age($p->since(), $report->generatedAt),
            $p->statusAt?->format('Y-m-d H:i') ?? '',
            ...$this->parcel($p),
        ], $packages));
    }

    /** @return array{0: string, 1: string, 2: string, 3: string, 4: string, 5: string} */
    private function parcel(?StatusReportPackage $p): array
    {
        if ($p === null) {
            return ['', '', '', '', '', ''];
        }

        return [
            $p->vendor, $p->customer, $p->phone, $p->address,
            in_array($p->amount, ['', '0'], true) ? '' : 'Rs '.$p->amount,
            $p->remark,
        ];
    }
}
