<?php

namespace Tests\Unit;

use App\Services\Banking\CorporatePayStatement;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\StatementPdf;

class CorporatePayStatementTest extends TestCase
{
    private const ROWS = [
        ['2026-11-01', 'salin maharjan:IS-14198396-6080-24-FPQR', 0.0, 7345.0, 97726.2],
        ['2026-11-01', 'CIPS/Glamglitz (25480)/Glamglitz (25480)/261101', 10008.0, 0.0, 87718.2],
        ['2026-11-02', 'CASH DEPOSITED BY RAM', 0.0, 1250000.5, 1337718.7],
        ['2026-11-02', 'CIPS/Tra \\ (25481)/Tra', 378.0, 0.0, 1337340.7],
    ];

    private string $file;

    protected function setUp(): void
    {
        $this->file = tempnam(sys_get_temp_dir(), 'statement');
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
    }

    private function read(string $pdf): array
    {
        file_put_contents($this->file, $pdf);

        return (new CorporatePayStatement)->read($this->file);
    }

    public function test_every_line_is_read_across_pages(): void
    {
        $read = $this->read(StatementPdf::make(self::ROWS));

        $this->assertSame('00112233441234', $read['account']);
        $this->assertSame(array_column(self::ROWS, 0), array_column($read['rows'], 'date'));
        $this->assertSame(array_column(self::ROWS, 2), array_column($read['rows'], 'debit'));
        $this->assertSame(array_column(self::ROWS, 3), array_column($read['rows'], 'credit'));
        $this->assertSame(array_column(self::ROWS, 4), array_column($read['rows'], 'balance'));
        $this->assertSame('CIPS/Glamglitz (25480)/Glamglitz (25480)/261101', $read['rows'][1]['description']);
        $this->assertSame('CIPS/Tra \\ (25481)/Tra', $read['rows'][3]['description']);
    }

    public function test_lines_the_bank_printed_out_of_order_still_add_up(): void
    {
        $rows = self::ROWS;
        [$rows[2], $rows[3]] = [$rows[3], $rows[2]];

        $this->assertCount(4, $this->read(StatementPdf::make($rows))['rows']);
    }

    public function test_a_statement_that_does_not_add_up_is_refused_whole(): void
    {
        $rows = self::ROWS;
        $rows[1][2] = 10000.0;

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('do not add up');
        $this->read(StatementPdf::make($rows));
    }

    public function test_another_kind_of_pdf_says_what_to_upload(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('CorporatePay');
        $this->read("%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF");
    }

    public function test_a_locked_pdf_says_so(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('password');
        $this->read("%PDF-1.4\ntrailer\n<</Encrypt 5 0 R>>\n%%EOF");
    }
}
