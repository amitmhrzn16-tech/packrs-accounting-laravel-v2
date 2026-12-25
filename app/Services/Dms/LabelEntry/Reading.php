<?php

namespace App\Services\Dms\LabelEntry;

/**
 * What one label says, as the reader sent it, put into one shape.
 *
 * The reader looks at every label twice and sends both readings of the two
 * things a mistake costs money on: the phone and the amount. They are compared
 * here and not by the reader, which would be marking its own work.
 */
final class Reading
{
    /** @param list<string> $phones  digits only, first one first */
    private function __construct(
        public readonly string $name,
        public readonly array $phones,
        public readonly string $address,
        public readonly ?int $amount,
        public readonly bool $paid,
        public readonly bool $plusCharge,
        public readonly string $delivery,
        public readonly string $otherCourier,
        public readonly bool $exchange,
        public readonly string $note,
        public readonly bool $unclear,
        public readonly bool $readAlike,
    ) {}

    /** @param array<string, mixed> $label */
    public static function from(array $label): self
    {
        $phones = self::phones($label['phones'] ?? []);
        $amount = self::amount($label['cod'] ?? null);
        $second = is_array($label['second_look'] ?? null) ? $label['second_look'] : null;
        $delivery = (string) ($label['delivery'] ?? 'none');

        return new self(
            name: self::text($label['name'] ?? '', 120),
            phones: $phones,
            address: self::text($label['address'] ?? '', 300),
            amount: $amount,
            paid: (bool) ($label['paid'] ?? false),
            plusCharge: (bool) ($label['plus_charge'] ?? false),
            delivery: in_array($delivery, ['home', 'branch', 'normal_branch'], true) ? $delivery : 'none',
            otherCourier: self::text($label['other_courier'] ?? '', 60),
            exchange: (bool) ($label['exchange'] ?? false),
            note: self::text($label['note'] ?? '', 200),
            unclear: (bool) ($label['unclear'] ?? false),
            readAlike: $second !== null
                && self::phones($second['phones'] ?? []) === $phones
                && self::amount($second['cod'] ?? null) === $amount
                && (bool) ($second['paid'] ?? false) === (bool) ($label['paid'] ?? false),
        );
    }

    /** @return list<string> */
    private static function phones(mixed $given): array
    {
        $phones = [];
        foreach (is_array($given) ? $given : [$given] as $phone) {
            $digits = preg_replace('/\D+/', '', strtr((string) $phone, self::nepaliDigits())) ?? '';
            // +977 is the country, not the number.
            if (strlen($digits) === 13 && str_starts_with($digits, '977')) {
                $digits = substr($digits, 3);
            }
            if ($digits !== '') {
                $phones[] = substr($digits, 0, 15);
            }
        }

        return array_values(array_unique($phones));
    }

    private static function amount(mixed $given): ?int
    {
        if ($given === null || $given === '') {
            return null;
        }
        // One number, with or without "Rs." and "/-". Two numbers are nobody's amount.
        $said = strtr((string) (is_scalar($given) ? $given : ''), self::nepaliDigits());

        return preg_match_all('/\d[\d,]*(?:\.\d+)?/', $said, $m) === 1
            ? (int) round((float) str_replace(',', '', $m[0][0]))
            : null;
    }

    private static function text(mixed $given, int $max): string
    {
        $plain = preg_replace('/[\p{C}\s]+/u', ' ', is_scalar($given) ? (string) $given : '') ?? '';

        return mb_substr(trim($plain), 0, $max);
    }

    /** @return array<string, string> */
    private static function nepaliDigits(): array
    {
        return ['०' => '0', '१' => '1', '२' => '2', '३' => '3', '४' => '4', '५' => '5', '६' => '6', '७' => '7', '८' => '8', '९' => '9'];
    }
}
