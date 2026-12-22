<?php

namespace App\Mcp;

/**
 * What a record must never carry out through a connector.
 *
 * The screens these tools share send whole rows: whoever entered a line,
 * whoever it is for, the bank account behind a wallet. A screen shows a name
 * and drops the rest. A connector sends all of it to a model, and no question
 * about money needs a person's phone, bank account, citizenship number, login
 * IP or whereabouts, or anybody's password or token.
 *
 * By the shape of the key and not a list of known ones, so that a column added
 * to a table next month is left out because it is called `customer_phone`,
 * without anybody having to think of this file.
 */
final class PrivateDetails
{
    private const KEY = '/(^|_)(password|passwords|secret|secrets|token|tokens|credential|credentials'
        .'|api_key|apikey|otp|pin|totp|remember|hash|session|username|can_login|login'
        .'|email|emails|phone|phones|mobile|whatsapp|address|contact|contact_person'
        .'|citizenship|passport|licence|license|pan|iban|swift|dob'
        .'|bank_account|bank_account_no|account_number|account_no'
        .'|ip|lat|lng|latitude|longitude|url|urls|photo|photos|clip|raw)(_|$)/i';

    /** Whole keys the pattern has no reason to know. */
    private const EXACT = [
        'failed_login_count', 'locked_until', 'must_change_password', 'slack_user_id', 'current_company_id',
    ];

    /**
     * Pay on a person's own record is the Staff screen's business, and has its
     * own grant. A staff record riding along on an advance, or in the log of an
     * edit to it, is not the way round that.
     */
    private const PERSON = [
        'staff', 'creator', 'created_by_user', 'approver', 'approved_by_user', 'user', 'field_changes',
    ];

    private const PAY = [
        'salary', 'base_salary', 'net_amount', 'total_base_salary', 'total_net_amount', 'per_day_rate',
        'attendance_payable', 'salary_net', 'variance', 'bonus', 'deductions', 'suggested_deduction',
    ];

    /** @param  bool  $maySeePay  whether the person holds the `salary` view grant */
    public static function without(mixed $data, bool $maySeePay = true, ?string $parent = null): mixed
    {
        if (! is_array($data)) {
            return $data;
        }

        $clean = [];
        foreach ($data as $key => $value) {
            if (is_string($key)) {
                if (preg_match(self::KEY, $key) || in_array($key, self::EXACT, true)) {
                    continue;
                }
                if (in_array($key, ['salary', 'bank_name'], true) && in_array($parent, self::PERSON, true)) {
                    continue;
                }
                if (! $maySeePay && in_array($key, self::PAY, true)) {
                    continue;
                }
            }
            $clean[$key] = self::without($value, $maySeePay, is_string($key) ? $key : $parent);
        }

        return $clean;
    }

    /** A long run of digits in free text is an account number: the last four are enough to tell two apart. */
    public static function maskNumbers(?string $text): ?string
    {
        return $text === null ? null : preg_replace('/\d{6,}(?=\d{4})/', '…', $text);
    }
}
