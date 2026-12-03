<?php

namespace App\Domain\Opportunities;

/**
 * Opportunity stages: A to F for the standard pipeline (docs/SPEC.md section 7.3), C1 to C5 for
 * robotic systems (section 7.4). E (lost or cancelled) closes either pipeline.
 */
enum Stage: string
{
    case A = 'A';
    case B = 'B';
    case C = 'C';
    case D = 'D';
    case E = 'E';
    case F = 'F';
    case C1 = 'C1';
    case C2 = 'C2';
    case C3 = 'C3';
    case C4 = 'C4';
    case C5 = 'C5';

    public function label(): string
    {
        return match ($this) {
            self::A => 'Prospect',
            self::B => 'Demo',
            self::C => 'Quotation',
            self::D => 'Negotiation',
            self::E => 'Lost / Cancelled',
            self::F => 'Order',
            self::C1 => 'Lead',
            self::C2 => 'Prospect',
            self::C3 => 'Mentally convinced',
            self::C4 => 'Stakeholder negotiations',
            self::C5 => 'Close',
        };
    }

    /**
     * Weight used for the weighted pipeline, as in the accepted prototype
     * (B 30%, C 50%, D 70%). A counts 10%; won counts in full; lost counts nothing.
     * Robotic stages: the default probabilities of decision D9, which the Exec may change.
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
            self::C1 => 0.10,
            self::C2 => 0.25,
            self::C3 => 0.50,
            self::C4 => 0.75,
            self::C5 => 1.0,
        };
    }

    public function isOpen(): bool
    {
        return ! in_array($this, [self::E, self::F, self::C5], true);
    }

    /**
     * Won: F for the standard pipeline, C5 for robotic.
     */
    public function isWon(): bool
    {
        return $this === self::F || $this === self::C5;
    }

    public function isRobotic(): bool
    {
        return in_array($this, [self::C1, self::C2, self::C3, self::C4, self::C5], true);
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

    /**
     * Open robotic stages in order, for the robotic board.
     *
     * @return list<self>
     */
    public static function openRobotic(): array
    {
        return [self::C1, self::C2, self::C3, self::C4];
    }
}
