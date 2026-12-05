<?php

namespace App\Services;

use App\Domain\Identity\Role;
use App\Domain\Posting\QueueStatus;
use App\Domain\Posting\Reconciliation;
use App\Models\QueueItem;
use App\Models\ReconciliationRun;
use App\Models\User;
use App\Notifications\Escalation;
use App\Sap\DocumentType;
use App\Sap\SapReconciliation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Nightly reconciliation (docs/SPEC.md section 6; Gate 2 in section 21). Revenue is not compared:
 * every revenue figure in the CRM is read live from SAP's invoices and credit notes (section 16).
 */
class Reconciler
{
    public function __construct(private readonly SapReconciliation $sap) {}

    public function run(?Carbon $now = null): ReconciliationRun
    {
        $now ??= now();
        $since = $now->copy()->subDays((int) config('crm.reconcile_days'))->startOfDay();
        $issues = [];
        $checked = 0;
        $error = null;

        // 1. what is not posted: failed, or waiting too long
        foreach (QueueItem::where('status', '!=', QueueStatus::Posted->value)->orderBy('id')->limit(2000)->get() as $item) {
            $code = Reconciliation::unposted($item->status->value, (int) $item->created_at->diffInMinutes($now), (int) config('crm.reconcile_stuck_minutes'));
            if ($code !== null) {
                $issues[] = $this->issue($code, $item, detail: $code === Reconciliation::FAILED ? mb_substr((string) $item->error, 0, 300) : null);
            }
        }

        try {
            // 2. each document posted lately, against SAP
            $posted = QueueItem::where('status', QueueStatus::Posted->value)->where('operation', 'create')->where('posted_at', '>=', $since)->orderBy('id')->get();
            $checked = $posted->count();
            foreach ($posted->groupBy(fn (QueueItem $i) => $i->doc_type->value) as $type => $items) {
                $found = $this->sap->documents(DocumentType::from($type), $items->pluck('uuid')->all());
                foreach ($items as $item) {
                    $crmTotal = $this->crmTotal($item);
                    $sap = $found[$item->uuid] ?? null;
                    $code = Reconciliation::posted((string) $item->sap_key, $crmTotal, $sap);
                    if ($code !== null) {
                        $issues[] = $this->issue($code, $item, sapKey: $sap['key'] ?? $item->sap_key, crmTotal: $crmTotal, sapTotal: $sap['total'] ?? null);
                    }
                }
            }

            // 3. CRM documents in SAP that the CRM does not know
            $known = QueueItem::pluck('uuid')->all();
            foreach ([DocumentType::BusinessPartner, DocumentType::Quotation, DocumentType::SalesOrder, DocumentType::DemoDelivery, DocumentType::EquipmentCard] as $type) {
                foreach (Reconciliation::unknown($this->sap->idsSince($type, $since->toDateString()), $known) as $uuid) {
                    $issues[] = ['code' => Reconciliation::UNKNOWN, 'doc_type' => $type->value, 'crm_uuid' => $uuid];
                }
            }
        } catch (Throwable $e) {
            // SQL Server's own words when the field is missing; other errors also quote the SQL, which names it
            $error = preg_match("/Invalid column name '?U_CRMUUID/i", $e->getMessage())
                ? 'SAP is not prepared: the CRM id field (U_CRMUUID) is missing. Run php artisan sap:preflight.'
                : 'SAP could not be read, so nothing was compared. The reason is in the server log for IT.';
            Log::error('Reconciliation could not read SAP: '.$e->getMessage());
            $checked = 0;
            // only the queue's own findings stand; SAP's were not complete
            $issues = array_values(array_filter($issues, fn ($i) => in_array($i['code'], [Reconciliation::FAILED, Reconciliation::STUCK], true)));
        }

        $counts = array_count_values(array_column($issues, 'code'));
        $run = DB::transaction(function () use ($now, $checked, $issues, $counts, $error) {
            $run = ReconciliationRun::create([
                'ran_at' => $now, 'checked' => $checked, 'differences' => count($issues),
                'summary' => $error === null ? Reconciliation::summary($checked, $counts) : 'Not checked against SAP.', 'error' => $error,
            ]);
            foreach ($issues as $i) {
                $run->issues()->create($i);
            }

            return $run;
        });

        if ($error !== null || $issues !== []) {
            foreach (User::where('active', true)->whereIn('role', [Role::Admin->value, Role::Support->value])->get() as $u) {
                $u->notify(new Escalation($error !== null ? 'Check against SAP did not run' : 'Check against SAP: '.(count($issues) === 1 ? '1 difference' : count($issues).' differences'),
                    $error ?? $run->summary, '/not-yet-posted?show=check'));
            }
        }

        return $run;
    }

    /**
     * The CRM's net total (before GST) of what was posted, where SAP has lines to compare with.
     */
    private function crmTotal(QueueItem $item): ?float
    {
        $v = match ($item->record_type) {
            'quote_version' => DB::table('quote_versions')->where('id', $item->record_id)->value('total_net'),
            'order_request' => DB::table('order_requests as r')->join('quote_versions as v', 'v.id', '=', 'r.quote_version_id')->where('r.id', $item->record_id)->value('v.total_net'),
            'dealer_order' => DB::table('dealer_order_lines')->where('dealer_order_id', $item->record_id)->selectRaw('sum(quantity * unit_price) as t')->value('t'),
            default => null,
        };

        return $v === null ? null : round((float) $v, 2);
    }

    /**
     * @return array<string, mixed>
     */
    private function issue(string $code, QueueItem $item, ?string $sapKey = null, ?float $crmTotal = null, ?float $sapTotal = null, ?string $detail = null): array
    {
        return [
            'code' => $code, 'doc_type' => $item->doc_type->value, 'queue_item_id' => $item->id, 'crm_uuid' => $item->uuid,
            'sap_key' => $sapKey ?? $item->sap_key, 'crm_total' => $crmTotal, 'sap_total' => $sapTotal, 'detail' => $detail,
        ];
    }
}
