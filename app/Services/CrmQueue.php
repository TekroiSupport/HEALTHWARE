<?php

namespace App\Services;

use App\Domain\Posting\QueueStatus;
use App\Jobs\PostQueueItem;
use App\Models\QueueItem;
use App\Sap\DocumentType;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * The only way to write to SAP (docs/SPEC.md section 6, CLAUDE.md rule 1).
 *
 * A screen saves its own record and calls add() in the same database
 * transaction, then returns at once. The worker posts the job after commit.
 */
final class CrmQueue
{
    /**
     * Queue a write. Queuing the same change twice (same record, version, document
     * and operation) returns the job already queued.
     *
     * @param  'create'|'update'  $operation  update: $path is the entity key, e.g. "BusinessPartners('L00042')"
     * @param  array<string, mixed>  $payload  built by a mapper in App\Sap\Payloads, never by a screen
     */
    public function add(
        DocumentType $type,
        string $operation,
        string $recordType,
        int $recordId,
        int $recordVersion,
        array $payload,
        ?int $userId,
        ?QueueItem $dependsOn = null,
        ?string $path = null,
    ): QueueItem {
        if (! in_array($operation, ['create', 'update'], true)) {
            throw new InvalidArgumentException("Unknown operation {$operation}.");
        }
        if ($operation === 'update' && $path === null) {
            throw new InvalidArgumentException('An update needs the path of the SAP object.');
        }

        $uuid = (string) Str::uuid();
        if ($operation === 'create') {
            $payload['U_CRMUUID'] = $uuid;
        }

        try {
            $item = QueueItem::create([
                'uuid' => $uuid,
                'user_id' => $userId,
                'doc_type' => $type,
                'operation' => $operation,
                'record_type' => $recordType,
                'record_id' => $recordId,
                'record_version' => $recordVersion,
                'payload' => $path === null ? $payload : ['__path' => $path] + $payload,
                'depends_on' => $dependsOn?->id,
                'status' => QueueStatus::Pending,
            ]);
        } catch (UniqueConstraintViolationException) {
            return QueueItem::where([
                'record_type' => $recordType,
                'record_id' => $recordId,
                'record_version' => $recordVersion,
                'doc_type' => $type->value,
                'operation' => $operation,
            ])->firstOrFail();
        }

        PostQueueItem::dispatch($item->id)->afterCommit();

        return $item;
    }

    /**
     * Whether a record has a write that has not reached SAP yet. A record with an
     * unposted or failed job cannot move stage (section 6).
     */
    public function hasUnposted(string $recordType, int $recordId): bool
    {
        return QueueItem::where('record_type', $recordType)
            ->where('record_id', $recordId)
            ->where('status', '!=', QueueStatus::Posted->value)
            ->exists();
    }

    /**
     * Post a failed job again, after its owner fixed the data.
     */
    public function repost(QueueItem $item): void
    {
        DB::transaction(function () use ($item) {
            $fresh = QueueItem::lockForUpdate()->findOrFail($item->id);
            if ($fresh->status !== QueueStatus::Failed) {
                throw new InvalidArgumentException('Only a failed posting can be posted again.');
            }
            $fresh->update(['status' => QueueStatus::Pending, 'attempts' => 0, 'next_attempt_at' => null]);
        });

        PostQueueItem::dispatch($item->id)->afterCommit();
    }
}
