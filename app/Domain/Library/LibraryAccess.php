<?php

namespace App\Domain\Library;

use App\Domain\Identity\Role;

/**
 * Who sees, manages and shares what in the Library (docs/SPEC.md section 23.6).
 *
 * - Price lists (with MRP and MSP) and competitor sheets: Sales Execs and above, never dealers.
 * - Dealer transfer-price lists: dealers, in their portal; and the people who keep the Library.
 * - Clinical Apps see clinical papers, training, demo videos, spec sheets and brochures
 *   (the prototype hides everything from them: a prototype bug, not the design).
 * - Only brochures, spec sheets, clinical papers and demo videos go to a doctor, and only to one
 *   whose consent for that channel is on file. Price lists are never shared.
 *
 * Pure.
 */
final class LibraryAccess
{
    public const BROCHURE = 'BROCHURE';

    public const SPEC_SHEET = 'SPEC_SHEET';

    public const CLINICAL_PAPER = 'CLINICAL_PAPER';

    public const COMPETITOR_SHEET = 'COMPETITOR_SHEET';

    public const DEMO_VIDEO = 'DEMO_VIDEO';

    public const PRICE_LIST = 'PRICE_LIST';

    public const TRAINING = 'TRAINING';

    public const TENDER_TEMPLATE = 'TENDER_TEMPLATE';

    public const DEALER_PRICE_LIST = 'DEALER_PRICE_LIST';

    public const TYPES = [self::BROCHURE, self::SPEC_SHEET, self::CLINICAL_PAPER, self::COMPETITOR_SHEET, self::DEMO_VIDEO,
        self::PRICE_LIST, self::TRAINING, self::TENDER_TEMPLATE, self::DEALER_PRICE_LIST];

    private const PRODUCT_INFO = [self::BROCHURE, self::SPEC_SHEET, self::CLINICAL_PAPER, self::DEMO_VIDEO, self::TRAINING];

    private const SHAREABLE = [self::BROCHURE, self::SPEC_SHEET, self::CLINICAL_PAPER, self::DEMO_VIDEO];

    /**
     * The types a role sees.
     *
     * @return list<string>
     */
    public static function typesFor(Role $role): array
    {
        if (self::mayManage($role)) {
            return self::TYPES;
        }

        return match ($role) {
            Role::Exec, Role::Rm, Role::Nsm, Role::Finance, Role::Purchase => array_values(array_diff(self::TYPES, [self::DEALER_PRICE_LIST])),
            Role::Dealer => [...self::PRODUCT_INFO, self::DEALER_PRICE_LIST],
            Role::ClinicalApps, Role::DemoApprover, Role::Warehouse, Role::Regulatory => self::PRODUCT_INFO,
            default => [],
        };
    }

    public static function canSee(Role $role, string $type): bool
    {
        return in_array($type, self::typesFor($role), true);
    }

    /** Who adds items, uploads new versions and retires them. */
    public static function mayManage(Role $role): bool
    {
        return in_array($role, [Role::Admin, Role::Marketing, Role::Support], true);
    }

    public static function shareable(string $type): bool
    {
        return in_array($type, self::SHAREABLE, true);
    }

    /** Who shares with doctors: those who work with them. */
    public static function mayShare(Role $role): bool
    {
        return in_array($role, [Role::Exec, Role::Rm, Role::Nsm, Role::ClinicalApps, Role::Marketing, Role::Support], true);
    }

    /**
     * What sharing an item with a doctor on a channel is missing.
     *
     * @param  array<string, bool>  $consent  channel => granted now
     * @return array<string, string>
     */
    public static function shareProblems(string $type, string $channel, array $consent, bool $hasContact): array
    {
        if (! self::shareable($type)) {
            return ['item' => 'This kind of item is for Healthware only and is never shared.'];
        }
        if (! in_array($channel, ['whatsapp', 'email'], true)) {
            return ['channel' => 'Choose WhatsApp or email.'];
        }
        $name = $channel === 'whatsapp' ? 'WhatsApp' : 'email';
        if (! ($consent[$channel] ?? false)) {
            return ['channel' => "The doctor has not agreed to {$name}. Record their consent first."];
        }
        if (! $hasContact) {
            return ['channel' => $channel === 'whatsapp' ? 'The doctor has no mobile number on file.' : 'The doctor has no email on file.'];
        }

        return [];
    }

    /** A new version needs a label not used before for the item. */
    public static function versionProblem(string $label, array $existing): ?string
    {
        $label = trim($label);
        if ($label === '') {
            return 'Give the version, e.g. v2 or 2026-11.';
        }

        return in_array(mb_strtolower($label), array_map('mb_strtolower', $existing), true) ? "Version {$label} is already there." : null;
    }
}
