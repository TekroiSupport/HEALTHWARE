<?php

namespace App\Domain\Opportunities;

/**
 * Opportunity stages A to F (docs/SPEC.md section 7.3).
 */
enum Stage: string
{
    case A = 'A';
    case B = 'B';
    case C = 'C';
    case D = 'D';
    case E = 'E';
    case F = 'F';

    public function label(): string
    {
        return match ($this) {
            self::A => 'Prospect',
            self::B => 'Demo',
            self::C => 'Quotation',
            self::D => 'Negotiation',
            self::E => 'Lost / Cancelled',
            self::F => 'Order',
        };
    }

    /**
     * Weight used for the weighted pipeline, as in the accepted prototype
     * (B 30%, C 50%, D 70%). A counts 10%; won counts in full; lost counts nothing.
     */
    public function weight(): float
    {
        return match ($this) {
            self::A => 0.10,
            self::B => 0.30,
            self::C => 0.50,
            self::D => 0.70,
            self::F => 1.0,
            self::E => 0.0,
        };
    }

    public function isOpen(): bool
    {
        return ! in_array($this, [self::E, self::F], true);
    }

    /**
     * Open stages in order, for the board.
     *
     * @return list<self>
     */
    public static function open(): array
    {
        return [self::A, self::B, self::C, self::D];
    }
}
