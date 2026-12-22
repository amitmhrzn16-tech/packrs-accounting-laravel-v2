<?php

namespace Tests\Unit;

use App\Support\ExpenseParticularType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The labels are ones riders have really typed. */
class ExpenseParticularTypeTest extends TestCase
{
    #[DataProvider('labels')]
    public function test_a_typed_label_is_read_as_its_kind(?string $label, string $type): void
    {
        $this->assertSame($type, ExpenseParticularType::of($label));
    }

    public static function labels(): array
    {
        return [
            ['Petrol', 'petrol'],
            ['petro', 'petrol'],
            ['Ptrol', 'petrol'],
            ['Pretrol', 'petrol'],
            ['Pwtrol', 'petrol'],
            ['Pertro', 'petrol'],
            ['Portal', 'petrol'],
            ['Petrol bihan ko', 'petrol'],
            ['Extra petrol', 'petrol'],
            ['Fuel (21-27 nov)', 'petrol'],
            ['पेट्रोल', 'petrol'],
            ['Thapathali trade tower parking', 'parking'],
            ['Indrive charge', 'ride_hailing'],
            ['Out of service area 7 pkg', 'extra_work'],
            ['Service', 'servicing'],
            // Near a known word without being one.
            ['Metro', 'metro'],
            ['Postal', 'postal'],
            // Anything else is its own kind, whatever its case or numbers.
            ['Office raincoat 2', 'office raincoat'],
            ['OFFICE RAINCOAT', 'office raincoat'],
            ['390', 'other'],
            [null, 'other'],
        ];
    }

    public function test_a_kind_has_a_readable_name(): void
    {
        $this->assertSame('Extra deliveries', ExpenseParticularType::label('extra_work'));
        $this->assertSame('Office raincoat', ExpenseParticularType::label('office raincoat'));
    }
}
