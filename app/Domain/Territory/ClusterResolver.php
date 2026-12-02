<?php

namespace App\Domain\Territory;

/**
 * Finds the Cluster for a lead or account from its PIN code, or its city when the
 * PIN is unknown (docs/SPEC.md sections 3.3 and 7.2). The Region follows from the
 * Cluster. When neither matches, the record goes to the Sales Ops queue.
 *
 * Pure: the caller passes the two maps.
 */
final class ClusterResolver
{
    /**
     * @param  array<string, int>  $pinToCluster  six-digit PIN => cluster id
     * @param  array<string, int>  $cityToCluster  normalised city => cluster id
     */
    public function __construct(
        private readonly array $pinToCluster,
        private readonly array $cityToCluster,
    ) {}

    /**
     * @return array{cluster: int|null, matchedOn: 'pin'|'city'|null}
     */
    public function resolve(?string $pin, ?string $city): array
    {
        $pin = self::normalisePin($pin);
        if ($pin !== null && isset($this->pinToCluster[$pin])) {
            return ['cluster' => $this->pinToCluster[$pin], 'matchedOn' => 'pin'];
        }

        $city = self::normaliseCity($city);
        if ($city !== '' && isset($this->cityToCluster[$city])) {
            return ['cluster' => $this->cityToCluster[$city], 'matchedOn' => 'city'];
        }

        return ['cluster' => null, 'matchedOn' => null];
    }

    /**
     * An Indian PIN code: six digits, first digit 1 to 9. Spaces are ignored. Null when invalid.
     */
    public static function normalisePin(?string $pin): ?string
    {
        $pin = preg_replace('/\s+/', '', (string) $pin) ?? '';

        return preg_match('/^[1-9]\d{5}$/', $pin) ? $pin : null;
    }

    /**
     * Case, punctuation and repeated spaces do not matter: "Navi  Mumbai." = "navi mumbai".
     */
    public static function normaliseCity(?string $city): string
    {
        $city = mb_strtolower(trim((string) $city));
        $city = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $city) ?? '';

        return trim($city);
    }
}
