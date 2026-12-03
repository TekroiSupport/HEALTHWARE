<?php

namespace App\Reports;

use App\Domain\Targets\Period;
use Illuminate\Http\Request;

/**
 * The filters every report takes (docs/SPEC.md section 16): period, Region, Cluster, principal,
 * and a person within the user's scope. Never widens the scope: reports query through each
 * model's visibleTo first.
 */
final class ReportFilters
{
    public function __construct(
        public readonly string $period,
        public readonly string $from,
        public readonly string $to,
        public readonly ?int $regionId = null,
        public readonly ?int $clusterId = null,
        public readonly ?int $principalId = null,
        public readonly ?int $ownerId = null,
    ) {}

    public static function fromRequest(Request $request): self
    {
        $period = (string) $request->query('period', '');
        if (Period::months($period) === null) {
            $period = now()->format('Y-m');
        }
        [$from, $to] = Period::dates($period);
        $int = fn (string $k) => $request->filled($k) && ctype_digit((string) $request->query($k)) ? (int) $request->query($k) : null;

        return new self($period, $from, $to, $int('region'), $int('cluster'), $int('principal'), $int('owner'));
    }

    /**
     * @return array<string, int|string|null>
     */
    public function toArray(): array
    {
        return ['period' => $this->period, 'region' => $this->regionId, 'cluster' => $this->clusterId, 'principal' => $this->principalId, 'owner' => $this->ownerId];
    }

    public function label(): string
    {
        return Period::label($this->period);
    }
}
