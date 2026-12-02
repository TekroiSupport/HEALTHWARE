<?php

namespace App\Services;

use App\Models\Account;
use App\Models\QueueItem;
use App\Models\User;
use App\Sap\DocumentType;
use App\Sap\Payloads\LeadBusinessPartnerPayload;
use Illuminate\Validation\ValidationException;

/**
 * The SAP business partner a document for an account waits for (docs/SPEC.md section 6).
 */
final class SapCustomers
{
    public function __construct(private readonly CrmQueue $queue) {}

    /**
     * What stops a document for this account reaching SAP, before anything is queued.
     *
     * @return list<string>
     */
    public function problems(Account $account): array
    {
        if ($account->sap_card_code !== null || $this->existingJob($account) !== null) {
            return [];
        }

        return LeadBusinessPartnerPayload::problems($account, config('crm.sap_lead_series'));
    }

    /**
     * The business partner job to wait for: none when the account has its SAP code, the
     * one already queued, or a new lead business partner. Throws when it cannot be created.
     *
     * @param  string  $field  the form field the message belongs to
     */
    public function jobFor(Account $account, User $by, string $field): ?QueueItem
    {
        if ($account->sap_card_code !== null) {
            return null;
        }
        if (($job = $this->existingJob($account)) !== null) {
            return $job;
        }
        $problems = LeadBusinessPartnerPayload::problems($account, config('crm.sap_lead_series'));
        if ($problems !== []) {
            throw ValidationException::withMessages([$field => implode(' ', $problems)]);
        }

        return $this->queue->add(DocumentType::BusinessPartner, 'create', 'account', $account->id, 1,
            LeadBusinessPartnerPayload::from($account, (int) config('crm.sap_lead_series'), config('crm.sap_customer_groups')), $by->id);
    }

    private function existingJob(Account $account): ?QueueItem
    {
        return QueueItem::where(['doc_type' => DocumentType::BusinessPartner->value, 'record_type' => 'account', 'record_id' => $account->id])->first();
    }
}
