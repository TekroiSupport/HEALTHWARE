<?php

namespace App\Services;

use App\Domain\Demos\DemoAvailability;
use App\Domain\Demos\DemoFeedback;
use App\Domain\Demos\DemoFlow;
use App\Domain\Demos\Pcpndt;
use App\Domain\Identity\Role;
use App\Domain\Lookups\LookupList;
use App\Models\Account;
use App\Models\Demo;
use App\Models\DemoEvent;
use App\Models\DemoUnit;
use App\Models\Lookup;
use App\Models\Opportunity;
use App\Models\PcpndtClearance;
use App\Models\PcpndtDocument;
use App\Models\QueueItem;
use App\Models\User;
use App\Notifications\DemoUpdate;
use App\Sap\DocumentType;
use App\Sap\Payloads\DemoDispatchPayload;
use App\Sap\Payloads\DemoReturnPayload;
use App\Sap\Payloads\LeadBusinessPartnerPayload;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/**
 * Requesting, approving, extending and cancelling demo bookings (docs/SPEC.md section 11).
 *
 * Every change that books dates runs with the unit's row locked, so two requests
 * for the same serial cannot both pass the availability check.
 */
final class Demos
{
    public function __construct(private readonly CrmQueue $queue) {}

    /**
     * @param  array{unit_id: int, starts_on: string, ends_on: string, site: string, reason: string}  $data
     * @param  list<array{item_code: string, description: string, quantity: float|int|string}>  $lines
     */
    public function request(User $by, Opportunity $o, array $data, array $lines): Demo
    {
        $demo = DB::transaction(function () use ($by, $o, $data, $lines) {
            $unit = $this->lockUnit($data['unit_id'], $by);
            if (! $unit->active || $unit->condition !== 'GOOD') {
                throw ValidationException::withMessages(['unit_id' => "{$unit->serial} cannot be booked now: it is ".strtolower($unit->state()['label']).'.']);
            }
            $this->assertFree($unit, ['starts_on' => $data['starts_on'], 'ends_on' => $data['ends_on']], 'starts_on');

            $demo = Demo::create([
                'company' => $o->company,
                'opportunity_id' => $o->id,
                'account_id' => $o->account_id,
                'unit_id' => $unit->id,
                'requested_by' => $by->id,
                'starts_on' => $data['starts_on'],
                'ends_on' => $data['ends_on'],
                'booked_ends_on' => $data['ends_on'],
                'site' => $data['site'],
                'reason' => $data['reason'],
                'status' => DemoFlow::REQUESTED,
                'waiting_since' => now(),
            ]);
            $demo->update(['demo_no' => 'DM-'.(1000 + $demo->id)]);
            $this->replaceLines($demo, $lines);
            $this->log($demo, $by, 'requested', null);

            return $demo;
        });

        $this->tell($this->withRole($demo->company, Role::DemoApprover), $demo, 'demo requested, waiting for your approval');

        return $demo;
    }

    /**
     * The Demo Approver approves, allocating the Clinical Apps Engineer, and may change the BOM.
     *
     * @param  list<array{item_code: string, description: string, quantity: float|int|string}>|null  $lines
     */
    public function approve(User $by, Demo $demo, int $caeId, ?array $lines, ?string $remarks): Demo
    {
        $this->authorise($by, $demo, 'approve');
        $engineer = $this->engineers($demo->company)->firstWhere('id', $caeId);
        if ($engineer === null) {
            throw ValidationException::withMessages(['cae_id' => 'Choose a Clinical Apps Engineer.']);
        }

        DB::transaction(function () use ($by, $demo, $engineer, $lines, $remarks) {
            $unit = $this->lockUnit($demo->unit_id, $by);
            $demo->refresh();
            $next = $this->nextOrFail($demo, 'approve', $this->needsPcpndt($demo, $unit));
            // dates may have been taken since the request, by a booking approved in between
            $this->assertFree($unit, ['starts_on' => $demo->starts_on->toDateString(), 'ends_on' => $demo->ends_on->toDateString(), 'id' => $demo->id, 'extension' => true], 'status');

            $demo->update(['status' => $next, 'cae_id' => $engineer->id, 'approved_by' => $by->id, 'approved_at' => now(), 'waiting_since' => null, 'escalated_at' => null]);
            if ($lines !== null) {
                $this->replaceLines($demo, $lines);
            }
            $this->log($demo, $by, 'approved', trim("Engineer: {$engineer->name}. ".($lines !== null ? 'BOM changed. ' : '').($remarks ?? '')));
        });

        $demo->load('unit');
        $pending = $demo->status === DemoFlow::PCPNDT_PENDING;
        $people = collect([$demo->requester, $engineer])
            ->merge($this->withRole($demo->company, Role::Warehouse))
            ->merge($pending ? $this->withRole($demo->company, Role::Regulatory) : []);
        $this->tell($people, $demo, $pending ? 'approved, PCPNDT documents needed before dispatch' : 'approved');

        return $demo;
    }

    public function reject(User $by, Demo $demo, string $reason): void
    {
        $this->authorise($by, $demo, 'reject');
        DB::transaction(function () use ($by, $demo, $reason) {
            $demo->update(['status' => $this->nextOrFail($demo, 'reject', false), 'waiting_since' => null, 'escalated_at' => null]);
            $this->log($demo, $by, 'rejected', $reason);
        });
        $this->tell(collect([$demo->requester]), $demo, 'not approved: '.$reason);
    }

    public function cancel(User $by, Demo $demo, string $reason, bool $requesterSide): void
    {
        if (! DemoFlow::mayAct('cancel', $this->roles($by), $requesterSide)) {
            abort(403);
        }
        DB::transaction(function () use ($by, $demo, $reason) {
            $demo->update(['status' => $this->nextOrFail($demo, 'cancel', false), 'extension_to' => null, 'extension_reason' => null, 'waiting_since' => null, 'escalated_at' => null]);
            $this->log($demo, $by, 'cancelled', $reason);
        });
        $people = collect([$demo->requester, $demo->engineer])->merge($demo->approved_at ? $this->withRole($demo->company, Role::Warehouse) : []);
        $this->tell($people->filter(fn ($u) => $u && $u->id !== $by->id), $demo, 'cancelled: '.$reason);
    }

    /**
     * Ask for more days. The Demo Approver decides; until then the dates stay as they are.
     */
    public function requestExtension(User $by, Demo $demo, string $newEnd, string $reason): void
    {
        $problems = DemoFlow::extensionProblems($demo->status, $demo->ends_on->toDateString(), $newEnd, $demo->extension_to !== null);
        if ($problems !== []) {
            throw ValidationException::withMessages(['ends_on' => $problems[0]]);
        }

        DB::transaction(function () use ($by, $demo, $newEnd, $reason) {
            $unit = $this->lockUnit($demo->unit_id, $by);
            $this->assertFree($unit, ['starts_on' => $demo->starts_on->toDateString(), 'ends_on' => $newEnd, 'id' => $demo->id, 'extension' => true], 'ends_on');
            $demo->update(['extension_to' => $newEnd, 'extension_reason' => $reason, 'waiting_since' => now(), 'escalated_at' => null]);
            $this->log($demo, $by, 'extension asked', 'To '.date('j M Y', strtotime($newEnd)).": {$reason}");
        });

        $this->tell($this->withRole($demo->company, Role::DemoApprover), $demo, 'extension to '.date('j M', strtotime($newEnd)).' waiting for your approval');
    }

    public function decideExtension(User $by, Demo $demo, bool $approve, ?string $remarks): void
    {
        $this->authorise($by, $demo, 'decide_extension');
        if ($demo->extension_to === null) {
            throw ValidationException::withMessages(['extension' => 'No extension is waiting.']);
        }
        $newEnd = $demo->extension_to->toDateString();

        DB::transaction(function () use ($by, $demo, $approve, $remarks, $newEnd) {
            $unit = $this->lockUnit($demo->unit_id, $by);
            if ($approve) {
                $this->assertFree($unit, ['starts_on' => $demo->starts_on->toDateString(), 'ends_on' => $newEnd, 'id' => $demo->id, 'extension' => true], 'extension');
            }
            $demo->update([
                'ends_on' => $approve ? $newEnd : $demo->ends_on,
                'extension_to' => null, 'extension_reason' => null, 'waiting_since' => null, 'escalated_at' => null,
            ]);
            $this->log($demo, $by, $approve ? 'extended' : 'extension refused', trim(($approve ? 'To '.date('j M Y', strtotime($newEnd)).'. ' : '').($remarks ?? '')) ?: null);
        });

        $people = collect([$demo->requester, $demo->engineer])->merge($approve ? $this->withRole($demo->company, Role::Warehouse) : []);
        $this->tell($people->filter(), $demo, $approve ? 'extended to '.date('j M', strtotime($newEnd)) : 'extension not approved'.($remarks ? ": {$remarks}" : ''));
    }

    /**
     * A PCPNDT document for the demo's site, uploaded by Regulatory or the Sales Exec who collected it.
     */
    public function uploadPcpndt(User $by, Demo $demo, string $docType, UploadedFile $file): void
    {
        if ($demo->status !== DemoFlow::PCPNDT_PENDING) {
            throw ValidationException::withMessages(['file' => 'PCPNDT documents are added while the demo waits for PCPNDT.']);
        }
        $path = $file->store("pcpndt/{$demo->account_id}", 'local');
        PcpndtDocument::create([
            'account_id' => $demo->account_id, 'doc_type' => $docType, 'path' => $path,
            'original_name' => mb_substr($file->getClientOriginalName(), 0, 200), 'size' => (int) $file->getSize(),
            'uploaded_by' => $by->id,
        ]);
        $label = collect(Lookup::options(LookupList::PcpndtDocument))->firstWhere('code', $docType)['label'] ?? $docType;
        $this->log($demo, $by, 'PCPNDT document', $label);
    }

    /**
     * Regulatory clears the site. Every demo at the site waiting for PCPNDT that the
     * clearance covers may now be dispatched.
     */
    public function clearPcpndt(User $by, Demo $demo, string $validUntil): void
    {
        $this->authorise($by, $demo, 'clear_pcpndt');
        $required = collect(Lookup::options(LookupList::PcpndtDocument))->pluck('label', 'code')->all();
        $present = PcpndtDocument::where('account_id', $demo->account_id)->distinct()->pluck('doc_type')->all();
        $problems = Pcpndt::clearProblems($required, $present, $validUntil, $demo->ends_on->toDateString(), now()->toDateString());
        $this->nextOrFail($demo, 'clear_pcpndt', true);
        if ($problems !== []) {
            throw ValidationException::withMessages(['pcpndt' => implode(' ', $problems)]);
        }

        $cleared = DB::transaction(function () use ($by, $demo, $validUntil) {
            PcpndtClearance::updateOrCreate(['account_id' => $demo->account_id], ['valid_until' => $validUntil, 'cleared_by' => $by->id, 'cleared_at' => now()]);

            return Demo::where('account_id', $demo->account_id)->where('status', DemoFlow::PCPNDT_PENDING)
                ->where('ends_on', '<=', $validUntil)->limit(50)->get()
                ->each(function (Demo $d) use ($by, $validUntil) {
                    $d->update(['status' => DemoFlow::APPROVED]);
                    $this->log($d, $by, 'PCPNDT cleared', 'Valid until '.date('j M Y', strtotime($validUntil)).'.');
                });
        });

        foreach ($cleared as $d) {
            $this->tell(collect([$d->requester, $d->engineer])->merge($this->withRole($d->company, Role::Warehouse)), $d, 'PCPNDT cleared, ready to dispatch');
        }
    }

    /**
     * Warehouse sends the unit out. The transfer to the customer-place warehouse is queued for SAP.
     */
    public function dispatch(User $by, Demo $demo, ?string $remarks): void
    {
        $this->authorise($by, $demo, 'dispatch');

        DB::transaction(function () use ($by, $demo, $remarks) {
            $unit = $this->lockUnit($demo->unit_id, $by);
            $demo->refresh()->load('account', 'lines');
            $next = $this->nextOrFail($demo, 'dispatch', false);

            $others = array_values(array_filter($unit->bookings(), fn ($b) => $b['id'] !== $demo->id));
            $problems = DemoAvailability::dispatchProblems($unit->serial, $unit->condition, $others);
            if ($unit->item_code === null || $unit->warehouse_code === null) {
                $problems[] = "{$unit->serial} has no SAP item or demo warehouse in the unit master. Ask the CRM Admin to add them.";
            } elseif (! isset(config('crm.demo_return_partners')[$unit->warehouse_code])) {
                $problems[] = "No Healthware branch is set for demo warehouse {$unit->warehouse_code}, so the return could not be posted. Ask the CRM Admin to add it.";
            }
            if ($unit->is_ultrasound && ! Pcpndt::covers($this->clearanceUntil($demo), $demo->ends_on->toDateString())) {
                $problems[] = 'The site\'s PCPNDT clearance does not cover the demo dates. Regulatory must clear it again.';
            }
            if ($problems !== []) {
                throw ValidationException::withMessages(['dispatch' => implode(' ', $problems)]);
            }

            $demo->update(['status' => $next, 'dispatched_at' => now(), 'dispatched_by' => $by->id]);
            $unit->update(['location' => $demo->account->name]);
            $this->log($demo, $by, 'dispatched', $remarks);

            $demo->setRelation('unit', $unit);
            $this->queue->add(DocumentType::DemoDelivery, 'create', 'demo', $demo->id, 1,
                DemoDispatchPayload::from($demo, $demo->account->sap_card_code, (string) config('crm.demo_site_warehouse')), $by->id, $this->customerJob($demo->account, $by));
        });

        $this->tell(collect([$demo->requester, $demo->engineer]), $demo, 'dispatched to the site');
    }

    /**
     * The unit has reached the site (engineer or Warehouse).
     */
    public function arrive(User $by, Demo $demo): void
    {
        $this->authorise($by, $demo, 'arrive');
        $demo->update(['status' => $this->nextOrFail($demo, 'arrive', false), 'at_site_at' => now()]);
        $this->log($demo, $by, 'at site', null);
    }

    /**
     * Warehouse has the unit back and checked it. The unit is free from today; the return is queued for SAP.
     */
    public function receive(User $by, Demo $demo, string $returnedOn, string $condition, ?string $remarks): void
    {
        $this->authorise($by, $demo, 'return');
        if ($returnedOn > now()->toDateString() || ($demo->dispatched_at !== null && $returnedOn < $demo->dispatched_at->toDateString())) {
            throw ValidationException::withMessages(['returned_on' => 'The return date must be between the dispatch date and today.']);
        }

        DB::transaction(function () use ($by, $demo, $returnedOn, $condition, $remarks) {
            $unit = $this->lockUnit($demo->unit_id, $by);
            $demo->refresh()->load('account', 'lines');
            $next = $this->nextOrFail($demo, 'return', false);

            $demo->update(['status' => $next, 'returned_on' => $returnedOn, 'returned_by' => $by->id, 'return_condition' => $condition, 'extension_to' => null, 'extension_reason' => null]);
            $unit->update(['location' => $unit->home_location ?? $unit->location, 'condition' => $condition]);
            $this->log($demo, $by, 'returned', trim(($condition === 'GOOD' ? 'Checked: good. ' : 'Checked: needs service. ').($remarks ?? '')));

            // posted after the dispatch transfer, which it brings back
            $dispatch = QueueItem::where(['doc_type' => DocumentType::DemoDelivery->value, 'record_type' => 'demo', 'record_id' => $demo->id])->first();
            if ($dispatch !== null) {
                $demo->setRelation('unit', $unit);
                $this->queue->add(DocumentType::DemoReturn, 'create', 'demo', $demo->id, 1,
                    DemoReturnPayload::from($demo, (string) (config('crm.demo_return_partners')[$unit->warehouse_code] ?? ''), (string) config('crm.demo_site_warehouse')), $by->id, $dispatch);
            }
        });

        $this->tell(collect([$demo->engineer]), $demo, 'back in the warehouse; the feedback form is due');
        $this->tell(collect([$demo->requester]), $demo, 'back in the warehouse');
        if ($condition !== 'GOOD') {
            $this->tell($this->withRole($demo->company, Role::DemoApprover), $demo, 'unit back and needs service');
        }
    }

    /**
     * The engineer's report and the customer feedback form.
     *
     * @param  array{report: string, given_by: string, scores: array<string, int>, remarks?: string|null}  $in
     */
    public function feedback(User $by, Demo $demo, array $in): void
    {
        $this->authorise($by, $demo, 'feedback');
        abort_unless($demo->cae_id === $by->id, 403, 'Only the engineer on the demo fills the feedback form.');
        $questions = Lookup::options(LookupList::DemoFeedbackQuestion);
        $problems = DemoFeedback::problems(array_column($questions, 'code'), $in);
        if ($problems !== []) {
            throw ValidationException::withMessages($problems);
        }

        DB::transaction(function () use ($by, $demo, $in, $questions) {
            $next = $this->nextOrFail($demo->refresh(), 'feedback', false);
            $scores = [];
            foreach ($questions as $q) {
                $scores[$q['code']] = (int) $in['scores'][$q['code']];
                $demo->feedback()->create(['question_code' => $q['code'], 'question' => $q['label'], 'score' => $scores[$q['code']]]);
            }
            $demo->update([
                'status' => $next, 'engineer_report' => $in['report'], 'feedback_by' => $in['given_by'],
                'feedback_remarks' => $in['remarks'] ?? null, 'feedback_score' => DemoFeedback::average($scores),
                'feedback_at' => now(), 'feedback_user_id' => $by->id,
            ]);
            $this->log($demo, $by, 'feedback', 'Average '.DemoFeedback::average($scores).' / 5, given by '.$in['given_by'].'.');
        });

        $this->tell(collect([$demo->requester]), $demo, 'feedback in ('.$demo->feedback_score.' / 5), ready to close');
    }

    public function close(User $by, Demo $demo, bool $requesterSide): void
    {
        abort_unless(DemoFlow::mayAct('close', $this->roles($by), $requesterSide), 403);
        $demo->update(['status' => $this->nextOrFail($demo, 'close', false), 'closed_at' => now()]);
        $this->log($demo, $by, 'closed', null);
    }

    /**
     * The date the site's PCPNDT clearance runs to, if any.
     */
    public function clearanceUntil(Demo $demo): ?string
    {
        return PcpndtClearance::where('account_id', $demo->account_id)->whereNotNull('cleared_at')->first()?->valid_until?->toDateString();
    }

    private function needsPcpndt(Demo $demo, DemoUnit $unit): bool
    {
        return $unit->is_ultrasound && ! Pcpndt::covers($this->clearanceUntil($demo), $demo->ends_on->toDateString());
    }

    /**
     * The business partner job a document for a new customer waits for, as quotations do.
     */
    private function customerJob(Account $account, User $by): ?QueueItem
    {
        if ($account->sap_card_code !== null) {
            return null;
        }

        return QueueItem::where(['doc_type' => DocumentType::BusinessPartner->value, 'record_type' => 'account', 'record_id' => $account->id])->first()
            ?? $this->queue->add(DocumentType::BusinessPartner, 'create', 'account', $account->id, 1, LeadBusinessPartnerPayload::from($account), $by->id);
    }

    /**
     * Clinical Apps Engineers who can be allocated.
     *
     * @return Collection<int, User>
     */
    public function engineers(string $company): Collection
    {
        return $this->withRole($company, Role::ClinicalApps);
    }

    /**
     * Active users of a company holding a role, as primary role or extra approver role.
     *
     * @return Collection<int, User>
     */
    public function withRole(string $company, Role $role): Collection
    {
        return User::where('company', $company)->where('active', true)
            ->where(fn ($q) => $q->where('role', $role->value)->orWhere('approver_roles', 'like', '%"'.$role->value.'"%'))
            ->orderBy('name')->limit(200)->get()
            ->filter(fn (User $u) => $u->hasRole($role))->values();
    }

    /**
     * @return list<Role>
     */
    public function roles(User $user): array
    {
        return [$user->role, ...array_values(array_filter(array_map(fn ($r) => Role::tryFrom($r), $user->approver_roles ?? [])))];
    }

    private function authorise(User $by, Demo $demo, string $action): void
    {
        abort_unless(DemoFlow::mayAct($action, $this->roles($by), false), 403);
    }

    private function nextOrFail(Demo $demo, string $action, bool $ultrasound): string
    {
        $next = DemoFlow::next($demo->status, $action, $ultrasound);
        if ($next === null) {
            $verb = [
                'approve' => 'approved', 'reject' => 'rejected', 'cancel' => 'cancelled', 'clear_pcpndt' => 'cleared for PCPNDT',
                'dispatch' => 'dispatched', 'arrive' => 'marked at site', 'return' => 'returned', 'feedback' => 'given feedback', 'close' => 'closed',
            ][$action] ?? $action;
            throw ValidationException::withMessages(['status' => 'A demo that is '.strtolower($demo->statusLabel())." cannot be {$verb}."]);
        }

        return $next;
    }

    private function lockUnit(int $id, User $by): DemoUnit
    {
        return DemoUnit::where('company', $by->company)->whereKey($id)->lockForUpdate()->firstOrFail();
    }

    /**
     * @param  array<string, mixed>  $request
     */
    private function assertFree(DemoUnit $unit, array $request, string $field): void
    {
        $r = DemoAvailability::check(['ultrasound' => $unit->is_ultrasound, 'serial' => $unit->serial], $request, $unit->bookings(), now()->toDateString());
        if (! $r['ok']) {
            throw ValidationException::withMessages([$field => $r['problems']]);
        }
    }

    /**
     * @param  list<array{item_code: string, description: string, quantity: float|int|string}>  $lines
     */
    private function replaceLines(Demo $demo, array $lines): void
    {
        $demo->lines()->delete();
        foreach ($lines as $l) {
            $demo->lines()->create(['item_code' => $l['item_code'], 'description' => $l['description'], 'quantity' => $l['quantity']]);
        }
    }

    private function log(Demo $demo, User $by, string $action, ?string $remarks): void
    {
        DemoEvent::create(['demo_id' => $demo->id, 'action' => $action, 'to_status' => $demo->status, 'remarks' => $remarks, 'by_user_id' => $by->id]);
    }

    /**
     * @param  iterable<User|null>  $people
     */
    private function tell(iterable $people, Demo $demo, string $what): void
    {
        $to = collect($people)->filter()->unique('id')->values();
        if ($to->isNotEmpty()) {
            Notification::send($to, new DemoUpdate($demo, $what));
        }
    }
}
