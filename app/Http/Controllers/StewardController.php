<?php

namespace App\Http\Controllers;

use App\Domain\Steward\RecordMerge;
use App\Models\Account;
use App\Models\Doctor;
use App\Services\Steward;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The steward queue (docs/SPEC.md section 23.5; prototype Universe "Steward queue"): possible
 * duplicate hospitals and doctors, merged keeping their history, or marked different.
 */
class StewardController extends Controller
{
    private const SHOWN = 100;

    public function index(Request $request, Steward $steward): Response
    {
        abort_unless(Steward::may($request->user()), 403);
        $kind = $request->query('kind') === 'doctor' ? 'doctor' : 'account';
        $company = $request->user()->company;
        $pairs = $steward->pairs($kind, $company);
        $shown = array_slice($pairs, 0, self::SHOWN);
        $ids = array_unique(array_merge(array_column($shown, 'a'), array_column($shown, 'b')));
        $cards = $kind === 'account' ? $this->accounts($ids) : $this->doctors($ids);

        return Inertia::render('Steward/Index', [
            'kind' => $kind,
            'total' => count($pairs),
            'pairs' => array_map(fn ($p) => ['a' => $cards[$p['a']], 'b' => $cards[$p['b']], 'reasons' => $p['reasons']], $shown),
            'recent' => DB::table('record_merges as m')->join('users as u', 'u.id', '=', 'm.merged_by')->where('m.company', $company)->where('m.kind', $kind)
                ->orderByDesc('m.id')->limit(10)->get(['m.kept_id', 'm.merged_name', 'm.created_at', 'u.name as by'])
                ->map(fn ($m) => ['keptId' => $m->kept_id, 'merged' => $m->merged_name, 'by' => $m->by, 'at' => date('j M Y', strtotime($m->created_at))]),
        ]);
    }

    public function merge(Request $request, Steward $steward): RedirectResponse
    {
        abort_unless(Steward::may($request->user()), 403);
        $data = $request->validate([
            'kind' => ['required', Rule::in(array_keys(RecordMerge::KINDS))], 'kept' => ['required', 'integer'], 'merged' => ['required', 'integer'],
            'reason' => ['nullable', 'string', 'max:250'],
        ]);
        $steward->merge($request->user(), $data['kind'], (int) $data['kept'], (int) $data['merged'], $data['reason'] ?? null);

        return back()->with('status', 'Merged. Everything linked to the other record is now on the one kept.');
    }

    public function dismiss(Request $request, Steward $steward): RedirectResponse
    {
        abort_unless(Steward::may($request->user()), 403);
        $data = $request->validate(['kind' => ['required', Rule::in(array_keys(RecordMerge::KINDS))], 'a' => ['required', 'integer'], 'b' => ['required', 'integer']]);
        $steward->dismiss($request->user(), $data['kind'], (int) $data['a'], (int) $data['b']);

        return back()->with('status', 'Marked as different: not offered again.');
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, array<string, mixed>>
     */
    private function accounts(array $ids): array
    {
        return Account::whereIn('id', $ids)->with('owner:id,name')->withCount(['opportunities', 'doctors'])->get()->mapWithKeys(fn (Account $a) => [$a->id => [
            'id' => $a->id, 'name' => $a->name, 'href' => "/accounts/{$a->id}",
            'lines' => array_values(array_filter([
                trim("{$a->city}".($a->area ? ", {$a->area}" : '')),
                $a->sap_card_code ? "Customer in SAP · {$a->sap_card_code}" : ($a->verified_at === null && $a->source !== 'CRM' ? 'Bought list, not verified' : null),
                $a->gstin ? "GSTIN {$a->gstin}" : null,
                $a->phone,
                self::count($a->opportunities_count, 'opportunity', 'opportunities').' · '.self::count($a->doctors_count, 'doctor', 'doctors').($a->owner ? " · owner {$a->owner->name}" : ''),
                'Added '.$a->created_at->format('j M Y'),
            ])),
        ]])->all();
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, array<string, mixed>>
     */
    private function doctors(array $ids): array
    {
        return Doctor::whereIn('id', $ids)->with('accounts:id,name')->withCount('opportunities')->get()->mapWithKeys(fn (Doctor $d) => [$d->id => [
            'id' => $d->id, 'name' => $d->name, 'href' => "/doctors/{$d->id}",
            'lines' => array_values(array_filter([
                $d->accounts->pluck('name')->implode(' · ') ?: 'No hospital',
                $d->mobile, $d->email,
                self::count($d->opportunities_count, 'opportunity', 'opportunities'),
                'Added '.$d->created_at->format('j M Y'),
            ])),
        ]])->all();
    }

    private static function count(int $n, string $one, string $many): string
    {
        return $n.' '.($n === 1 ? $one : $many);
    }
}
