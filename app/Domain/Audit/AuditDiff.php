<?php

namespace App\Domain\Audit;

/**
 * What changed between two versions of a record, for the audit log (docs/SPEC.md section 23.8:
 * "every change writes an audit row: who, when, old, new"). Only changed fields are kept, and
 * secrets never are.
 *
 * Pure.
 */
final class AuditDiff
{
    /** Fields never written to the audit log, only that they changed. */
    public const SECRET = ['password', 'remember_token', 'two_factor_secret'];

    /**
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     * @return array{old: array<string, mixed>, new: array<string, mixed>}
     */
    public static function changes(array $old, array $new): array
    {
        $out = ['old' => [], 'new' => []];
        foreach (array_unique([...array_keys($old), ...array_keys($new)]) as $key) {
            // compared loosely ("173" and 173 are the same), recorded as they are ("+91…" stays text)
            if (self::normal($old[$key] ?? null) === self::normal($new[$key] ?? null)) {
                continue;
            }
            $secret = in_array($key, self::SECRET, true);
            $out['old'][$key] = $secret ? '••••' : self::shown($old[$key] ?? null);
            $out['new'][$key] = $secret ? '(changed)' : self::shown($new[$key] ?? null);
        }

        return $out;
    }

    /** One line for the list: "role: EXEC → RM · active: yes → no". */
    public static function summary(array $old, array $new): string
    {
        $show = fn ($v) => match (true) {
            $v === null => '—', $v === true => 'yes', $v === false => 'no',
            is_array($v) => implode(', ', array_map('strval', $v)) ?: '—', default => (string) $v,
        };
        $parts = [];
        foreach (array_unique([...array_keys($old), ...array_keys($new)]) as $key) {
            $parts[] = "{$key}: ".$show($old[$key] ?? null).' → '.$show($new[$key] ?? null);
        }

        return implode(' · ', $parts);
    }

    private static function shown(mixed $v): mixed
    {
        return match (true) {
            $v === '' => null,
            $v instanceof \BackedEnum => $v->value,
            is_array($v) => array_values($v),
            default => $v,
        };
    }

    /** For comparing: lists as sets, numbers as numbers, empty strings as nothing. */
    private static function normal(mixed $v): mixed
    {
        if (is_array($v)) {
            $v = array_values($v);
            sort($v);

            return $v;
        }
        if ($v === '') {
            return null;
        }
        if (is_numeric($v) && ! is_bool($v)) {
            return (string) ($v + 0);
        }
        if ($v instanceof \BackedEnum) {
            return $v->value;
        }

        return $v;
    }
}
