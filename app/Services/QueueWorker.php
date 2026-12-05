<?php

namespace App\Services;

use App\Domain\Posting\ParentReference;
use App\Domain\Posting\QueueStatus;
use App\Domain\Posting\RetryPolicy;
use App\Jobs\PostQueueItem;
use App\Models\Account;
use App\Models\QueueItem;
use App\Sap\DocumentType;
use App\Sap\SapDocumentLookup;
use App\Sap\ServiceLayer\Client;
use App\Sap\ServiceLayer\SapUnreachable;
use App\Sap\ServiceLayer\SlResponse;
use Illuminate\Support\Facades\DB;

/**
 * Posts one queued job to SAP (docs/SPEC.md section 6). The only code that talks
 * to Service Layer for writes.
 *
 * - Jobs for the same record go in order: a job waits while an earlier one for
 *   that record has not posted.
 * - A job with a parent waits until the parent posts, then uses its keys.
 * - Before creating, it checks by SQL whether SAP already has the U_CRMUUID.
 * - Transient errors retry (RetryPolicy); business errors fail with SAP's text.
 * - When a job posts, the jobs waiting on it are started.
 */
final class QueueWorker
{
    public function __construct(
        private readonly Client $sap,
        private readonly SapDocumentLookup $lookup,
    ) {}

    public function process(int $id): void
    {
        $item = $this->claim($id);
        if ($item === null) {
            return; // posted, failed, not due yet, or another worker has it
        }

        if ($this->mustWait($item)) {
            // not an attempt: give it back; the job it waits for starts it when it posts
            $item->update(['status' => QueueStatus::Pending, 'attempts' => $item->attempts - 1]);
            // that job may have posted while this one was being looked at: then nobody would start it
            if (! $this->mustWait($item->refresh())) {
                PostQueueItem::dispatch($item->id);
            }

            return;
        }

        $payload = $item->payload;
        $path = $payload['__path'] ?? null;
        unset($payload['__path']);

        if ($item->depends_on !== null) {
            $filled = ParentReference::fill($payload, $item->parent->sapKeys());
            if ($filled['missing'] !== []) {
                $this->fail($item, 'The earlier posting has no '.implode(', ', $filled['missing']).' to use.');

                return;
            }
            $payload = $filled['payload'];

            if ($path !== null) {
                $keys = $item->parent->sapKeys();
                $path = preg_replace_callback('/\{\{parent\.([A-Za-z]+)\}\}/', fn ($m) => (string) ($keys[$m[1]] ?? $m[0]), $path);
                if (str_contains((string) $path, '{{parent.')) {
                    $this->fail($item, 'The earlier posting has no key for '.$path.'.');

                    return;
                }
            }
        }

        try {
            if ($item->operation === 'create' && ($existing = $this->lookup->findByCrmUuid($item->doc_type, $item->uuid)) !== null) {
                $this->posted($item, $existing['key'], $existing['docNum']);

                return;
            }

            $response = $item->operation === 'create'
                ? $this->sap->send('POST', $item->doc_type->entity(), $payload)
                : $this->sap->send('PATCH', (string) $path, $payload);
        } catch (SapUnreachable $e) {
            $this->failedAttempt($item, null, $e->getMessage());

            return;
        } catch (\Throwable $e) {
            // e.g. SAP's database not answering the U_CRMUUID check: an attempt like any other, never a job left "posting"
            report($e);
            $this->failedAttempt($item, null, 'Could not reach SAP: '.mb_substr($e->getMessage(), 0, 200));

            return;
        }

        if (! $response->ok()) {
            $this->failedAttempt($item, $response->status, $response->errorMessage());

            return;
        }

        if ($item->operation === 'update') {
            $this->posted($item, $this->keyFromPath((string) $path), null);

            return;
        }

        [$key, $docNum] = $this->keysFrom($item, $response);
        $this->posted($item, $key, $docNum);
    }

    /**
     * Take the job if it is pending and due. Atomic, so two workers never post the same job.
     */
    private function claim(int $id): ?QueueItem
    {
        $taken = QueueItem::where('id', $id)
            ->where('status', QueueStatus::Pending->value)
            ->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))
            ->update([
                'status' => QueueStatus::Posting->value,
                'attempts' => DB::raw('attempts + 1'),
                'updated_at' => now(),
            ]);

        return $taken === 1 ? QueueItem::find($id) : null;
    }

    private function mustWait(QueueItem $item): bool
    {
        $earlierForRecord = QueueItem::where('record_type', $item->record_type)
            ->where('record_id', $item->record_id)
            ->where('id', '<', $item->id)
            ->where('status', '!=', QueueStatus::Posted->value)
            ->exists();

        $parentNotPosted = $item->depends_on !== null && $item->parent?->status !== QueueStatus::Posted;

        return $earlierForRecord || $parentNotPosted;
    }

    /**
     * @return array{0: string, 1: int|null}
     */
    private function keysFrom(QueueItem $item, SlResponse $response): array
    {
        $key = $response->body[$item->doc_type->keyProperty()] ?? null;
        $docNum = $response->body['DocNum'] ?? null;

        if ($key === null || ($item->doc_type->hasDocNum() && $docNum === null)) {
            // e.g. "Prefer: return-no-content": read what SAP stored
            $found = $this->lookup->findByCrmUuid($item->doc_type, $item->uuid);
            $key ??= $found['key'] ?? ($response->location !== null ? $this->keyFromPath($response->location) : null);
            $docNum ??= $found['docNum'] ?? null;
        }

        return [(string) $key, $docNum === null ? null : (int) $docNum];
    }

    /**
     * "Quotations(812)" → 812; "BusinessPartners('L00042')" → L00042.
     */
    private function keyFromPath(string $path): string
    {
        return preg_match("/\\('?([^')]+)'?\\)\\s*$/", $path, $m) ? $m[1] : '';
    }

    private function posted(QueueItem $item, string $key, ?int $docNum): void
    {
        $item->update([
            'status' => QueueStatus::Posted,
            'sap_key' => $key,
            'sap_docnum' => $docNum,
            'error' => null,
            'next_attempt_at' => null,
            'posted_at' => now(),
        ]);

        // a lead business partner created for an account: the account now has its SAP code (section 8.2)
        if ($item->doc_type === DocumentType::BusinessPartner && $item->operation === 'create' && $item->record_type === 'account') {
            Account::whereKey($item->record_id)->whereNull('sap_card_code')->update(['sap_card_code' => $key]);
        }

        // start whatever was waiting for this one
        QueueItem::where('status', QueueStatus::Pending->value)
            ->where(fn ($q) => $q->where('depends_on', $item->id)
                ->orWhere(fn ($q) => $q->where('record_type', $item->record_type)->where('record_id', $item->record_id)))
            ->orderBy('id')
            ->pluck('id')
            ->each(fn (int $id) => PostQueueItem::dispatch($id));
    }

    private function failedAttempt(QueueItem $item, ?int $httpStatus, string $message): void
    {
        $decision = RetryPolicy::afterFailure($httpStatus, $item->attempts);

        if (! $decision['retry']) {
            $this->fail($item, $message);

            return;
        }

        $item->update([
            'status' => QueueStatus::Pending,
            'error' => $message,
            'next_attempt_at' => now()->addSeconds($decision['delaySeconds']),
        ]);
        PostQueueItem::dispatch($item->id)->delay($decision['delaySeconds']);
    }

    /**
     * Jobs left behind: "posting" for longer than a posting can take (the worker was stopped), or
     * pending and due with nothing queued to post them. They are given back and posted again; the
     * U_CRMUUID check before every create means SAP never gets a document twice.
     *
     * @return int how many were started again
     */
    public function sweep(): int
    {
        $stuck = QueueItem::where('status', QueueStatus::Posting->value)->where('updated_at', '<', now()->subMinutes(15))->limit(500)->pluck('id');
        QueueItem::whereIn('id', $stuck)->where('status', QueueStatus::Posting->value)
            ->update(['status' => QueueStatus::Pending->value, 'next_attempt_at' => null, 'updated_at' => now()]);

        $due = QueueItem::where('status', QueueStatus::Pending->value)
            ->where(fn ($q) => $q->whereIn('id', $stuck)->orWhere(fn ($q) => $q->where('updated_at', '<', now()->subMinutes(10))
                ->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()->subMinutes(5)))))
            ->orderBy('id')->limit(500)->get();
        $started = 0;
        foreach ($due as $item) {
            if (! $this->mustWait($item)) {
                PostQueueItem::dispatch($item->id);
                $started++;
            }
        }

        return $started;
    }

    private function fail(QueueItem $item, string $message): void
    {
        $item->update(['status' => QueueStatus::Failed, 'error' => $message, 'next_attempt_at' => null]);
    }
}
