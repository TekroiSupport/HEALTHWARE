<?php

namespace Tests\Feature;

use App\Domain\Identity\Role;
use App\Http\Middleware\EnsureTwoFactorPassed;
use App\Jobs\PostQueueItem;
use App\Models\QueueItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class NotYetPostedScreenTest extends TestCase
{
    use RefreshDatabase;

    private User $nsm;

    private User $rm;

    private User $exec;

    private User $otherExec;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();

        $this->nsm = User::factory()->role(Role::Nsm)->create();
        $this->rm = User::factory()->role(Role::Rm)->create(['manager_id' => $this->nsm->id]);
        $this->exec = User::factory()->role(Role::Exec)->create(['manager_id' => $this->rm->id]);
        $otherRm = User::factory()->role(Role::Rm)->create(['manager_id' => $this->nsm->id]);
        $this->otherExec = User::factory()->role(Role::Exec)->create(['manager_id' => $otherRm->id]);
    }

    private function item(User $owner, string $status, ?string $error = null): QueueItem
    {
        static $n = 0;

        return QueueItem::forceCreate([
            'uuid' => (string) Str::uuid(), 'user_id' => $owner->id, 'doc_type' => 'quotation', 'operation' => 'create',
            'record_type' => 'quotation_version', 'record_id' => ++$n, 'record_version' => 1,
            'payload' => [], 'status' => $status, 'error' => $error,
            'attempts' => $status === 'failed' ? 1 : 0,
            'posted_at' => $status === 'posted' ? now() : null, 'sap_docnum' => $status === 'posted' ? 1045 : null,
        ]);
    }

    private function as(User $user): static
    {
        return $this->actingAs($user)->withSession([EnsureTwoFactorPassed::SESSION_KEY => true]);
    }

    public function test_an_exec_sees_only_their_own_and_cannot_repost(): void
    {
        $this->item($this->exec, 'failed', 'Invalid BP code');
        $this->item($this->exec, 'pending');
        $this->item($this->otherExec, 'failed', 'Not mine');

        $this->as($this->exec)->get('/not-yet-posted')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('NotYetPosted/Index')
            ->has('items', 2)
            ->where('items.0.status', 'failed') // failed first
            ->where('items.0.what', 'Quotation')
            ->where('items.0.error', 'Invalid BP code')
            ->where('items.1.statusLabel', 'Not yet posted')
            ->where('canRepost', false)
            ->where('unposted.total', 2)
            ->where('unposted.failed', 1)
            ->where('menuKey', 'not-yet-posted'));
    }

    public function test_an_rm_sees_their_team(): void
    {
        $this->item($this->exec, 'failed');
        $this->item($this->rm, 'pending');
        $this->item($this->otherExec, 'failed');

        $this->as($this->rm)->get('/not-yet-posted')->assertInertia(fn (Assert $page) => $page->has('items', 2));
    }

    public function test_posted_items_are_a_separate_view(): void
    {
        $this->item($this->exec, 'posted');
        $this->item($this->exec, 'pending');

        $this->as($this->exec)->get('/not-yet-posted?show=posted')->assertInertia(fn (Assert $page) => $page
            ->has('items', 1)
            ->where('items.0.docNum', 1045)
            ->where('show', 'posted'));
    }

    public function test_support_and_admin_see_everything_and_can_repost(): void
    {
        $failed = $this->item($this->otherExec, 'failed', 'Period is locked');

        foreach ([Role::Support, Role::Admin] as $role) {
            $user = User::factory()->role($role)->create();

            $this->as($user)->get('/not-yet-posted')->assertInertia(fn (Assert $page) => $page
                ->has('items', 1)->where('canRepost', true));
        }

        $this->as(User::factory()->role(Role::Support)->create())
            ->post("/not-yet-posted/{$failed->id}/repost")
            ->assertSessionHas('status', 'Posting again. This list updates when SAP answers.');

        $this->assertSame('pending', $failed->refresh()->status->value);
        $this->assertSame(0, $failed->attempts);
        Queue::assertPushed(PostQueueItem::class, fn ($job) => $job->queueItemId === $failed->id);
    }

    public function test_others_cannot_repost(): void
    {
        $failed = $this->item($this->exec, 'failed');

        foreach ([$this->exec, $this->rm, $this->nsm] as $user) {
            $this->as($user)->post("/not-yet-posted/{$failed->id}/repost")->assertForbidden();
        }
        $this->assertSame('failed', $failed->refresh()->status->value);
    }

    public function test_reposting_something_not_failed_is_refused_politely(): void
    {
        $pending = $this->item($this->exec, 'pending');

        $this->as(User::factory()->role(Role::Admin)->create())
            ->post("/not-yet-posted/{$pending->id}/repost")
            ->assertSessionHas('status', 'Only a failed posting can be posted again.');
        Queue::assertNothingPushed();
    }

    public function test_no_top_bar_link_when_everything_has_posted(): void
    {
        $this->item($this->exec, 'posted');

        $this->as($this->exec)->get('/')->assertInertia(fn (Assert $page) => $page->where('unposted.total', 0));
    }
}
