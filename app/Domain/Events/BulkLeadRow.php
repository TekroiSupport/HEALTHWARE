<?php

namespace App\Domain\Events;

use App\Domain\Identity\MobileNumber;

/**
 * One row of a lead file uploaded after an event (docs/SPEC.md section 7.2): checked on
 * its own, before anything is saved. Dropdown fields take the code or the label as
 * Marketing types it ("Urology", "UROLOGY").
 *
 * Pure: the caller passes the dropdown lists.
 */
final class BulkLeadRow
{
    public const COLUMNS = ['contact_name', 'mobile', 'email', 'specialty', 'hospital_name', 'city', 'pin', 'product_interest', 'remarks'];

    public const REQUIRED = ['contact_name', 'city', 'product_interest'];

    /**
     * The header must have the required columns; others are optional and may be in any order.
     *
     * @param  list<string>  $header
     * @return list<string> problems
     */
    public static function headerProblems(array $header): array
    {
        $header = array_map(fn ($h) => strtolower(trim($h)), $header);
        $missing = array_diff([...self::REQUIRED, 'mobile', 'email'], $header);
        $unknown = array_diff($header, self::COLUMNS);
        $out = [];
        if ($missing !== []) {
            $out[] = 'Missing columns: '.implode(', ', $missing).'.';
        }
        if ($unknown !== []) {
            $out[] = 'Unknown columns: '.implode(', ', $unknown).'. The columns are '.implode(', ', self::COLUMNS).'.';
        }

        return $out;
    }

    /**
     * @param  array<string, string|null>  $row  column => value
     * @param  array{specialty: array<string, string>, product: array<string, string>}  $lists  code => label
     * @return array{data: array<string, mixed>|null, problems: list<string>}
     */
    public static function check(array $row, array $lists): array
    {
        $v = fn (string $k) => trim((string) ($row[$k] ?? ''));
        $problems = [];

        if ($v('contact_name') === '') {
            $problems[] = 'Name is missing.';
        }
        $mobile = $v('mobile') === '' ? null : MobileNumber::normalise($v('mobile'));
        if ($v('mobile') !== '' && $mobile === null) {
            $problems[] = 'Mobile is not an Indian mobile number.';
        }
        $email = $v('email') === '' ? null : mb_strtolower($v('email'));
        if ($email !== null && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $problems[] = 'Email is not valid.';
        }
        if ($mobile === null && $email === null && $v('mobile') === '') {
            $problems[] = 'Give a mobile number or an email.';
        }
        if ($v('city') === '') {
            $problems[] = 'City is missing.';
        }
        $pin = $v('pin') === '' ? null : preg_replace('/\D/', '', $v('pin'));
        if ($pin !== null && ! preg_match('/^[1-9]\d{5}$/', $pin)) {
            $problems[] = 'PIN code is not six digits.';
        }
        $product = self::code($v('product_interest'), $lists['product']);
        if ($product === null) {
            $problems[] = $v('product_interest') === '' ? 'Product interest is missing.' : 'Unknown product interest "'.$v('product_interest').'".';
        }
        $specialty = $v('specialty') === '' ? null : self::code($v('specialty'), $lists['specialty']);
        if ($v('specialty') !== '' && $specialty === null) {
            $problems[] = 'Unknown specialty "'.$v('specialty').'".';
        }

        if ($problems !== []) {
            return ['data' => null, 'problems' => $problems];
        }

        return ['data' => [
            'contact_name' => mb_substr($v('contact_name'), 0, 120),
            'mobile' => $mobile,
            'email' => $email === null ? null : mb_substr($email, 0, 120),
            'specialty' => $specialty,
            'hospital_name' => $v('hospital_name') === '' ? null : mb_substr($v('hospital_name'), 0, 150),
            'city' => mb_substr($v('city'), 0, 80),
            'pin' => $pin,
            'product_interest' => $product,
            'remarks' => $v('remarks') === '' ? null : mb_substr($v('remarks'), 0, 2000),
        ], 'problems' => []];
    }

    /**
     * @param  array<string, string>  $list  code => label
     */
    private static function code(string $typed, array $list): ?string
    {
        $t = mb_strtolower($typed);
        foreach ($list as $code => $label) {
            if ($t !== '' && ($t === mb_strtolower($code) || $t === mb_strtolower($label))) {
                return $code;
            }
        }

        return null;
    }
}
