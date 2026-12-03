<?php

namespace App\Services;

use App\Domain\Activities\ActivityRules;
use App\Domain\Clinical\ClinicalRules;
use App\Domain\Demos\DemoFlow;
use App\Domain\Toumai\ToumaiRules;
use App\Models\Account;
use App\Models\Activity;
use App\Models\CaeTraining;
use App\Models\Demo;
use App\Models\EquipmentUsage;
use App\Models\Installation;
use App\Models\ToumaiProgramme;
use App\Models\User;
use App\Sap\SapInstalledBase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * What the Clinical Apps engineer's desk shows (docs/SPEC.md section 23.7; prototype "My clinical
 * desk"): the calendar, skills and training, post-installation visits, utilisation and Toumai.
 */
final class ClinicalDesk
{
    /** Set when SAP could not be read: the desk then says so rather than showing nothing. */
    public ?string $sapError = null;

    public function __construct(private readonly SapInstalledBase $sap) {}

    /**
     * Installed capital equipment at customers in the engineer's clusters, from SAP's equipment
     * cards. The date is the CRM's installation report when there is one, else SAP's delivery date.
     *
     * @return Collection<int, array{sapCard: int, account: Account, name: string, serial: string, date: string, dateFrom: string}>
     */
    public function units(User $engineer, string $today): Collection
    {
        $accounts = Account::whereIn('cluster_id', $engineer->clusters()->pluck('clusters.id'))->whereNotNull('sap_card_code')
            ->limit(2000)->get(['id', 'name', 'city', 'sap_card_code'])->keyBy('sap_card_code');
        $since = Carbon::parse($today)->subMonths((int) config('crm.clinical_installed_months'))->toDateString();
        try {
            $cards = $this->sap->equipment($accounts->keys()->map(fn ($k) => (string) $k)->values()->all(), $since);
        } catch (Throwable) {
            $this->sapError = 'SAP could not be read just now, so the installed base is not shown.';

            return collect();
        }
        $installed = Installation::whereIn('sap_card', array_column($cards, 'sapCard'))->pluck('installed_on', 'sap_card');

        return collect($cards)->filter(fn ($c) => $accounts->has($c['customer']) && ($installed->has($c['sapCard']) || $c['delivered'] !== null))
            ->map(fn ($c) => ['sapCard' => $c['sapCard'], 'account' => $accounts[$c['customer']], 'name' => $c['name'], 'serial' => $c['serial'],
                'date' => $installed->has($c['sapCard']) ? Carbon::parse($installed[$c['sapCard']])->toDateString() : $c['delivered'],
                'dateFrom' => $installed->has($c['sapCard']) ? 'installed' : 'delivered'])->values();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function postInstall(Collection $units, string $today): array
    {
        $days = array_map('intval', (array) config('crm.post_install_visit_days'));

        return $units->map(function ($u) use ($today, $days) {
            $visits = Activity::where('account_id', $u['account']->id)->where('visit_purpose', 'POST_INSTALL')->where('status', ActivityRules::COMPLETED)
                ->where('starts_at', '>=', $u['date'].' 00:00:00')->orderBy('starts_at')->limit(20)->pluck('starts_at')->map(fn ($d) => Carbon::parse($d)->toDateString())->all();
            $s = ClinicalRules::postInstall($u['date'], $visits, $today, $days);

            return ['card' => $u['sapCard'], 'site' => $u['account']->name, 'accountId' => $u['account']->id, 'item' => $u['name'], 'serial' => $u['serial'],
                'date' => Carbon::parse($u['date'])->format('d M Y'), 'dateFrom' => $u['dateFrom'], 'done' => $s['done'], 'owed' => $s['owed'],
                'next' => $s['next'] ? Carbon::parse($s['next'])->format('d M Y') : null, 'overdue' => $s['overdue'], 'daysLate' => $s['daysLate']];
        })->filter(fn ($r) => $r['done'] < $r['owed'])->sortByDesc(fn ($r) => [$r['overdue'] ? 1 : 0, $r['daysLate']])->values()->all();
    }

    /**
     * Cases last month against expected, per installed unit.
     *
     * @return list<array<string, mixed>>
     */
    public function utilisation(Collection $units, string $today): array
    {
        $last = Carbon::parse($today)->subMonthNoOverflow()->format('Y-m');
        $now = Carbon::parse($today)->format('Y-m');
        $cards = $units->pluck('sapCard');
        $usage = EquipmentUsage::whereIn('sap_card', $cards)->whereIn('month', [$last, $now])->get()->groupBy('sap_card');
        $expected = DB::table('equipment_expectations')->whereIn('sap_card', $cards)->pluck('expected_cases_per_month', 'sap_card');

        return $units->map(function ($u) use ($usage, $expected, $last, $now) {
            $m = $usage->get($u['sapCard'], collect())->keyBy('month');
            $actual = $m->has($last) ? (int) $m[$last]->cases : null;
            $exp = isset($expected[$u['sapCard']]) ? (int) $expected[$u['sapCard']] : null;
            $r = ClinicalRules::utilisation($actual, $exp);

            return ['card' => $u['sapCard'], 'site' => $u['account']->name, 'item' => $u['name'], 'serial' => $u['serial'],
                'expected' => $exp, 'lastMonth' => $actual, 'thisMonth' => $m->has($now) ? (int) $m[$now]->cases : null, 'percent' => $r['percent'], 'low' => $r['low']];
        })->sortByDesc(fn ($r) => [$r['low'] ? 1 : 0, $r['expected'] === null ? 0 : 1, -($r['percent'] ?? 1000)])->values()->all();
    }

    /**
     * Clinical visits and assigned demos from three days ago to ten days ahead.
     *
     * @return list<array<string, mixed>>
     */
    public function calendar(User $engineer, string $today, array $purposeLabels): array
    {
        $from = Carbon::parse($today)->subDays(3)->startOfDay();
        $to = Carbon::parse($today)->addDays(10)->endOfDay();
        $visits = Activity::where('owner_id', $engineer->id)->whereBetween('starts_at', [$from, $to])->whereIn('status', [ActivityRules::PLANNED, ActivityRules::COMPLETED])
            ->with('account:id,name')->orderBy('starts_at')->limit(100)->get()
            ->map(fn (Activity $a) => ['kind' => 'visit', 'at' => $a->starts_at->toDateTimeString(), 'when' => $a->starts_at->format('D j M, H:i'), 'site' => $a->account?->name ?? $a->about(),
                'what' => $purposeLabels[$a->visit_purpose] ?? $a->subject, 'state' => $a->status === ActivityRules::COMPLETED ? 'done' : ($a->starts_at->lt(Carbon::parse($today)) ? 'missed' : 'planned'),
                'href' => "/activities/{$a->id}"]);
        $demos = Demo::where('cae_id', $engineer->id)->whereNotIn('status', [DemoFlow::REJECTED, DemoFlow::CANCELLED])
            ->where('starts_on', '<=', $to->toDateString())->where('ends_on', '>=', $from->toDateString())->with('account:id,name')->limit(50)->get()
            ->map(fn (Demo $d) => ['kind' => 'demo', 'at' => $d->starts_on->toDateString().' 00:00:00', 'when' => $d->starts_on->format('D j M').' – '.$d->ends_on->format('j M'),
                'site' => $d->account->name, 'what' => 'Demo support · '.($d->demo_no ?? 'request').' · '.DemoFlow::label($d->status), 'state' => 'demo', 'href' => "/demos/{$d->id}"]);

        return $visits->concat($demos)->sortBy('at')->values()->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function kpis(User $engineer, string $today, array $post, array $util): array
    {
        $month = Carbon::parse($today);
        $demos = Demo::where('cae_id', $engineer->id)->whereNotIn('status', [DemoFlow::REJECTED, DemoFlow::CANCELLED])
            ->whereBetween('starts_on', [$month->copy()->startOfMonth()->toDateString(), $month->copy()->endOfMonth()->toDateString()])->get(['id', 'status']);
        $trainings = CaeTraining::where('user_id', $engineer->id)->get(['status', 'trained_on']);
        $months = (int) config('crm.training_refresher_months');
        $due = $trainings->filter(fn ($t) => in_array(ClinicalRules::trainingStatus($t->status, $t->trained_on->toDateString(), $months, $today), ['Refresher due', 'Overdue'], true))->count();

        return [
            ['label' => 'Demos this month', 'value' => $demos->count(), 'sub' => $demos->where('status', DemoFlow::REQUESTED)->count().' awaiting approval'],
            ['label' => 'Trainings', 'value' => $trainings->count(), 'sub' => $due.' '.($due === 1 ? 'refresher or follow-up' : 'refreshers or follow-ups').' due', 'warn' => $due > 0],
            ['label' => 'Post-install visits', 'value' => collect($post)->where('overdue', true)->count().' overdue', 'sub' => count($post).' '.(count($post) === 1 ? 'site' : 'sites').' tracked', 'bad' => collect($post)->contains('overdue', true)],
            ['label' => 'Low utilisation', 'value' => collect($util)->where('low', true)->count(), 'sub' => 'sites under '.ClinicalRules::LOW_UTILISATION.'% of expected cases', 'bad' => collect($util)->contains('low', true)],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function toumai(User $engineer): array
    {
        return ToumaiProgramme::where('cae_id', $engineer->id)->with('account:id,name')->orderBy('id')->limit(50)->get()
            ->map(fn (ToumaiProgramme $p) => ['id' => $p->id, 'site' => $p->account->name, 'step' => ToumaiRules::label($p->step)])->all();
    }
}
