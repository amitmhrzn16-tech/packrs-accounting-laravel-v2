<?php

namespace Tests\Unit;

use App\Services\Dms\StatusReport\StatusReport;
use App\Services\Dms\StatusReport\StatusReportChecks;
use App\Services\Dms\StatusReport\StatusReportFollowup;
use App\Services\Dms\StatusReport\StatusReportHistory;
use App\Services\Dms\StatusReport\StatusReportMessages;
use App\Services\Dms\StatusReport\StatusReportPackage;
use App\Services\Dms\StatusReport\StatusReportParser;
use App\Services\Dms\StatusReport\StatusReportPdf;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

/** The parts of the DMS status report that need neither a DMS nor a Slack. */
class DmsStatusReportPiecesTest extends TestCase
{
    private DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->now = new DateTimeImmutable('2026-12-22 10:00', new DateTimeZone('Asia/Kathmandu'));
    }

    public function test_the_log_entry_for_the_status_it_has_now_is_the_one_used(): void
    {
        $package = new StatusReportPackage('A1', 'Invoiced # 27498');
        $found = (new StatusReportParser($this->now->getTimezone()))->applyLog($package, '<table><tr><th>User Name</th>'
            .'<th>Package Status</th><th>Remarks</th><th>Date &amp; Time</th></tr>'
            .'<tr><td>Latest Person</td><td>Comment</td><td></td><td>December 21, 2026 09:00 PM</td></tr>'
            .'<tr><td>Rohan  Maharjan</td><td>Invoiced</td><td>return'."\n".' package</td><td>December 21, 2026 05:30 PM</td></tr></table>');

        $this->assertTrue($found);
        $this->assertSame('Rohan Maharjan', $package->statusBy);
        $this->assertSame('return package', $package->remark);
        $this->assertSame('2026-12-21T17:30:00+05:45', $package->statusAt->format(DATE_ATOM));
    }

    public function test_a_page_that_is_not_the_list_is_not_an_empty_list(): void
    {
        $parser = new StatusReportParser($this->now->getTimezone());

        $this->assertNull($parser->packages('<form><input name="password"></form>'));
        $this->assertSame([], $parser->packages('<table class="table packages-list"><tr><th>Package ID</th><th>Status</th></tr>'
            .'<tr><td colspan="2">No Package Found</td></tr></table>'));
    }

    public function test_a_package_id_made_only_of_digits_is_still_text(): void
    {
        $report = (new StatusReportChecks)->run([$this->postponed('12345678', 5)], [
            new StatusReportFollowup('87654321', 'Postponed', $this->now->modify('-3 days')),
        ], $this->now);

        $this->assertSame(['87654321', '12345678'], array_map(fn ($i) => $i->tracking, $report->open));
        $this->assertTrue($report->open[0]->missing);
    }

    public function test_a_long_report_is_split_within_slacks_limits_and_reads_back_whole(): void
    {
        $packages = [];
        for ($i = 0; $i < 400; $i++) {
            $packages[] = $this->postponed(sprintf('PK%06d', $i), $i, 'Person <'.($i % 60).'>');
        }
        $report = (new StatusReportChecks)->run($packages, [], $this->now);
        $messages = (new StatusReportMessages)->build($report);

        $this->assertGreaterThan(5, count($messages));
        foreach ($messages as $message) {
            $this->assertLessThanOrEqual(50, count($message['blocks']));
            foreach ($message['blocks'] as $block) {
                $this->assertLessThanOrEqual(3000, mb_strlen($block['text']['text'] ?? ''));
            }
        }

        $sent = [];
        foreach ($messages as $n => $message) {
            $sent[] = ['ts' => ($this->now->getTimestamp() + $n * 2).'.000100', 'blocks' => $message['blocks']];
        }
        $latest = (new StatusReportHistory)->latest(array_reverse($sent));

        $key = fn (StatusReportFollowup $f) => [$f->tracking, $f->flaggedStatus, $f->by, $f->url];
        $this->assertEqualsCanonicalizing(array_map($key, $report->open), array_map($key, $latest['open']));
    }

    public function test_a_report_that_cannot_be_read_back_whole_is_not_used(): void
    {
        $messages = (new StatusReportMessages)->build((new StatusReportChecks)->run([$this->postponed('A1', 3)], [], $this->now));
        $sent = array_map(fn ($m) => ['ts' => '1797900000.1', 'blocks' => $m['blocks']], $messages);
        $last = array_key_last($sent);
        $sent[$last]['blocks'] = array_slice($sent[$last]['blocks'], 0, 1);

        $latest = (new StatusReportHistory)->latest($sent);
        $this->assertNotNull($latest);
        $this->assertNull($latest['open']);
    }

    public function test_the_pdf_survives_whatever_people_type(): void
    {
        $odd = new StatusReportPackage('B2', 'Postponed', vendor: 'काठमाडौँ (shop) \\', customer: "bad \xB1 byte",
            address: str_repeat('nospaceshere', 40), url: '');
        $report = new StatusReport($this->now, 1, [$odd], [], [], [
            new StatusReportFollowup('B2', 'Postponed', $this->now->modify('-3 days'), package: $odd, stale: true),
        ]);

        $pdf = (new StatusReportPdf)->render($report);
        $this->assertStringStartsWith('%PDF-1.4', $pdf);
        $this->assertStringEndsWith("%%EOF\n", $pdf);
    }

    private function postponed(string $tracking, int $hours, string $by = 'Rider'): StatusReportPackage
    {
        $package = new StatusReportPackage($tracking, 'Postponed', 'Inside Valley', $this->now->modify('-9 days'),
            'Shop', 'Customer', '9800000000', 'Baneshwor', '1500', 'https://dms.example.test/dmsadmin/package/view/1');
        $package->statusBy = $by;
        $package->statusAt = $this->now->modify("-{$hours} hours");

        return $package;
    }
}
