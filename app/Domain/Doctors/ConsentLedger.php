<?php

namespace App\Domain\Doctors;

/**
 * Consent to be contacted, per channel (docs/SPEC.md sections 8.1 and 17, DPDP Act 2023).
 *
 * Consent is never edited or deleted: each grant or withdrawal is a new entry,
 * and the latest entry for a channel decides. No entry means no consent.
 *
 * Pure.
 */
final class ConsentLedger
{
    public const CHANNELS = ['whatsapp', 'email'];

    /**
     * @param  iterable<array{channel: string, granted: bool, recorded_at: \DateTimeInterface, id?: int}>  $entries
     * @return array<string, array{granted: bool, since: \DateTimeInterface|null}> one per channel
     */
    public static function current(iterable $entries): array
    {
        $latest = [];
        foreach ($entries as $e) {
            $key = $e['channel'];
            $newer = ! isset($latest[$key])
                || $e['recorded_at'] > $latest[$key]['recorded_at']
                || ($e['recorded_at'] == $latest[$key]['recorded_at'] && ($e['id'] ?? 0) > ($latest[$key]['id'] ?? 0));
            if ($newer) {
                $latest[$key] = $e;
            }
        }

        $out = [];
        foreach (self::CHANNELS as $channel) {
            $out[$channel] = isset($latest[$channel])
                ? ['granted' => (bool) $latest[$channel]['granted'], 'since' => $latest[$channel]['recorded_at']]
                : ['granted' => false, 'since' => null];
        }

        return $out;
    }

    /**
     * Whether a message may go to this person on this channel.
     *
     * @param  iterable<array{channel: string, granted: bool, recorded_at: \DateTimeInterface, id?: int}>  $entries
     */
    public static function mayMessage(iterable $entries, string $channel): bool
    {
        return self::current($entries)[$channel]['granted'] ?? false;
    }
}
