<?php

namespace App\Services\Dms\LabelEntry;

/**
 * What to do where a label and its parcel in the DMS say different things.
 *
 * A phone may be put right from the label, but only a certain one: a digit
 * read wrong would replace a good number. A COD is never changed, only shown,
 * and not even that when the client asked for the change and it was made. Pure.
 */
final class LabelRules
{
    /** The DMS is put right from the label. */
    public const CHANGE = 'change';

    /** The label itself has a number nobody can call, so the client is asked. */
    public const ASK = 'ask';

    /** For a person, with the reason. */
    public const STAFF = 'staff';

    /** Too late to matter, and a delivered parcel shows its number was right. */
    private const OVER = ['delivered', 'verified', 'invoiced', 'cancelled', 'canceled', 'return'];

    /** @return array{do: string, to?: string, digits?: int, why?: string}|null null when there is nothing to do */
    public static function phone(Reading $label, string $inDms, string $status, ?string $fromChat): ?array
    {
        $certain = ! $label->unclear && $label->readAlike;
        $odd = self::oddPhone($label);
        if ($odd !== null) {
            return $certain && $fromChat === null
                ? ['do' => self::ASK, 'digits' => strlen($odd)]
                : ['do' => self::STAFF, 'why' => $fromChat !== null ? 'the client gave another number in the chat' : 'the label\'s phone can\'t be read for certain'];
        }

        $has = (string) preg_replace('/\D+/', '', $inDms);
        // Two numbers in the one field are fine when one of them is the label's.
        $both = strlen($has) >= 18 && array_filter($label->phones, fn (string $phone) => str_contains($has, $phone)) !== [];
        if ($has === '' || $both || in_array($has, $label->phones, true)) {
            return null;
        }
        foreach (self::OVER as $word) {
            if (str_starts_with(mb_strtolower(trim($status)), $word)) {
                return null;
            }
        }
        if ($fromChat !== null) {
            return $fromChat === $has ? null : ['do' => self::STAFF, 'why' => 'the client gave another number in the chat'];
        }
        if (! $certain || $label->phones === []) {
            return ['do' => self::STAFF, 'why' => 'the label\'s phone can\'t be read for certain'];
        }

        $off = array_combine($label->phones, array_map(fn (string $phone) => levenshtein($phone, substr($has, 0, 20)), $label->phones));
        asort($off);
        $to = (string) array_key_first($off);

        return $off[$to] <= 2
            ? ['do' => self::CHANGE, 'to' => $to, 'digits' => $off[$to]]
            : ['do' => self::STAFF, 'why' => 'the two numbers are too different'];
    }

    /** The first phone on the label that can't be a mobile number for its length. */
    public static function oddPhone(Reading $label): ?string
    {
        foreach ($label->phones as $phone) {
            if (strlen($phone) !== 10) {
                return $phone;
            }
        }

        return null;
    }

    /**
     * @param  int|null  $asked  what the client wrote in the chat it should be
     * @return array{asked: bool, should: int}|null null when the DMS is as it should be
     */
    public static function cod(?int $onLabel, ?int $asked, ?int $inDms): ?array
    {
        $should = $asked ?? $onLabel;

        return $should === null || $should === $inDms ? null : ['asked' => $asked !== null, 'should' => $should];
    }

    /** What the client would be sent. The words are ours, the name and number the label's. */
    public static function askForPhone(string $customer, string $phone, ?string $tracking): string
    {
        return 'Hello, the phone number on the label of '.($customer !== '' ? $customer : 'one of your parcels')
            .($tracking !== null ? " ({$tracking})" : '').' has '.strlen($phone)." digits: {$phone}."
            .' A mobile number has 10. Please send us the right number.';
    }
}
