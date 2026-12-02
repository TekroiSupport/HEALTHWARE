<?php

namespace App\Domain\Leads;

use App\Domain\Identity\Role;
use App\Domain\Lookups\LookupList;

/**
 * Which status moves are allowed, by whom, and what each needs (docs/SPEC.md section 7.1).
 *
 * Assignment (New → Assigned) and conversion (Qualified → Converted) have their own
 * screens and are not moves a user picks here.
 *
 * Pure.
 */
final class LeadFlow
{
    /**
     * Moves a user can choose on the lead page.
     *
     * @return list<LeadStatus>
     */
    public static function choices(LeadStatus $from, Role $role): array
    {
        $moves = match ($from) {
            LeadStatus::Assigned => [LeadStatus::Contacted, LeadStatus::ColdCall, LeadStatus::Closed],
            LeadStatus::Contacted => [LeadStatus::Profiled, LeadStatus::ColdCall, LeadStatus::Closed],
            LeadStatus::Profiled => [LeadStatus::Qualified, LeadStatus::ColdCall, LeadStatus::Closed],
            LeadStatus::Qualified => [LeadStatus::ColdCall, LeadStatus::Closed],
            LeadStatus::ColdCall => [LeadStatus::Contacted, LeadStatus::Closed], // re-engage, or give up
            LeadStatus::Closed => in_array($role, [Role::Rm, Role::Nsm], true) ? [LeadStatus::Assigned] : [], // reopen
            LeadStatus::New, LeadStatus::Converted => [],
        };

        return $role->maySell() ? $moves : [];
    }

    /**
     * What is missing for the move, as field => message. Empty when the move may go ahead.
     *
     * @param  array{
     *     communication_type?: string|null, cold_call_reason?: string|null, closure_reason?: string|null,
     *     follow_up_on?: string|null, remarks?: string|null, today: string,
     *     profile_complete?: bool
     * }  $input  dates as Y-m-d
     * @return array<string, string>
     */
    public static function check(LeadStatus $from, LeadStatus $to, Role $role, array $input): array
    {
        if (! in_array($to, self::choices($from, $role), true)) {
            return ['status' => "A lead that is {$from->label()} cannot become {$to->label()}."];
        }

        $missing = [];
        $blank = fn (string $key) => trim((string) ($input[$key] ?? '')) === '';

        switch ($to) {
            case LeadStatus::Contacted:
                if ($blank('communication_type')) {
                    $missing['communication_type'] = 'Say how you contacted them.';
                }
                break;

            case LeadStatus::Profiled:
                if (! ($input['profile_complete'] ?? false)) {
                    $missing['status'] = 'Fill the profile first: hospital, specialty or role, product interest and current requirement.';
                }
                break;

            case LeadStatus::ColdCall:
                if ($blank('cold_call_reason')) {
                    $missing['cold_call_reason'] = 'Choose the reason it is a cold call.';
                } elseif ($input['cold_call_reason'] === LookupList::OTHER && $blank('remarks')) {
                    $missing['remarks'] = 'Say what the reason is.';
                }
                // a cold call is parked with a follow-up date, or closed instead
                if ($blank('follow_up_on')) {
                    $missing['follow_up_on'] = 'Set a follow-up date, or close the lead instead.';
                } elseif ($input['follow_up_on'] <= $input['today']) {
                    $missing['follow_up_on'] = 'The follow-up date must be after today.';
                }
                break;

            case LeadStatus::Closed:
                if ($blank('closure_reason')) {
                    $missing['closure_reason'] = 'Choose why the lead is closed.';
                } elseif ($input['closure_reason'] === LookupList::OTHER && $blank('remarks')) {
                    $missing['remarks'] = 'Say why the lead is closed.';
                }
                break;

            case LeadStatus::Assigned: // reopen
                if ($blank('remarks')) {
                    $missing['remarks'] = 'Say why the lead is reopened.';
                }
                break;

            default:
                break;
        }

        return $missing;
    }

    /**
     * Whether the user may assign leads to others: RMs within their team, the NSM anywhere.
     */
    public static function mayAssign(Role $role): bool
    {
        return in_array($role, [Role::Rm, Role::Nsm], true);
    }

    /**
     * Status a lead starts with: a Sales Exec's own lead is theirs at once;
     * anyone else's waits for the RM.
     */
    public static function startStatus(Role $creator): LeadStatus
    {
        return $creator === Role::Exec ? LeadStatus::Assigned : LeadStatus::New;
    }
}
