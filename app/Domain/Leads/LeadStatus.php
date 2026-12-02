<?php

namespace App\Domain\Leads;

/**
 * Lead statuses (docs/SPEC.md section 7.1):
 * New → Assigned → Contacted → Profiled → Qualified | Cold call → Converted | Closed.
 */
enum LeadStatus: string
{
    case New = 'NEW';
    case Assigned = 'ASSIGNED';
    case Contacted = 'CONTACTED';
    case Profiled = 'PROFILED';
    case Qualified = 'QUALIFIED';
    case ColdCall = 'COLD_CALL';
    case Converted = 'CONVERTED';
    case Closed = 'CLOSED';

    public function label(): string
    {
        return match ($this) {
            self::New => 'New',
            self::Assigned => 'Assigned',
            self::Contacted => 'Contacted',
            self::Profiled => 'Profiled',
            self::Qualified => 'Qualified',
            self::ColdCall => 'Cold call',
            self::Converted => 'Converted',
            self::Closed => 'Closed',
        };
    }

    public function isOpen(): bool
    {
        return ! in_array($this, [self::Converted, self::Closed], true);
    }
}
