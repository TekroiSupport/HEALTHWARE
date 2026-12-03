<?php

namespace App\Console\Commands;

use App\Domain\Reports\PushSchedule;
use App\Domain\Targets\Period;
use App\Models\ReportSubscription;
use App\Notifications\ReportReady;
use App\Reports\Excel;
use App\Reports\ReportFilters;
use App\Reports\Reports;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Pushes subscribed reports (docs/SPEC.md section 16): each due subscription gets its report as
 * an Excel file, run as its owner sees it now, with an in-app notification.
 */
class PushReports extends Command
{
    protected $signature = 'crm:push-reports';

    protected $description = 'Send the reports people subscribed to (daily, weekly, monthly)';

    public function handle(): int
    {
        $today = now()->toDateString();
        $sent = 0;
        ReportSubscription::with('user')->orderBy('id')->chunkById(200, function ($subs) use ($today, &$sent) {
            foreach ($subs as $s) {
                if (! PushSchedule::due($s->frequency, $today, $s->last_sent_at?->toDateString())) {
                    continue;
                }
                $report = Reports::find($s->code);
                // someone who left, or whose role no longer allows it, gets nothing
                if ($report === null || $s->user === null || ! $s->user->active || ! $report->allows($s->user)) {
                    continue;
                }
                $period = PushSchedule::period($s->frequency, $today);
                [$from, $to] = Period::dates($period);
                $fl = $s->filters ?? [];
                $f = new ReportFilters($period, $from, $to, $fl['region'] ?? null, $fl['cluster'] ?? null, $fl['principal'] ?? null, $fl['owner'] ?? null);
                try {
                    $file = 'report-pushes/'.$s->user_id.'/'.now()->format('YmdHis')."-{$s->id}.xlsx";
                    Storage::disk('local')->makeDirectory(dirname($file));
                    $name = Excel::write($report, $s->user, $f, Storage::disk('local')->path($file));
                    $id = DB::table('report_pushes')->insertGetId(['report_subscription_id' => $s->id, 'user_id' => $s->user_id, 'file' => $file, 'file_name' => $name, 'created_at' => now()]);
                    $s->user->notify(new ReportReady($id, "{$report->code()} {$report->title()}", $f->label()));
                    $s->update(['last_sent_at' => now()]);
                    $sent++;
                } catch (Throwable $e) {
                    report($e);
                    $this->warn("Report {$s->code} for user {$s->user_id} failed: {$e->getMessage()}");
                }
            }
        });
        // pushed files are kept 90 days
        foreach (DB::table('report_pushes')->where('created_at', '<', now()->subDays(90))->limit(5000)->get() as $old) {
            Storage::disk('local')->delete($old->file);
            DB::table('report_pushes')->where('id', $old->id)->delete();
        }
        $this->info("Sent {$sent} reports.");

        return self::SUCCESS;
    }
}
