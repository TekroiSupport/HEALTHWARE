<?php

namespace Tests\Feature;

use App\Domain\Identity\Role;
use App\Http\Middleware\EnsureTwoFactorPassed;
use App\Models\Account;
use App\Models\Cluster;
use App\Models\Lookup;
use App\Models\Opportunity;
use App\Models\Principal;
use App\Models\QueueItem;
use App\Models\QuoteVersion;
use App\Models\ReconciliationRun;
use App\Models\Region;
use App\Models\User;
use App\Notifications\Escalation;
use App\Sap\DocumentType;
use App\Sap\SapReconciliation;
use App\Services\Reconciler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use RuntimeException;
use Tests\TestCase;

class ReconcileTest extends TestCase
{
    use RefreshDatabase;

    private User $support;

    private User $exec;

    private User $otherExec;

    /** @var array<string, array<string, array{key: string, cancelled: bool, total: ?float}>> SAP's documents by type and CRM id */
    public array $sap = [];

    /** @var array<string, list<string>> */
    public array $sapIds = [];

    public ?string $sapFails = null;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->travelTo('2026-12-15 02:40:00');
        Lookup::seedDefaults();
        Principal::seedDefaults();
        $nsm = User::factory()->role(Role::Nsm)->create();
        $rm = User::factory()->role(Role::Rm)->create(['manager_id' => $nsm->id]);
        $this->exec = User::factory()->role(Role::Exec)->create(['manager_id' => $rm->id, 'name' => 'Anand']);
        $this->otherExec = User::factory()->role(Role::Exec)->create(['manager_id' => User::factory()->role(Role::Rm)->create(['manager_id' => $nsm->id])->id]);
        $this->support = User::factory()->role(Role::Support)->create();

        $test = $this;
        $this->app->instance(SapReconciliation::class, new class($test) extends SapReconciliation
        {
            public function __construct(private readonly ReconcileTest $t) {}

            public function documents(DocumentType $type, array $uuids): array
            {
                if ($this->t->sapFails) {
                    throw new RuntimeException($this->t->sapFails);
                }

                return array_intersect_key($this->t->sap[$type->value] ?? [], array_flip($uuids));
            }

            public function idsSince(DocumentType $type, string $since): array
            {
                return $this->t->sapIds[$type->value] ?? [];
            }
        });
    }

    private function item(User $owner, string $uuid, string $status, string $type = 'quotation', ?string $sapKey = null, string $recordType = 'other', int $recordId = 1, int $minutesAgo = 600): QueueItem
    {
        static $n = 0;

        return QueueItem::forceCreate([
            'uuid' => $uuid, 'user_id' => $owner->id, 'doc_type' => $type, 'operation' => 'create', 'record_type' => $recordType, 'record_id' => $recordId + 100 * ++$n,
            'record_version' => 1, 'payload' => [], 'status' => $status, 'sap_key' => $sapKey, 'sap_docnum' => $sapKey ? 7000 + $n : null,
            'error' => $status === 'failed' ? 'Invalid BP code' : null, 'posted_at' => $status === 'posted' ? now()->subDays(2) : null,
            'created_at' => now()->subMinutes($minutesAgo), 'updated_at' => now(),
        ]);
    }

    private function as(User $user): static
    {
        return $this->actingAs($user)->withSession([EnsureTwoFactorPassed::SESSION_KEY => true]);
    }

    public function test_every_posting_is_found_in_sap_with_the_same_number_and_total(): void
    {
        Notification::fake();
        $south = Region::create(['name' => 'South']);
        $hyd = Cluster::create(['region_id' => $south->id, 'name' => 'Hyderabad']);
        $acc = Account::forceCreate(['company' => 'HWPL', 'name' => 'Sunrise', 'classification' => 'CORPORATE', 'address' => 'x', 'city' => 'Hyderabad', 'cluster_id' => $hyd->id]);
        $opp = Opportunity::forceCreate(['company' => 'HWPL', 'title' => 'T', 'account_id' => $acc->id, 'principal_id' => Principal::value('id'), 'stage' => 'C',
            'expected_value' => 1, 'expected_close_on' => '2027-03-31', 'source' => 'WEBSITE', 'owner_id' => $this->exec->id]);
        $q1 = QuoteVersion::create(['opportunity_id' => $opp->id, 'quote_no' => 'QT-1', 'version' => 1, 'category' => 'PI', 'status' => 'ISSUED', 'total_net' => 500000]);
        $q2 = QuoteVersion::create(['opportunity_id' => $opp->id, 'quote_no' => 'QT-2', 'version' => 2, 'category' => 'PI', 'status' => 'ISSUED', 'total_net' => 250000]);

        $ok = $this->item($this->exec, 'u-ok', 'posted', sapKey: '501', recordType: 'quote_version');
        $ok->forceFill(['record_id' => $q1->id])->save();
        $total = $this->item($this->exec, 'u-total', 'posted', sapKey: '502', recordType: 'quote_version');
        $total->forceFill(['record_id' => $q2->id])->save();
        $this->item($this->exec, 'u-missing', 'posted', sapKey: '503');
        $this->item($this->exec, 'u-cancel', 'posted', sapKey: '504');
        $this->item($this->otherExec, 'u-other', 'posted', 'business_partner', 'C00777');
        $this->item($this->exec, 'u-failed', 'failed');
        $this->item($this->exec, 'u-new', 'pending', minutesAgo: 5);        // just queued: not listed
        $this->item($this->exec, 'u-stuck', 'pending', minutesAgo: 120);
        $old = $this->item($this->exec, 'u-old', 'posted', sapKey: '400');  // posted before the window: not checked
        $old->forceFill(['posted_at' => now()->subDays(60)])->save();
        $this->sap = [
            'quotation' => ['u-ok' => ['key' => '501', 'cancelled' => false, 'total' => 500000.4], 'u-total' => ['key' => '502', 'cancelled' => false, 'total' => 262500.0],
                'u-cancel' => ['key' => '504', 'cancelled' => true, 'total' => null]],
            'business_partner' => ['u-other' => ['key' => 'C00778', 'cancelled' => false, 'total' => null]],
        ];
        $this->sapIds = ['quotation' => ['u-ok', 'u-total', 'u-cancel', 'u-stranger']];

        $run = app(Reconciler::class)->run();
        $this->assertSame([5, 7, null], [$run->checked, $run->differences, $run->error]);
        $this->assertSame('7 differences in 5 postings: 1 posted, but not found in SAP; 1 in SAP under a different number; 1 cancelled in SAP; 1 total differs from SAP; 1 posting failed; 1 waiting to post for too long; 1 in SAP, not known to the CRM.', $run->summary);
        $t = $run->issues()->where('code', 'total')->sole();
        $this->assertSame([500000.0 / 2, 262500.0], [$t->crm_total, $t->sap_total]);
        $this->assertSame('C00778', $run->issues()->where('code', 'other_number')->sole()->sap_key);
        $this->assertSame('u-stranger', $run->issues()->where('code', 'unknown')->sole()->crm_uuid);
        Notification::assertSentTo($this->support, Escalation::class, fn ($n) => $n->title === 'Check against SAP: 7 differences' && $n->url === '/not-yet-posted?show=check');

        // an Exec sees the differences on their own postings; national roles see all, and the unknown ones
        $this->as($this->exec)->get('/not-yet-posted?show=check')->assertInertia(fn (Assert $p) => $p->component('NotYetPosted/Index')->where('show', 'check')
            ->where('check.run.differences', 7)->has('check.issues', 5)->where('check.issues.0.label', 'Posting failed')->where('check.issues.0.detail', 'Invalid BP code'));
        $this->as($this->support)->get('/not-yet-posted?show=check')->assertInertia(fn (Assert $p) => $p->has('check.issues', 7)->has('check.history', 1)
            ->where('check.issues', fn ($i) => collect($i)->firstWhere('code', 'total')['crmTotal'] == 250000));
    }

    public function test_all_clear_tells_nobody_and_sap_not_ready_says_so(): void
    {
        Notification::fake();
        $this->item($this->exec, 'u-ok', 'posted', sapKey: '501');
        $this->sap = ['quotation' => ['u-ok' => ['key' => '501', 'cancelled' => false, 'total' => 10.0]]];
        $run = app(Reconciler::class)->run();
        $this->assertSame(['The posting checked matches SAP.', 0], [$run->summary, $run->differences]);
        Notification::assertNothingSent();

        $this->sapFails = "SQLSTATE[42S22]: Invalid column name 'U_CRMUUID'.";
        $run = app(Reconciler::class)->run();
        $this->assertSame('SAP is not prepared: the CRM id field (U_CRMUUID) is missing. Run php artisan sap:preflight.', $run->error);
        $this->assertSame([0, 0], [$run->checked, $run->differences]);
        Notification::assertSentTo($this->support, Escalation::class, fn ($n) => $n->title === 'Check against SAP did not run');
        $this->artisan('crm:reconcile')->assertFailed();
        // SAP out of reach: the error quotes the SQL, which names the field, but it is not "not prepared"
        $this->sapFails = 'SQLSTATE[08001]: TCP Provider: Error code 0x2749 (SQL: SELECT TOP 1000 h.U_CRMUUID AS uuid FROM OQUT h)';
        $this->assertSame('SAP could not be read, so nothing was compared. The reason is in the server log for IT.', app(Reconciler::class)->run()->error);
        $this->assertSame(4, ReconciliationRun::count());
        $this->as($this->support)->get('/not-yet-posted?show=check')->assertInertia(fn (Assert $p) => $p->where('check.run.error', fn ($e) => str_starts_with($e, 'SAP could not be read'))
            ->has('check.history', 4)->where('check.history.0.error', true));
    }

    public function test_before_the_first_run(): void
    {
        $this->as($this->exec)->get('/not-yet-posted?show=check')->assertInertia(fn (Assert $p) => $p->where('check.run', null)->has('check.issues', 0));
    }
}
