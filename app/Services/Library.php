<?php

namespace App\Services;

use App\Domain\Library\LibraryAccess;
use App\Models\Doctor;
use App\Models\LibraryDownload;
use App\Models\LibraryItem;
use App\Models\LibraryShare;
use App\Models\LibraryVersion;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The Library (docs/SPEC.md section 23.6): items in versions, opening them, pins for offline use,
 * and links shared with doctors who agreed to be contacted on that channel.
 */
final class Library
{
    /**
     * @param  array{type: string, title: string, principal_id?: int|null, product?: string|null, languages: list<string>, version: string, notes?: string|null}  $data
     */
    public function add(User $by, array $data, UploadedFile $file): LibraryItem
    {
        $this->mustManage($by);

        return DB::transaction(function () use ($by, $data, $file) {
            $item = LibraryItem::create([
                'company' => $by->company, 'type' => $data['type'], 'title' => $data['title'], 'principal_id' => $data['principal_id'] ?? null,
                'product' => $data['product'] ?? null, 'languages' => array_values($data['languages']), 'created_by' => $by->id,
            ]);
            $this->store($by, $item, $data['version'], $data['notes'] ?? null, $file);

            return $item->refresh();
        });
    }

    public function newVersion(User $by, LibraryItem $item, string $label, ?string $notes, UploadedFile $file): LibraryVersion
    {
        $this->mustManage($by);

        return DB::transaction(function () use ($by, $item, $label, $notes, $file) {
            $item = LibraryItem::whereKey($item->id)->lockForUpdate()->first();
            $problem = LibraryAccess::versionProblem($label, $item->versions()->pluck('version')->all());
            if ($problem !== null) {
                throw ValidationException::withMessages(['version' => $problem]);
            }

            return $this->store($by, $item, $label, $notes, $file);
        });
    }

    public function retire(User $by, LibraryItem $item, bool $retired): void
    {
        $this->mustManage($by);
        $item->update(['retired_at' => $retired ? now() : null]);
    }

    /**
     * Record that a file was opened: by a user, or by a doctor through a shared link. Copies the
     * phone keeps for offline use are not counted.
     */
    public function opened(LibraryItem $item, LibraryVersion $version, ?User $user, ?LibraryShare $share = null): void
    {
        LibraryDownload::create(['library_item_id' => $item->id, 'library_version_id' => $version->id, 'user_id' => $user?->id, 'library_share_id' => $share?->id]);
    }

    public function pin(User $user, LibraryItem $item, bool $pinned): void
    {
        $pinned
            ? DB::table('library_pins')->insertOrIgnore(['user_id' => $user->id, 'library_item_id' => $item->id, 'created_at' => now(), 'updated_at' => now()])
            : DB::table('library_pins')->where('user_id', $user->id)->where('library_item_id', $item->id)->delete();
    }

    /**
     * Share the item's current version with a doctor: a link that expires, sent by the user from
     * their own WhatsApp or email. Returns the share and the message to send.
     *
     * @return array{share: LibraryShare, url: string, message: string, open: string}
     */
    public function share(User $by, LibraryItem $item, Doctor $doctor, string $channel): array
    {
        if (! LibraryAccess::mayShare($by->role)) {
            abort(403, 'Your role does not share Library items.');
        }
        $consent = array_map(fn ($c) => $c['granted'], $doctor->load('consents')->consentNow());
        $contact = $channel === 'whatsapp' ? $doctor->mobile : $doctor->email;
        $problems = LibraryAccess::shareProblems($item->type, $channel, $consent, filled($contact));
        if ($problems !== []) {
            throw ValidationException::withMessages($problems);
        }

        $share = LibraryShare::create([
            'library_item_id' => $item->id, 'library_version_id' => $item->current_version_id, 'doctor_id' => $doctor->id, 'channel' => $channel,
            'token' => Str::random(48), 'expires_at' => now()->addDays((int) config('crm.library_share_days')), 'shared_by' => $by->id,
        ]);
        $url = route('library.shared', $share->token);
        $message = "{$doctor->name}, here is {$item->title} from Healthware: {$url} (the link works for ".config('crm.library_share_days').' days).';
        $open = $channel === 'whatsapp'
            ? 'https://wa.me/'.ltrim((string) $doctor->mobile, '+').'?text='.rawurlencode($message)
            : 'mailto:'.$doctor->email.'?subject='.rawurlencode($item->title.' · Healthware').'&body='.rawurlencode($message);

        return ['share' => $share, 'url' => $url, 'message' => $message, 'open' => $open];
    }

    private function store(User $by, LibraryItem $item, string $label, ?string $notes, UploadedFile $file): LibraryVersion
    {
        $version = $item->versions()->create([
            'version' => trim($label), 'file_path' => $file->store("library/{$item->id}", 'local'),
            'file_name' => mb_substr($file->getClientOriginalName(), 0, 150), 'mime' => (string) $file->getMimeType(),
            'size_bytes' => (int) $file->getSize(), 'notes' => $notes, 'uploaded_by' => $by->id,
        ]);
        $item->update(['current_version_id' => $version->id]);

        return $version;
    }

    private function mustManage(User $by): void
    {
        if (! LibraryAccess::mayManage($by->role)) {
            abort(403, 'Only Admin, Marketing and Sales Support keep the Library.');
        }
    }

    public static function exists(LibraryVersion $v): bool
    {
        return Storage::disk('local')->exists($v->file_path);
    }
}
