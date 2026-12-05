<?php

namespace Tests\Feature;

use App\Domain\Posting\QueueStatus;
use App\Jobs\PostQueueItem;
use App\Models\QueueItem;
use App\Models\User;
use App\Sap\DocumentType;
use App\Sap\SapDocumentLookup;
use App\Services\CrmQueue;
use App\Services\QueueWorker;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Fakes\FakeSapLookup;
use Tests\TestCase;

/**
 * The posting queue against a simulated Service Layer (docs/SPEC.md section 6).
 */
class PostingQueueTest extends TestCase
{
    use RefreshDatabase;

    private const SL = 'https://sap.test:50000/b1s/v1';

    private FakeSapLookup $lookup;

    private int $logins = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.sap_sl.url' => self::SL,
            'services.sap_sl.company' => 'HWPL_TEST',
            'services.sap_sl.username' => 'crm',
            'services.sap_sl.password' => 'secret',
            'services.sap_sl.pool_size' => 2,
        ]);
        $this->lookup = new FakeSapLookup;
        $this->app->instance(SapDocumentLookup::class, $this->lookup);
    }

    /**
     * Fake Service Layer: login always works; $documents answers everything else.
     *
     * @param  callable(Request): PromiseInterface  $documents
     */
    private function sap(callable $documents): void
    {
        Http::fake(function (Request $request) use ($documents) {
            if ($request->url() === self::SL.'/Login') {
                $this->logins++;

                return Http::response(['SessionId' => 'abc'], 200, [
                    'Set-Cookie' => ['B1SESSION=sess'.$this->logins.'; path=/b1s/v1; HttpOnly', 'ROUTEID=.node1; path=/b1s'],
                ]);
            }

            return $documents($request);
        });
    }

    private function queueQuote(int $recordId = 1, int $version = 1, ?QueueItem $parent = null, array $payload = ['CardCode' => 'C0001']): QueueItem
    {
        return app(CrmQueue::class)->add(
            DocumentType::Quotation, 'create', 'quotation_version', $recordId, $version, $payload,
            User::factory()->create()->id, $parent,
        )->refresh();
    }

    private function process(QueueItem $item): QueueItem
    {
        app(QueueWorker::class)->process($item->id);

        return $item->refresh();
    }

    public function test_a_quotation_posts_and_keeps_sap_numbers(): void
    {
        $this->sap(fn () => Http::response(['DocEntry' => 812, 'DocNum' => 1045], 201));

        $item = $this->queueQuote();

        $this->assertSame(QueueStatus::Posted, $item->status);
        $this->assertSame('812', $item->sap_key);
        $this->assertSame(1045, $item->sap_docnum);
        $this->assertSame(1, $item->attempts);
        $this->assertNotNull($item->posted_at);

        Http::assertSent(fn (Request $r) => $r->url() === self::SL.'/Quotations'
            && $r->method() === 'POST'
            && $r['U_CRMUUID'] === $item->uuid
            && $r['CardCode'] === 'C0001'
            && str_contains($r->header('Cookie')[0] ?? '', 'B1SESSION=sess1')
            && str_contains($r->header('Cookie')[0] ?? '', 'ROUTEID=.node1'));
    }

    public function test_the_session_is_reused_not_logged_in_per_request(): void
    {
        $this->sap(fn () => Http::response(['DocEntry' => 1, 'DocNum' => 1], 201));

        $this->queueQuote(1);
        $this->queueQuote(2);
        $this->queueQuote(3);

        $this->assertSame(1, $this->logins);
    }

    public function test_an_expired_session_logs_in_again_once(): void
    {
        $calls = 0;
        $this->sap(function () use (&$calls) {
            return ++$calls === 1
                ? Http::response(['error' => ['code' => 301, 'message' => ['value' => 'Invalid session.']]], 401)
                : Http::response(['DocEntry' => 9, 'DocNum' => 9], 201);
        });

        $item = $this->queueQuote();

        $this->assertSame(QueueStatus::Posted, $item->status);
        $this->assertSame(2, $this->logins);
    }

    public function test_a_business_error_fails_at_once_with_saps_own_words(): void
    {
        $this->sap(fn () => Http::response(['error' => ['code' => -10, 'message' => ['lang' => 'en-us', 'value' => '[OQUT.CardCode] Invalid BP code \'C9999\'']]], 400));

        $item = $this->queueQuote();

        $this->assertSame(QueueStatus::Failed, $item->status);
        $this->assertSame("[OQUT.CardCode] Invalid BP code 'C9999'", $item->error);
        $this->assertSame(1, $item->attempts);
    }

    public function test_service_layer_v2_error_text_is_read_too(): void
    {
        $this->sap(fn () => Http::response(['error' => ['code' => '-5002', 'message' => 'Period is locked']], 400));

        $this->assertSame('Period is locked', $this->queueQuote()->error);
    }

    public function test_a_server_error_is_retried_three_times_then_fails(): void
    {
        $this->sap(fn () => Http::response(['error' => ['message' => ['value' => 'Internal error']]], 500));

        $item = $this->queueQuote();
        $this->assertSame(QueueStatus::Pending, $item->status);
        $this->assertSame('Internal error', $item->error);
        $this->assertSame(now()->addSeconds(30)->toDateTimeString(), $item->next_attempt_at->toDateTimeString());

        // not due yet: nothing happens
        $this->assertSame(1, $this->process($item)->attempts);

        $this->travel(31)->seconds();
        $item = $this->process($item);
        $this->assertSame(2, $item->attempts);
        $this->assertSame(QueueStatus::Pending, $item->status);

        $this->travel(121)->seconds();
        $item = $this->process($item);
        $this->assertSame(3, $item->attempts);
        $this->assertSame(QueueStatus::Failed, $item->status);
    }

    public function test_sap_unreachable_is_retried_and_then_succeeds(): void
    {
        $down = true;
        $this->sap(function () use (&$down) {
            if ($down) {
                throw new ConnectionException('Connection timed out');
            }

            return Http::response(['DocEntry' => 5, 'DocNum' => 50], 201);
        });

        $item = $this->queueQuote();
        $this->assertSame(QueueStatus::Pending, $item->status);
        $this->assertStringContainsString('Connection timed out', $item->error);

        $down = false;
        $this->travel(31)->seconds();
        $item = $this->process($item);
        $this->assertSame(QueueStatus::Posted, $item->status);
        $this->assertNull($item->error);
    }

    public function test_a_document_sap_already_has_is_not_posted_twice(): void
    {
        $this->sap(fn () => Http::response(['error' => ['message' => ['value' => 'should not be called']]], 500));
        Http::preventStrayRequests();

        // the first answer was lost after SAP saved the quotation
        $item = QueueItem::forceCreate([
            'uuid' => 'aaaaaaaa-0000-0000-0000-000000000001', 'doc_type' => 'quotation', 'operation' => 'create',
            'record_type' => 'quotation_version', 'record_id' => 1, 'record_version' => 1,
            'payload' => ['CardCode' => 'C0001'], 'status' => 'pending',
        ]);
        $this->lookup->documents['quotation:'.$item->uuid] = ['key' => '812', 'docNum' => 1045];

        $item = $this->process($item);

        $this->assertSame(QueueStatus::Posted, $item->status);
        $this->assertSame('812', $item->sap_key);
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/Quotations'));
    }

    public function test_keys_are_read_back_when_sap_returns_no_body(): void
    {
        $this->sap(function (Request $r) {
            $this->lookup->documents['quotation:'.$r['U_CRMUUID']] = ['key' => '77', 'docNum' => 700];

            return Http::response(null, 204, ['Location' => self::SL.'/Quotations(77)']);
        });

        $item = $this->queueQuote();

        $this->assertSame('77', $item->sap_key);
        $this->assertSame(700, $item->sap_docnum);
    }

    public function test_jobs_for_one_record_post_in_order(): void
    {
        $fail = true;
        $this->sap(function () use (&$fail) {
            return $fail
                ? Http::response(['error' => ['message' => ['value' => 'Item HW-1 is inactive']]], 400)
                : Http::response(['DocEntry' => 1, 'DocNum' => 1], 201);
        });

        $first = $this->queueQuote(10, 1);
        $second = $this->queueQuote(10, 2);

        $this->assertSame(QueueStatus::Failed, $first->status);
        $this->assertSame(QueueStatus::Pending, $second->refresh()->status, 'waits behind the failed one');
        $this->assertSame(0, $second->attempts, 'waiting is not an attempt');
        $this->assertTrue(app(CrmQueue::class)->hasUnposted('quotation_version', 10));

        // the owner fixes the data, Support posts again: both go through, in order
        $fail = false;
        app(CrmQueue::class)->repost($first);

        $this->assertSame(QueueStatus::Posted, $first->refresh()->status);
        $this->assertSame(QueueStatus::Posted, $second->refresh()->status);
        $this->assertFalse(app(CrmQueue::class)->hasUnposted('quotation_version', 10));
    }

    public function test_a_quotation_for_a_new_lead_waits_for_its_customer_record(): void
    {
        $bpDown = true;
        $this->sap(function (Request $r) use (&$bpDown) {
            if (str_ends_with($r->url(), '/BusinessPartners')) {
                return $bpDown ? Http::response([], 503) : Http::response(['CardCode' => 'L00042'], 201);
            }

            return Http::response(['DocEntry' => 900, 'DocNum' => 9000], 201);
        });

        $user = User::factory()->create();
        $queue = app(CrmQueue::class);
        $bp = $queue->add(DocumentType::BusinessPartner, 'create', 'lead', 42, 1, ['CardName' => 'Lotus Hospital', 'CardType' => 'cLid'], $user->id);
        $quote = $queue->add(DocumentType::Quotation, 'create', 'quotation_version', 7, 1, ['CardCode' => '{{parent.CardCode}}'], $user->id, $bp);

        $this->assertSame(QueueStatus::Pending, $bp->refresh()->status);
        $this->assertSame(QueueStatus::Pending, $quote->refresh()->status);
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/Quotations'));

        $bpDown = false;
        $this->travel(31)->seconds();
        $this->process($bp);

        $this->assertSame('L00042', $bp->refresh()->sap_key);
        $this->assertSame(QueueStatus::Posted, $quote->refresh()->status);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/Quotations') && $r['CardCode'] === 'L00042');
    }

    public function test_a_missing_parent_key_fails_clearly_instead_of_posting_a_placeholder(): void
    {
        $this->sap(fn () => Http::response(['DocEntry' => 1, 'DocNum' => 1], 201));

        $parent = $this->queueQuote(1);
        $child = $this->queueQuote(2, 1, $parent, ['CardCode' => '{{parent.CardCode}}']);

        $this->assertSame(QueueStatus::Failed, $child->status);
        $this->assertSame('The earlier posting has no CardCode to use.', $child->error);
    }

    public function test_an_update_patches_the_object_and_can_use_the_parents_key(): void
    {
        $this->sap(function (Request $r) {
            return str_ends_with($r->url(), '/BusinessPartners')
                ? Http::response(['CardCode' => 'L00042'], 201)
                : Http::response(null, 204);
        });

        $user = User::factory()->create();
        $queue = app(CrmQueue::class);
        $bp = $queue->add(DocumentType::BusinessPartner, 'create', 'lead', 42, 1, ['CardName' => 'Lotus'], $user->id);
        $update = $queue->add(DocumentType::BusinessPartner, 'update', 'lead_region', 42, 2, ['U_REGION' => 'South'], $user->id, $bp, "BusinessPartners('{{parent.CardCode}}')");

        $this->assertSame(QueueStatus::Posted, $update->refresh()->status);
        $this->assertSame('L00042', $update->sap_key);
        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH'
            && $r->url() === self::SL."/BusinessPartners('L00042')"
            && $r['U_REGION'] === 'South'
            && ! isset($r['U_CRMUUID']) && ! isset($r['__path']));
    }

    public function test_queuing_the_same_change_twice_returns_the_first_job(): void
    {
        $this->sap(fn () => Http::response(['DocEntry' => 1, 'DocNum' => 1], 201));

        $a = $this->queueQuote(3, 1);
        $b = $this->queueQuote(3, 1);

        $this->assertSame($a->id, $b->id);
        $this->assertSame(1, QueueItem::count());
    }

    public function test_only_a_failed_job_can_be_posted_again(): void
    {
        $this->sap(fn () => Http::response(['DocEntry' => 1, 'DocNum' => 1], 201));
        $item = $this->queueQuote();

        $this->expectException(\InvalidArgumentException::class);
        app(CrmQueue::class)->repost($item);
    }

    public function test_an_error_while_checking_sap_is_an_attempt_never_a_job_left_posting(): void
    {
        $this->sap(fn () => Http::response(['DocEntry' => 812, 'DocNum' => 1045], 201));
        $this->app->instance(SapDocumentLookup::class, new class implements SapDocumentLookup
        {
            public function findByCrmUuid(DocumentType $type, string $uuid): ?array
            {
                throw new \RuntimeException('SQLSTATE[HYT00]: Query timeout expired');
            }
        });

        $item = $this->queueQuote();

        $this->assertNotSame(QueueStatus::Posting, $item->status);
        $this->assertStringStartsWith('Could not reach SAP: SQLSTATE[HYT00]', (string) $item->error);
    }

    public function test_the_sweep_starts_again_what_a_stopped_worker_left_behind(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $make = fn (string $status, int $minutesAgo, int $record) => QueueItem::forceCreate([
            'uuid' => (string) Str::uuid(), 'user_id' => $user->id, 'doc_type' => 'quotation', 'operation' => 'create',
            'record_type' => 'quotation_version', 'record_id' => $record, 'record_version' => 1, 'payload' => [], 'status' => $status,
            'created_at' => now()->subMinutes($minutesAgo), 'updated_at' => now()->subMinutes($minutesAgo),
        ]);
        $stuck = $make('posting', 20, 1);       // the worker was stopped mid-posting
        $orphan = $make('pending', 30, 2);      // nothing queued to post it
        $busy = $make('posting', 2, 3);         // being posted right now: left alone
        $fresh = $make('pending', 1, 4);        // just queued: its job is on the way

        $this->assertSame(2, app(QueueWorker::class)->sweep());
        $this->assertSame(QueueStatus::Pending, $stuck->refresh()->status);
        $this->assertSame(QueueStatus::Posting, $busy->refresh()->status);
        Queue::assertPushed(PostQueueItem::class, fn ($j) => in_array($j->queueItemId, [$stuck->id, $orphan->id], true));
        Queue::assertNotPushed(PostQueueItem::class, fn ($j) => in_array($j->queueItemId, [$busy->id, $fresh->id], true));
        $this->artisan('crm:queue-sweep')->assertSuccessful();
    }
}
