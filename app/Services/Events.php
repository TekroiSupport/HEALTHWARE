<?php

namespace App\Services;

use App\Domain\Events\BulkLeadRow;
use App\Domain\Events\EventReport;
use App\Domain\Leads\LeadStatus;
use App\Domain\Lookups\LookupList;
use App\Domain\Quotations\QuoteWorkflow;
use App\Models\Event;
use App\Models\Lead;
use App\Models\LeadUpload;
use App\Models\Lookup;
use App\Models\Opportunity;
use App\Models\QuoteVersion;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/**
 * Marketing events: leads uploaded after an event, and the event report (docs/SPEC.md section 7.2).
 */
final class Events
{
    public const MAX_ROWS = 2000;

    public function __construct(private readonly Leads $leads, private readonly Territory $territory) {}

    /**
     * Save the good rows of a lead file as leads of the event; return the rest with reasons.
     *
     * - A person already in the CRM or SAP (same mobile or email), or twice in the file, is rejected.
     * - A hospital that is clearly one account in the same city is linked to it.
     * - A row whose PIN and city are in no cluster is saved for the Sales Ops queue.
     */
    public function upload(User $by, Event $event, UploadedFile $file, string $source): LeadUpload
    {
        $handle = fopen($file->getRealPath(), 'r');
        $header = array_map(fn ($h) => strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $h))), fgetcsv($handle, escape: '') ?: []);
        if (($problems = BulkLeadRow::headerProblems($header)) !== []) {
            fclose($handle);
            throw ValidationException::withMessages(['file' => implode(' ', $problems)]);
        }

        $lists = [
            'specialty' => collect(Lookup::options(LookupList::Specialty))->pluck('label', 'code')->all(),
            'product' => collect(Lookup::options(LookupList::ProductCategory))->pluck('label', 'code')->all(),
        ];
        $resolver = $this->territory->resolver();
        $rows = [];
        $line = 1;
        while (($r = fgetcsv($handle, escape: '')) !== false) {
            $line++;
            if (array_filter($r, fn ($v) => trim((string) $v) !== '') === []) {
                continue;
            }
            if (count($rows) >= self::MAX_ROWS) {
                fclose($handle);
                throw ValidationException::withMessages(['file' => 'A file has at most '.self::MAX_ROWS.' rows: split it.']);
            }
            $rows[$line] = array_combine($header, array_pad(array_slice($r, 0, count($header)), count($header), ''));
        }
        fclose($handle);

        $rejections = [];
        $saved = $unrouted = 0;
        $seen = [];
        foreach ($rows as $line => $row) {
            $checked = BulkLeadRow::check($row, $lists);
            $name = trim((string) ($row['contact_name'] ?? ''));
            if ($checked['data'] === null) {
                $rejections[] = ['line' => $line, 'name' => $name, 'reasons' => $checked['problems']];

                continue;
            }
            $d = $checked['data'];

            $keys = array_filter([$d['mobile'], $d['email']]);
            $again = array_values(array_intersect_key($seen, array_flip($keys)));
            if ($again !== []) {
                $rejections[] = ['line' => $line, 'name' => $name, 'reasons' => ["Same mobile or email as line {$again[0]} of this file."]];

                continue;
            }
            foreach ($keys as $k) {
                $seen[$k] = $line;
            }
            $dupes = $this->leads->possibleDuplicates($by->company, $d['mobile'], $d['email']);
            if ($dupes !== []) {
                $rejections[] = ['line' => $line, 'name' => $name, 'reasons' => array_map(fn ($x) => "Already known: {$x['name']} ({$x['detail']}).", array_slice($dupes, 0, 2))];

                continue;
            }

            $hospital = $this->leads->hospitalMatches($by->company, $d['hospital_name'], $d['city']);
            $accountId = count($hospital) === 1 && $hospital[0]['exact'] ? $hospital[0]['accountId'] : null;
            $cluster = $resolver->resolve($d['pin'], $d['city'])['cluster'];

            $this->leads->create($by, [
                ...$d,
                'hospital_name' => $accountId === null ? ($d['hospital_name'] ?? $d['city']) : null,
                'account_id' => $accountId,
                'cluster_id' => $cluster,
                'source' => $source,
                'event_id' => $event->id,
            ]);
            $saved++;
            $unrouted += $cluster === null ? 1 : 0;
        }

        return LeadUpload::create([
            'event_id' => $event->id, 'file_name' => mb_substr($file->getClientOriginalName(), 0, 200),
            'rows' => count($rows), 'saved' => $saved, 'unrouted' => $unrouted, 'rejected' => count($rejections),
            'rejections' => $rejections, 'uploaded_by' => $by->id,
        ]);
    }

    /**
     * Leads assigned and qualified, opportunities, quotations, orders won and lost, value,
     * and cost per lead and per order (section 7.2; report R17).
     *
     * @return array<string, mixed>
     */
    public function report(Event $event): array
    {
        $leads = Lead::where('event_id', $event->id);
        $opps = Opportunity::where('event_id', $event->id);
        $leadCount = (clone $leads)->count();
        $won = (clone $opps)->where('stage', 'F');

        $r = [
            'leads' => $leadCount,
            'assigned' => (clone $leads)->whereNotNull('owner_id')->count(),
            'qualified' => (clone $leads)->whereIn('status', [LeadStatus::Qualified->value, LeadStatus::Converted->value])->count(),
            'unrouted' => (clone $leads)->whereNull('cluster_id')->count(),
            'opportunities' => (clone $opps)->count(),
            'pipeline' => (float) (clone $opps)->whereIn('stage', ['A', 'B', 'C', 'D'])->sum('expected_value'),
            'quotations' => QuoteVersion::whereIn('opportunity_id', (clone $opps)->select('id'))
                ->whereIn('status', [QuoteWorkflow::ISSUED, QuoteWorkflow::ACCEPTED, QuoteWorkflow::SUPERSEDED])->count(),
            'won' => (clone $won)->count(),
            'wonValue' => (float) (clone $won)->sum('expected_value'),
            'lost' => (clone $opps)->where('stage', 'E')->count(),
        ];

        return [...$r, ...EventReport::costs($event->cost === null ? null : (float) $event->cost, $leadCount, $r['won'])];
    }

    public static function mayManage(User $user): bool
    {
        return in_array($user->role->value, ['MKT', 'RM', 'NSM', 'SUPPORT'], true);
    }
}
