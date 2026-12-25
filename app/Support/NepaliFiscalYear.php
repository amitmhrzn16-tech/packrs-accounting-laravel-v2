<?php

namespace App\Support;

use App\Models\Company;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * A Nepali fiscal year: Shrawan 1 to the last day of Ashad.
 *
 * The dashboards answer for one of these at a time. The choice is made here, on
 * the server, so a request that names no year reads the current one and never
 * the whole history.
 *
 * Not `fiscal_years`: those rows run April to March (see
 * frontend/src/lib/fiscalYear.ts), which is not the year anybody files against.
 *
 * The day Shrawan 1 falls on moves between 16 and 17 July, so it is looked up
 * rather than assumed. The table is the page's own calendar (bikram-sambat-js);
 * fiscalYear.test.ts holds the two together.
 */
final class NepaliFiscalYear
{
    /** BS year => the Gregorian day its Shrawan 1 falls on. */
    private const SHRAWAN_FIRST = [
        2070 => '2013-07-16',
        2071 => '2014-07-17',
        2072 => '2015-07-17',
        2073 => '2016-07-16',
        2074 => '2017-07-16',
        2075 => '2018-07-17',
        2076 => '2019-07-17',
        2077 => '2020-07-16',
        2078 => '2021-07-16',
        2079 => '2022-07-17',
        2080 => '2023-07-17',
        2081 => '2024-07-16',
        2082 => '2025-07-17',
        2083 => '2026-07-17',
        2084 => '2027-07-17',
        2085 => '2028-07-16',
        2086 => '2029-07-16',
        2087 => '2030-07-17',
    ];

    public const FIRST = 2070;

    public const LAST = 2087;

    private function __construct(
        /** BS start year, e.g. 2083 for 2083/84. */
        public readonly int $year,
        public readonly CarbonImmutable $start,
        public readonly CarbonImmutable $end,
    ) {}

    public static function of(int $year): self
    {
        return new self($year, self::opens($year), self::opens($year + 1)->subDay());
    }

    /** The year a calendar day belongs to. */
    public static function on(CarbonInterface $day): self
    {
        // Mid-July of AD 2026 opens BS 2083, so the guess is one year out at most.
        $year = $day->year + 57;

        return self::of($day->toDateString() >= self::opens($year)->toDateString() ? $year : $year - 1);
    }

    /** The year asked for, or the one it is now where the company is. */
    public static function forCompany(Company $company, ?int $year = null): self
    {
        return $year ? self::of($year) : self::on($company->now());
    }

    /** "2083/84" — how it is written and spoken. */
    public function label(): string
    {
        return $this->year.'/'.substr((string) ($this->year + 1), 2);
    }

    /** @return array{fiscal_year: int, label: string, from: string, to: string} */
    public function toArray(): array
    {
        return [
            'fiscal_year' => $this->year,
            'label' => $this->label(),
            'from' => $this->start->toDateString(),
            'to' => $this->end->toDateString(),
        ];
    }

    /** The validation rule for a `fiscal_year` parameter. */
    public static function rule(): array
    {
        return ['nullable', 'integer', 'between:'.self::FIRST.','.self::LAST];
    }

    private static function opens(int $year): CarbonImmutable
    {
        return CarbonImmutable::parse(self::SHRAWAN_FIRST[$year] ?? ($year - 57).'-07-17');
    }
}
