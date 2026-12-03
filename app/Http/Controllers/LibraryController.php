<?php

namespace App\Http\Controllers;

use App\Domain\Library\LibraryAccess;
use App\Domain\Lookups\LookupList;
use App\Models\Doctor;
use App\Models\LibraryItem;
use App\Models\LibraryShare;
use App\Models\LibraryVersion;
use App\Models\Lookup;
use App\Models\Principal;
use App\Models\User;
use App\Services\Library;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The Library (docs/SPEC.md section 23.6; prototype "Library"): items by type and principal,
 * pinned for offline use, opened, kept up to date, and shared with doctors who consent.
 */
class LibraryController extends Controller
{
    private const PAGE = 30;

    public function __construct(private readonly Library $library) {}

    public function index(Request $request): Response
    {
        $user = $request->user();
        $types = $this->labels(LookupList::LibraryType);
        $type = in_array($request->query('type'), LibraryAccess::typesFor($user->role), true) ? $request->query('type') : null;
        $q = trim((string) $request->query('q', ''));
        $principal = $request->integer('principal') ?: null;
        $limit = min(300, max(self::PAGE, $request->integer('limit') ?: self::PAGE));
        $pins = DB::table('library_pins')->where('user_id', $user->id)->pluck('library_item_id')->all();

        $base = LibraryItem::query()->visibleTo($user);
        $filtered = (clone $base)
            ->when($type, fn (Builder $b) => $b->where('type', $type))
            ->when($principal, fn (Builder $b) => $b->where('principal_id', $principal))
            ->when($q !== '', fn (Builder $b) => $b->where('title', 'like', '%'.addcslashes($q, '%_\\').'%'));
        $total = (clone $filtered)->count();
        $items = $filtered->with(['current', 'principal:id,name'])->withCount('downloads')
            ->orderByRaw('CASE WHEN EXISTS (SELECT 1 FROM library_pins p WHERE p.library_item_id = library_items.id AND p.user_id = ?) THEN 0 ELSE 1 END', [$user->id])
            ->orderByDesc('updated_at')->limit($limit)->get();
        $counts = (clone $base)->selectRaw('type, COUNT(*) AS n')->groupBy('type')->pluck('n', 'type');

        return Inertia::render('Library/Index', [
            'items' => $items->map(fn (LibraryItem $i) => $this->row($i, $types, in_array($i->id, $pins, true))),
            'total' => $total,
            'more' => $total > $items->count(),
            'chips' => collect(LibraryAccess::typesFor($user->role))->filter(fn ($t) => ($counts[$t] ?? 0) > 0)
                ->map(fn ($t) => ['code' => $t, 'label' => $types[$t] ?? $t, 'count' => (int) $counts[$t]])->values(),
            'filters' => ['type' => $type, 'q' => $q, 'principal' => $principal, 'limit' => $limit],
            // what the phone keeps for offline use: every pinned item the user still sees, at its current version
            'pins' => (clone $base)->whereIn('library_items.id', $pins)->whereNotNull('current_version_id')->whereNull('retired_at')->limit(200)
                ->get(['library_items.id', 'current_version_id'])->map(fn (LibraryItem $i) => ['url' => "/library/{$i->id}/file", 'version' => $i->current_version_id])->values(),
            'visibleCount' => (clone $base)->count(),
            'principals' => Principal::orderBy('name')->get(['id', 'name']),
            'canManage' => LibraryAccess::mayManage($user->role),
            'options' => LibraryAccess::mayManage($user->role) ? $this->options($user) : null,
        ]);
    }

    public function show(Request $request, int $item): Response
    {
        $user = $request->user();
        $i = $this->visible($request, $item)->load(['current', 'principal:id,name', 'versions.uploader:id,name'])->loadCount('downloads');
        $types = $this->labels(LookupList::LibraryType);
        $manage = LibraryAccess::mayManage($user->role);
        $shares = LibraryShare::where('library_item_id', $i->id)->when(! $manage, fn ($q) => $q->where('shared_by', $user->id))
            ->with(['doctor:id,name', 'sharer:id,name', 'version:id,version'])->withCount('downloads')->latest('id')->limit(50)->get();

        return Inertia::render('Library/Show', [
            'item' => [
                ...$this->row($i, $types, DB::table('library_pins')->where('user_id', $user->id)->where('library_item_id', $i->id)->exists()),
                'versions' => $i->versions->sortByDesc('id')->values()->map(fn (LibraryVersion $v) => [
                    'id' => $v->id, 'version' => $v->version, 'file' => $v->file_name, 'size' => self::size($v->size_bytes), 'notes' => $v->notes,
                    'by' => $v->uploader?->name, 'at' => $v->created_at->format('d M Y'), 'current' => $v->id === $i->current_version_id,
                    'url' => "/library/{$i->id}/file?version={$v->id}",
                ]),
            ],
            'shares' => $shares->map(fn (LibraryShare $s) => ['doctor' => $s->doctor->name, 'channel' => $s->channel === 'whatsapp' ? 'WhatsApp' : 'Email',
                'by' => $s->sharer->name, 'at' => $s->created_at->format('d M Y'), 'version' => $s->version->version, 'opened' => $s->downloads_count,
                'expired' => $s->expires_at->isPast()]),
            'canManage' => $manage,
            'canShare' => LibraryAccess::mayShare($user->role) && LibraryAccess::shareable($i->type) && $i->retired_at === null,
            'shared' => $request->session()->get('shared'),
            'maxMb' => (int) config('crm.library_max_mb'),
        ]);
    }

    /**
     * Open a file. The phone's offline copy asks with ?offline=1 and is not counted as a download.
     */
    public function file(Request $request, int $item): StreamedResponse
    {
        $i = $this->visible($request, $item);
        $v = $request->filled('version') ? $i->versions()->findOrFail($request->integer('version')) : $i->current;
        abort_if($v === null || ! Library::exists($v), 404);
        if (! $request->boolean('offline')) {
            $this->library->opened($i, $v, $request->user());
        }

        return Storage::disk('local')->response($v->file_path, $v->file_name, ['Cache-Control' => 'private, no-store']);
    }

    /**
     * A link shared with a doctor: no sign-in, only this version, until it expires.
     */
    public function shared(string $token): StreamedResponse
    {
        $s = LibraryShare::where('token', $token)->with(['item', 'version'])->firstOrFail();
        abort_if($s->expires_at->isPast() || $s->item->retired_at !== null, 410, 'This link has expired. Ask Healthware for a new one.');
        abort_unless(Library::exists($s->version), 404);
        $this->library->opened($s->item, $s->version, null, $s);

        return Storage::disk('local')->response($s->version->file_path, $s->version->file_name, ['Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex']);
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless(LibraryAccess::mayManage($request->user()->role), 403);
        $data = $request->validate([
            'type' => ['required', Rule::in(LibraryAccess::TYPES)],
            'title' => ['required', 'string', 'max:150'],
            'principal_id' => ['nullable', 'integer', Rule::exists('principals', 'id')],
            'product' => ['nullable', Lookup::rule(LookupList::ProductCategory)],
            'languages' => ['required', 'array', 'min:1'],
            'languages.*' => [Lookup::rule(LookupList::Language)],
            'version' => ['required', 'string', 'max:20'],
            'notes' => ['nullable', 'string', 'max:500'],
            'file' => $this->fileRules(),
        ], ['languages.required' => 'Choose at least one language.', 'file.required' => 'Choose the file.']);

        $item = $this->library->add($request->user(), $data, $request->file('file'));

        return redirect()->route('library.show', $item)->with('status', 'Added to the Library.');
    }

    public function version(Request $request, int $item): RedirectResponse
    {
        abort_unless(LibraryAccess::mayManage($request->user()->role), 403);
        $i = $this->visible($request, $item);
        $data = $request->validate(['version' => ['required', 'string', 'max:20'], 'notes' => ['nullable', 'string', 'max:500'], 'file' => $this->fileRules()],
            ['file.required' => 'Choose the file.']);
        $v = $this->library->newVersion($request->user(), $i, $data['version'], $data['notes'] ?? null, $request->file('file'));

        return back()->with('status', "Version {$v->version} is now the one everyone opens.");
    }

    public function retire(Request $request, int $item): RedirectResponse
    {
        abort_unless(LibraryAccess::mayManage($request->user()->role), 403);
        $i = $this->visible($request, $item);
        $retire = $request->boolean('retire', true);
        $this->library->retire($request->user(), $i, $retire);

        return back()->with('status', $retire ? 'Retired: no one else sees it now, and its shared links stop working.' : 'Back in the Library.');
    }

    public function pin(Request $request, int $item): RedirectResponse
    {
        $i = $this->visible($request, $item);
        $pinned = $request->isMethod('post');
        $this->library->pin($request->user(), $i, $pinned);

        return back()->with('status', $pinned ? 'Pinned: it opens on this phone without signal once saved.' : 'Unpinned.');
    }

    public function share(Request $request, int $item): RedirectResponse
    {
        $user = $request->user();
        $i = $this->visible($request, $item);
        abort_if($i->retired_at !== null, 404);
        $data = $request->validate(['doctor_id' => ['required', 'integer'], 'channel' => ['required', 'string']], ['doctor_id.required' => 'Choose the doctor.']);
        $doctor = Doctor::query()->visibleTo($user)->findOrFail($data['doctor_id']);
        $out = $this->library->share($user, $i, $doctor, $data['channel']);

        return back()->with('shared', ['doctor' => $doctor->name, 'channel' => $data['channel'], 'message' => $out['message'], 'open' => $out['open']]);
    }

    /**
     * Doctors the user may see, with what they agreed to, for sharing.
     */
    public function doctors(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        if (mb_strlen($q) < 2) {
            return response()->json([]);
        }
        $rows = Doctor::query()->visibleTo($request->user())->where('doctors.name', 'like', '%'.addcslashes($q, '%_\\').'%')
            ->with(['consents', 'accounts:id,name'])->orderBy('doctors.name')->limit(15)->get();

        return response()->json($rows->map(function (Doctor $d) {
            $c = $d->consentNow();

            return ['id' => $d->id, 'name' => $d->name, 'sub' => $d->primaryAccount()?->name,
                'whatsapp' => ($c['whatsapp']['granted'] ?? false) && filled($d->mobile), 'email' => ($c['email']['granted'] ?? false) && filled($d->email)];
        })->values());
    }

    /**
     * @param  array<string, string>  $types
     * @return array<string, mixed>
     */
    private function row(LibraryItem $i, array $types, bool $pinned): array
    {
        $langs = $this->labels(LookupList::Language);

        return [
            'id' => $i->id,
            'type' => $i->type,
            'typeLabel' => $types[$i->type] ?? $i->type,
            'title' => $i->title,
            'version' => $i->current?->version,
            'principal' => $i->principal?->name,
            'size' => $i->current ? self::size($i->current->size_bytes) : null,
            'languages' => implode(', ', array_map(fn ($l) => $langs[$l] ?? $l, $i->languages ?? [])),
            'updated' => ($i->current?->created_at ?? $i->updated_at)->format('d M Y'),
            'downloads' => (int) ($i->downloads_count ?? 0),
            'pinned' => $pinned,
            'shareable' => LibraryAccess::shareable($i->type),
            'retired' => $i->retired_at !== null,
            'url' => "/library/{$i->id}/file",
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function options(User $user): array
    {
        $types = $this->labels(LookupList::LibraryType);

        return [
            'types' => array_map(fn ($t) => ['code' => $t, 'label' => $types[$t] ?? $t], LibraryAccess::TYPES),
            'languages' => Lookup::options(LookupList::Language),
            'products' => Lookup::options(LookupList::ProductCategory),
            'maxMb' => (int) config('crm.library_max_mb'),
        ];
    }

    /**
     * @return list<mixed>
     */
    private function fileRules(): array
    {
        return ['required', 'file', 'max:'.((int) config('crm.library_max_mb') * 1024),
            'mimes:pdf,doc,docx,xls,xlsx,ppt,pptx,mp4,mov,webm,png,jpg,jpeg'];
    }

    private function visible(Request $request, int $id): LibraryItem
    {
        return LibraryItem::query()->visibleTo($request->user())->findOrFail($id);
    }

    /**
     * @return array<string, string>
     */
    private function labels(LookupList $list): array
    {
        return array_column(Lookup::options($list), 'label', 'code');
    }

    public static function size(int $bytes): string
    {
        return $bytes >= 1048576 ? number_format($bytes / 1048576, 1).' MB' : max(1, (int) round($bytes / 1024)).' KB';
    }
}
