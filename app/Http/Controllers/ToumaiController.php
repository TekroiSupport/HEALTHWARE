<?php

namespace App\Http\Controllers;

use App\Domain\Identity\Role;
use App\Domain\Lookups\LookupList;
use App\Domain\Toumai\ToumaiRules;
use App\Models\Lookup;
use App\Models\ToumaiCase;
use App\Models\ToumaiInstrument;
use App\Models\ToumaiProgramme;
use App\Models\User;
use App\Services\Toumai;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Toumai programme screens (docs/SPEC.md section 23.5).
 */
class ToumaiController extends Controller
{
    public function __construct(private readonly Toumai $toumai) {}

    public function index(Request $request): Response
    {
        $programmes = ToumaiProgramme::query()->visibleTo($request->user())
            ->with(['account.cluster.region', 'owner:id,name', 'cae:id,name', 'opportunity:id,title', 'instruments' => fn ($q) => $q->withCount('cases')])
            ->withCount(['cases', 'cases as cases_month' => fn ($q) => $q->where('done_on', '>=', now()->startOfMonth()->toDateString())])
            ->orderBy('step')->limit(300)->get();

        return Inertia::render('Toumai/Index', [
            'programmes' => $programmes->map(fn (ToumaiProgramme $p) => [
                'id' => $p->id, 'ref' => $p->reference(), 'opportunity' => $p->opportunity->title,
                'site' => $p->account->name, 'place' => $p->account->city.' · '.$p->account->cluster->region->name,
                'owner' => $p->owner?->name, 'cae' => $p->cae?->name, 'step' => $p->step, 'stepLabel' => ToumaiRules::label($p->step),
                'cases' => $p->step === ToumaiRules::LIVE ? "{$p->cases_month} cases this month" : ($p->committed_cases ? "{$p->committed_cases} committed / month" : '—'),
                'nearEnd' => $p->instruments->filter(fn ($i) => ToumaiRules::instrument($i->max_uses, $i->cases_count)['warn'])->count(),
            ])->values(),
            'steps' => array_map(fn ($c, $n) => "{$c} {$n}", array_keys(ToumaiRules::STEPS), ToumaiRules::STEPS),
        ]);
    }

    public function show(Request $request, int $programme): Response
    {
        $user = $request->user();
        $p = $this->visible($request, $programme)->load(['account.cluster.region', 'owner:id,name', 'cae:id,name', 'opportunity:id,title', 'steps.by:id,name',
            'instruments' => fn ($q) => $q->withCount('cases'), 'cases' => fn ($q) => $q->with(['instruments:id,name', 'by:id,name'])->limit(100)]);
        $mayWork = $this->toumai->mayWork($user, $p);
        $survey = Lookup::options(LookupList::ToumaiSurveyItem);

        return Inertia::render('Toumai/Show', [
            'programme' => [
                'id' => $p->id, 'ref' => $p->reference(), 'site' => $p->account->name, 'place' => $p->account->city.' · '.$p->account->cluster->region->name,
                'opportunity' => ['id' => $p->opportunity->id, 'title' => $p->opportunity->title],
                'owner' => $p->owner?->name, 'cae' => $p->cae?->name, 'caeId' => $p->cae_id, 'step' => $p->step, 'stepLabel' => ToumaiRules::label($p->step),
                'liveOn' => $p->live_on?->format('d M Y'),
                'survey' => $p->survey ?? [], 'firstCaseOn' => $p->first_case_on?->toDateString(),
                'surgeonsTrained' => (int) $p->surgeons_trained, 'theatreTrained' => (int) $p->theatre_trained, 'committedCases' => $p->committed_cases,
                'steps' => collect(ToumaiRules::STEPS)->map(function ($name, $code) use ($p) {
                    $done = $p->steps->firstWhere('step', $code);

                    return ['code' => $code, 'name' => $name, 'status' => $done ? 'Done' : ($p->step === $code ? 'In progress' : 'Not started'),
                        'on' => $done?->done_on->format('d M Y'), 'by' => $done?->by?->name, 'note' => $done?->note];
                })->values(),
                'missing' => $p->step === ToumaiRules::LIVE ? [] : ToumaiRules::missing($p->step, $this->toumai->facts($p)),
                'instruments' => $p->instruments->map(fn (ToumaiInstrument $i) => ['id' => $i->id, 'name' => $i->name, 'serial' => $i->serial,
                    'maxUses' => $i->max_uses, 'used' => $i->cases_count, ...ToumaiRules::instrument($i->max_uses, $i->cases_count)])->values(),
                'cases' => $p->cases->map(fn (ToumaiCase $c) => ['id' => $c->id, 'on' => $c->done_on->format('d M Y'), 'surgeon' => $c->surgeon, 'procedure' => $c->procedure,
                    'remarks' => $c->remarks, 'instruments' => $c->instruments->pluck('name')->all(), 'by' => $c->by?->name])->values(),
            ],
            'surveyItems' => $survey,
            'canWork' => $mayWork,
            'engineers' => $mayWork && $user->role !== Role::ClinicalApps ? User::where('company', $user->company)->where('role', Role::ClinicalApps->value)->where('active', true)
                ->orderBy('name')->limit(200)->get(['id', 'name']) : [],
        ]);
    }

    public function cae(Request $request, int $programme): RedirectResponse
    {
        $data = $request->validate(['cae_id' => ['required', 'integer']]);
        $this->toumai->assignCae($request->user(), $this->visible($request, $programme), (int) $data['cae_id']);

        return back()->with('status', 'Clinical Apps engineer assigned.');
    }

    public function site(Request $request, int $programme): RedirectResponse
    {
        $codes = array_column(Lookup::options(LookupList::ToumaiSurveyItem), 'code');
        $data = $request->validate([
            'survey' => ['array'],
            'survey.*' => [Rule::in(['OK', 'PENDING', 'ACTION'])],
            'first_case_on' => ['nullable', 'date_format:Y-m-d'],
            'surgeons_trained' => ['required', 'integer', 'min:0', 'max:500'],
            'theatre_trained' => ['required', 'integer', 'min:0', 'max:500'],
            'committed_cases' => ['nullable', 'integer', 'min:0', 'max:1000'],
        ]);
        $data['survey'] = array_intersect_key($data['survey'] ?? [], array_flip($codes));
        $this->toumai->saveSite($request->user(), $this->visible($request, $programme), $data);

        return back()->with('status', 'Saved.');
    }

    public function step(Request $request, int $programme): RedirectResponse
    {
        $data = $request->validate(['note' => ['nullable', 'string', 'max:500']]);
        $p = $this->visible($request, $programme);
        $done = ToumaiRules::label($p->step);
        $this->toumai->completeStep($request->user(), $p, $data['note'] ?? null);

        return back()->with('status', "{$done} done.");
    }

    public function instrument(Request $request, int $programme): RedirectResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:120'], 'serial' => ['nullable', 'string', 'max:50'], 'max_uses' => ['required', 'integer', 'min:1', 'max:1000']],
            [], ['max_uses' => 'uses']);
        $this->toumai->addInstrument($request->user(), $this->visible($request, $programme), $data['name'], $data['serial'] ?? null, (int) $data['max_uses']);

        return back()->with('status', 'Instrument added.');
    }

    public function case(Request $request, int $programme): RedirectResponse
    {
        $data = $request->validate([
            'done_on' => ['required', 'date_format:Y-m-d'],
            'surgeon' => ['required', 'string', 'max:120'],
            'procedure' => ['required', 'string', 'max:150'],
            'remarks' => ['nullable', 'string', 'max:500'],
            'instruments' => ['array', 'max:30'],
            'instruments.*' => ['integer'],
        ]);
        $this->toumai->logCase($request->user(), $this->visible($request, $programme), $data['done_on'], $data['surgeon'], $data['procedure'], $data['remarks'] ?? null,
            array_map('intval', $data['instruments'] ?? []));

        return back()->with('status', 'Case logged.');
    }

    private function visible(Request $request, int $id): ToumaiProgramme
    {
        return ToumaiProgramme::query()->visibleTo($request->user())->findOrFail($id);
    }
}
