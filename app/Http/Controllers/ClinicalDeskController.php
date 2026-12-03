<?php

namespace App\Http\Controllers;

use App\Domain\Clinical\ClinicalRules;
use App\Domain\Identity\Role;
use App\Domain\Lookups\LookupList;
use App\Models\Account;
use App\Models\CaeSkill;
use App\Models\CaeTraining;
use App\Models\EquipmentUsage;
use App\Models\Lookup;
use App\Models\Principal;
use App\Models\User;
use App\Services\ClinicalDesk;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * My clinical desk (docs/SPEC.md section 23.7; prototype "My clinical desk"): a Clinical Apps
 * engineer's calendar, skills and training, post-installation visits, utilisation and Toumai
 * sites. Their RM and the NSM may look at an engineer's desk.
 */
class ClinicalDeskController extends Controller
{
    public function __construct(private readonly ClinicalDesk $desk) {}

    public function index(Request $request): Response
    {
        $viewer = $request->user();
        $engineer = $this->engineer($request);
        $today = now()->toDateString();
        $tab = in_array($request->query('tab'), ['calendar', 'skills', 'post', 'util', 'toumai'], true) ? $request->query('tab') : 'calendar';
        $units = $this->desk->units($engineer, $today);
        $post = $this->desk->postInstall($units, $today);
        $util = $this->desk->utilisation($units, $today);
        $months = (int) config('crm.training_refresher_months');

        return Inertia::render('Clinical/Desk', [
            'engineer' => ['id' => $engineer->id, 'name' => $engineer->name, 'clusters' => $engineer->clusters()->pluck('name')->join(', ')],
            'self' => $engineer->id === $viewer->id,
            'tab' => $tab,
            'kpis' => $this->desk->kpis($engineer, $today, $post, $util),
            'calendar' => $this->desk->calendar($engineer, $today, array_column(Lookup::options(LookupList::ClinicalPurpose), 'label', 'code')),
            'skills' => CaeSkill::where('user_id', $engineer->id)->with('principal:id,name')->get()->sortBy('principal.name')->values()
                ->map(fn (CaeSkill $s) => ['id' => $s->id, 'principalId' => $s->principal_id, 'principal' => $s->principal->name, 'level' => $s->level,
                    'levelLabel' => ClinicalRules::LEVELS[$s->level] ?? $s->level, 'note' => $s->note]),
            'trainings' => CaeTraining::where('user_id', $engineer->id)->with(['account:id,name', 'principal:id,name'])->orderByDesc('trained_on')->limit(100)->get()
                ->map(fn (CaeTraining $t) => ['id' => $t->id, 'site' => $t->account->name, 'principal' => $t->principal?->name, 'topic' => $t->topic,
                    'date' => $t->trained_on->format('d M Y'), 'status' => $t->status, 'statusLabel' => ClinicalRules::trainingStatus($t->status, $t->trained_on->toDateString(), $months, now()->toDateString()),
                    'trainees' => $t->trainees, 'certificates' => $t->certificates, 'remarks' => $t->remarks]),
            'post' => $post,
            'util' => $util,
            'toumai' => $this->desk->toumai($engineer),
            'sapError' => $this->desk->sapError,
            'options' => ['principals' => Principal::orderBy('name')->get(['id', 'name']), 'levels' => collect(ClinicalRules::LEVELS)->map(fn ($l, $k) => ['value' => $k, 'label' => $l])->values(),
                'lastMonth' => now()->subMonthNoOverflow()->format('Y-m'), 'lastMonthLabel' => now()->subMonthNoOverflow()->format('M Y'), 'refresherMonths' => $months,
                'postDays' => implode(', ', (array) config('crm.post_install_visit_days'))],
        ]);
    }

    public function skill(Request $request): RedirectResponse
    {
        $me = $this->mustBeEngineer($request);
        $data = $request->validate(['principal_id' => ['required', 'integer', Rule::exists('principals', 'id')], 'level' => ['nullable', Rule::in(array_keys(ClinicalRules::LEVELS))],
            'note' => ['nullable', 'string', 'max:120']]);
        if (empty($data['level'])) {
            CaeSkill::where(['user_id' => $me->id, 'principal_id' => $data['principal_id']])->delete();

            return back()->with('status', 'Skill removed.');
        }
        CaeSkill::updateOrCreate(['user_id' => $me->id, 'principal_id' => $data['principal_id']], ['level' => $data['level'], 'note' => $data['note'] ?? null]);

        return back()->with('status', 'Skill saved.');
    }

    public function storeTraining(Request $request): RedirectResponse
    {
        $me = $this->mustBeEngineer($request);
        $data = $this->trainingData($request);
        abort_unless(Account::query()->visibleTo($me)->whereKey($data['account_id'])->exists(), 404);
        CaeTraining::create([...$data, 'user_id' => $me->id]);

        return back()->with('status', 'Training recorded.');
    }

    public function updateTraining(Request $request, int $training): RedirectResponse
    {
        $me = $this->mustBeEngineer($request);
        $t = CaeTraining::where('user_id', $me->id)->findOrFail($training);
        $data = $request->validate(['status' => ['required', 'in:SCHEDULED,COMPLETED'], 'trained_on' => ['required', 'date'], 'trainees' => ['nullable', 'integer', 'min:1', 'max:500'],
            'certificates' => ['boolean'], 'remarks' => ['nullable', 'string', 'max:500']]);
        if ($data['status'] === 'COMPLETED' && $data['trained_on'] > now()->toDateString()) {
            return back()->withErrors(['trained_on' => 'A training done cannot be in the future.']);
        }
        if ($data['status'] === 'COMPLETED' && empty($data['trainees'])) {
            return back()->withErrors(['trainees' => 'How many people were trained?']);
        }
        $t->update($data);

        return back()->with('status', 'Training saved.');
    }

    /** What a unit is expected to do a month, and what it did: the engineer whose clusters it is in. */
    public function usage(Request $request, int $card): RedirectResponse
    {
        $me = $this->mustBeEngineer($request);
        abort_unless($this->desk->units($me, now()->toDateString())->contains('sapCard', $card), 404);
        $data = $request->validate(['expected' => ['nullable', 'integer', 'min:1', 'max:5000'], 'month' => ['nullable', 'date_format:Y-m', 'before_or_equal:'.now()->format('Y-m')],
            'cases' => ['nullable', 'required_with:month', 'integer', 'min:0', 'max:5000']]);
        if (! empty($data['expected'])) {
            DB::table('equipment_expectations')->updateOrInsert(['sap_card' => $card], ['expected_cases_per_month' => $data['expected'], 'set_by' => $me->id, 'updated_at' => now(), 'created_at' => now()]);
        }
        if (! empty($data['month'])) {
            EquipmentUsage::updateOrCreate(['sap_card' => $card, 'month' => $data['month']], ['cases' => $data['cases'], 'logged_by' => $me->id]);
        }

        return back()->with('status', 'Utilisation saved.');
    }

    /**
     * @return array<string, mixed>
     */
    private function trainingData(Request $request): array
    {
        $data = $request->validate([
            'account_id' => ['required', 'integer'], 'principal_id' => ['nullable', 'integer', Rule::exists('principals', 'id')],
            'topic' => ['required', 'string', 'max:150'], 'trained_on' => ['required', 'date'], 'status' => ['required', 'in:SCHEDULED,COMPLETED'],
            'trainees' => ['nullable', 'integer', 'min:1', 'max:500'], 'certificates' => ['boolean'], 'remarks' => ['nullable', 'string', 'max:500'],
        ], ['account_id.required' => 'Choose the site.', 'topic.required' => 'Say what the training was.']);
        if ($data['status'] === 'COMPLETED' && $data['trained_on'] > now()->toDateString()) {
            throw ValidationException::withMessages(['trained_on' => 'A training done cannot be in the future.']);
        }

        return $data;
    }

    /** The engineer whose desk this is: yourself, or for an RM or the NSM, an engineer in their team. */
    private function engineer(Request $request): User
    {
        $viewer = $request->user();
        if ($viewer->role === Role::ClinicalApps && ! $request->filled('engineer')) {
            return $viewer;
        }
        abort_unless(in_array($viewer->role, [Role::Rm, Role::Nsm, Role::ClinicalApps], true), 403);
        $e = User::where('company', $viewer->company)->where('role', Role::ClinicalApps)->findOrFail($request->integer('engineer') ?: $viewer->id);
        abort_unless($e->id === $viewer->id || $viewer->dataScope()->allowsOwner($e->id), 404);

        return $e;
    }

    private function mustBeEngineer(Request $request): User
    {
        abort_unless($request->user()->role === Role::ClinicalApps, 403, 'Only the engineer keeps their desk.');

        return $request->user();
    }
}
