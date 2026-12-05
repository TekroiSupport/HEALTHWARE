<?php

namespace App\Services;

use App\Domain\Dealers\DealerRequests;
use App\Domain\Identity\MobileNumber;
use App\Domain\Identity\Role;
use App\Models\Lead;
use App\Models\SapItem;
use App\Models\SapPartner;
use App\Models\SecondarySale;
use App\Models\ServiceRequest;
use App\Models\User;
use App\Sap\SapSerials;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * What a dealer sends Healthware from the portal (docs/SPEC.md section 12): leads, secondary
 * sales and service requests, and how Healthware handles them.
 */
final class DealerReports
{
    public const SAP_DOWN = 'SAP could not be read just now. Try again in a few minutes.';

    public function __construct(
        private readonly Leads $leads,
        private readonly Territory $territory,
        private readonly SapSerials $serials,
    ) {}

    /**
     * A lead the dealer passes to Healthware: an ordinary CRM lead from the "Dealer" source,
     * routed by PIN or city to its cluster, where the RM assigns it (section 7.1).
     *
     * @param  array{contact_name: string, mobile?: string|null, specialty?: string|null, hospital_name: string, city: string, pin?: string|null, product_interest: string, requirement?: string|null}  $data
     */
    public function registerLead(User $dealer, array $data): Lead
    {
        $mobile = ($data['mobile'] ?? null) === null ? null : MobileNumber::normalise($data['mobile']);
        if (($data['mobile'] ?? null) !== null && $mobile === null) {
            throw ValidationException::withMessages(['mobile' => 'Give a ten-digit Indian mobile.']);
        }
        // never tell a dealer whose lead it is
        if ($mobile !== null && $this->leads->possibleDuplicates($dealer->company, $mobile, null) !== []) {
            throw ValidationException::withMessages(['mobile' => 'Healthware already has this contact.']);
        }
        $hospital = $this->leads->hospitalMatches($dealer->company, $data['hospital_name'], $data['city']);
        $accountId = count($hospital) === 1 && $hospital[0]['exact'] ? $hospital[0]['accountId'] : null;

        return $this->leads->create($dealer, [
            'contact_name' => trim($data['contact_name']),
            'mobile' => $mobile,
            'specialty' => $data['specialty'] ?? null,
            'account_id' => $accountId,
            'hospital_name' => $accountId === null ? trim($data['hospital_name']) : null,
            'city' => trim($data['city']),
            'pin' => $data['pin'] ?? null,
            'cluster_id' => $this->territory->resolver()->resolve($data['pin'] ?? null, $data['city'])['cluster'],
            'product_interest' => $data['product_interest'],
            'requirement' => $data['requirement'] ?? null,
            'source' => 'DEALER',
            'referred_by_dealer' => $dealer->dealer_card_code,
        ]);
    }

    /**
     * @param  array{hospital: string, city: string, item_code: string, quantity: float|string, value: float|string, sold_on: string, serial?: string|null}  $data
     */
    public function recordSale(User $dealer, array $data): SecondarySale
    {
        $item = SapItem::where('item_code', $data['item_code'])->where('active', true)->first();
        if ($item === null) {
            throw ValidationException::withMessages(['item_code' => 'Choose an item from the list.']);
        }
        $serial = trim((string) ($data['serial'] ?? '')) ?: null;
        $tracked = (bool) $item->serial_managed;
        $unit = null;
        if ($tracked && $serial !== null) {
            try {
                $unit = collect($this->serials->search($serial))->first(fn ($u) => $u['serial'] === $serial && $u['item'] === $item->item_code);
            } catch (Throwable) {
                throw ValidationException::withMessages(['serial' => self::SAP_DOWN]);
            }
        }
        $problem = DealerRequests::saleProblem($tracked, $serial, (float) $data['quantity'], $unit['customer'] ?? null, (string) $dealer->dealer_card_code,
            $unit !== null && SecondarySale::where('sap_card', $unit['card'])->where('status', '!=', DealerRequests::REJECTED)->exists());
        if ($problem !== null) {
            throw ValidationException::withMessages([str_contains($problem, 'Quantity') || str_contains($problem, 'one unit') ? 'quantity' : 'serial' => $problem]);
        }

        return DB::transaction(function () use ($dealer, $data, $item, $serial, $unit) {
            // a rejected report of the same unit frees it for a corrected one
            if ($unit !== null) {
                SecondarySale::where('sap_card', $unit['card'])->where('status', DealerRequests::REJECTED)->update(['sap_card' => null]);
            }

            return SecondarySale::create([
                'company' => $dealer->company,
                'dealer_card_code' => $dealer->dealer_card_code,
                'dealer_name' => SapPartner::whereKey($dealer->dealer_card_code)->value('name') ?? $dealer->dealer_card_code,
                'owner_id' => $dealer->id,
                'hospital' => trim($data['hospital']),
                'city' => trim($data['city']),
                'item_code' => $item->item_code,
                'item_name' => $item->name,
                'quantity' => $data['quantity'],
                'value' => $data['value'],
                'sold_on' => $data['sold_on'],
                'serial' => $serial,
                'sap_card' => $unit['card'] ?? null,
                'status' => DealerRequests::SUBMITTED,
            ]);
        });
    }

    /**
     * Healthware staff who verify a dealer's secondary sales and work its service requests:
     * the RM over the dealer, the NSM and Sales Support.
     */
    public function mayHandle(User $user, int $dealerUserId): bool
    {
        return match ($user->role) {
            Role::Nsm, Role::Support => true,
            Role::Rm => $user->dataScope()->allowsOwner($dealerUserId),
            default => false,
        };
    }

    /**
     * @param  'verify'|'reject'  $action
     */
    public function decideSale(User $by, SecondarySale $sale, string $action, ?string $remarks): void
    {
        abort_unless($this->mayHandle($by, $sale->owner_id), 403, 'Only the RM over the dealer, the NSM or Sales Support verifies.');
        if ($sale->status !== DealerRequests::SUBMITTED) {
            throw ValidationException::withMessages(['remarks' => 'This sale has been decided already.']);
        }
        if ($action === 'reject' && trim((string) $remarks) === '') {
            throw ValidationException::withMessages(['remarks' => 'Say why, so the dealer can correct it.']);
        }
        $sale->update(['status' => $action === 'verify' ? DealerRequests::VERIFIED : DealerRequests::REJECTED, 'remarks' => $remarks, 'decided_by' => $by->id, 'decided_at' => now()]);
    }

    /**
     * The units SAP delivered to the dealer, for its service requests.
     *
     * @return list<array<string, mixed>>
     *
     * @throws Throwable when SAP cannot be read
     */
    public function dealerUnits(User $dealer): array
    {
        return $this->serials->forCustomer((string) $dealer->dealer_card_code);
    }

    /**
     * @param  array{card?: int|null, item_code?: string|null, hospital: string, issue: string}  $data
     */
    public function raiseService(User $dealer, array $data): ServiceRequest
    {
        $unit = null;
        if (($data['card'] ?? null) !== null) {
            try {
                $unit = collect($this->dealerUnits($dealer))->firstWhere('card', (int) $data['card']);
            } catch (Throwable) {
                throw ValidationException::withMessages(['card' => self::SAP_DOWN]);
            }
            if ($unit === null) {
                throw ValidationException::withMessages(['card' => 'Choose one of your units.']);
            }
        }
        $item = $unit === null ? SapItem::where('item_code', $data['item_code'] ?? '')->first() : null;
        if ($unit === null && $item === null) {
            throw ValidationException::withMessages(['card' => 'Choose the unit, or the item if it has no serial.']);
        }

        return DB::transaction(function () use ($dealer, $data, $unit, $item) {
            $sr = ServiceRequest::create([
                'company' => $dealer->company,
                'dealer_card_code' => $dealer->dealer_card_code,
                'dealer_name' => SapPartner::whereKey($dealer->dealer_card_code)->value('name') ?? $dealer->dealer_card_code,
                'owner_id' => $dealer->id,
                'hospital' => trim($data['hospital']),
                'item_code' => $unit['item'] ?? $item->item_code,
                'item_name' => $unit['name'] ?? $item->name,
                'serial' => $unit['serial'] ?? null,
                'sap_card' => $unit['card'] ?? null,
                'issue' => trim($data['issue']),
                'status' => DealerRequests::OPEN,
                'respond_by' => now()->addHours((int) config('crm.service_response_hours')),
            ]);
            $sr->events()->create(['to_status' => DealerRequests::OPEN, 'note' => $sr->issue, 'by_user_id' => $dealer->id]);

            return $sr;
        });
    }

    /**
     * Move a service request; Healthware may also assign who works on it.
     */
    public function moveService(User $by, ServiceRequest $sr, string $to, ?string $note, ?int $engineerId): void
    {
        $byDealer = $by->role === Role::Dealer;
        abort_unless($byDealer ? $sr->dealer_card_code === $by->dealer_card_code : $this->mayHandle($by, $sr->owner_id), 403);
        if ($engineerId !== null && ($byDealer || ! User::whereKey($engineerId)->where('company', $by->company)->where('active', true)->where('role', '!=', Role::Dealer->value)->exists())) {
            throw ValidationException::withMessages(['engineer_id' => 'Choose a Healthware person.']);
        }
        if (($problem = DealerRequests::serviceProblem($sr->status, $to, $byDealer, $note)) !== null) {
            throw ValidationException::withMessages(['to' => $problem]);
        }
        DB::transaction(function () use ($by, $sr, $to, $note, $engineerId) {
            $sr->update(['status' => $to, ...($engineerId !== null ? ['engineer_id' => $engineerId] : [])]);
            $sr->events()->create(['to_status' => $to, 'engineer_id' => $engineerId, 'note' => $note, 'by_user_id' => $by->id]);
        });
    }
}
