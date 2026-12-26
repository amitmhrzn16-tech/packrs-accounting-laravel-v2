<?php

namespace App\Services\Vendors\NewVendor;

use App\Support\PhoneNormalizer;

/** A vendor as typed once in marketing: everything accounting and the DMS both need. */
final class NewVendor
{
    public function __construct(
        public readonly string $shop,
        public readonly string $firstName,
        public readonly string $lastName,
        public readonly string $phone,
        public readonly string $email,
        public readonly string $city,
        public readonly string $branch,
        public readonly string $address = '',
        public readonly string $kind = '',
        public readonly string $middleName = '',
        public readonly string $otherPhone = '',
        public readonly string $postalCode = '',
    ) {}

    public static function from(array $v): self
    {
        $t = fn (string $k) => trim((string) preg_replace('/\s+/u', ' ', (string) ($v[$k] ?? '')));

        return new self($t('shop'), $t('firstName'), $t('lastName'), $t('phone'), mb_strtolower($t('email')),
            $t('city'), $t('branch'), $t('address'), $t('kind'), $t('middleName'), $t('otherPhone'), $t('postalCode'));
    }

    /** The number both systems compare by, or null when it can't be a mobile. */
    public function key(): ?string
    {
        // Stricter than PhoneNormalizer, which cuts a number with a digit too many to size.
        $digits = (string) preg_replace('/\D+/', '', $this->phone);

        return preg_match('/^(00977|977|0)?9\d{9}$/', $digits) ? PhoneNormalizer::canonical($this->phone) : null;
    }

    /** @return array<string, string> field => what is wrong with it */
    public function problems(): array
    {
        $wrong = [];
        foreach (['shop' => 'the shop\'s name', 'firstName' => 'the owner\'s first name', 'lastName' => 'the owner\'s last name',
            'city' => 'the city', 'branch' => 'the branch'] as $field => $what) {
            if ($this->$field === '') {
                $wrong[$field] = "Add {$what}.";
            }
        }
        if ($this->key() === null) {
            $wrong['phone'] = 'A mobile number has 10 digits and starts with 9.';
        }
        // Leads without a mail get a made-up one in marketing; the DMS would take it as real.
        if (! filter_var($this->email, FILTER_VALIDATE_EMAIL) || str_ends_with($this->email, '.placeholder')) {
            $wrong['email'] = 'The DMS needs a real email address.';
        }

        return $wrong;
    }
}
