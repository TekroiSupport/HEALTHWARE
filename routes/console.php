<?php

use Illuminate\Support\Facades\Schedule;

/*
 * Scheduled jobs. On the server, `php artisan schedule:work` runs as a service
 * (docs/SPEC.md section 20).
 */

// Pop-up reminders for activities starting within 30 minutes (section 14)
Schedule::command('crm:send-reminders')->everyMinute()->withoutOverlapping();

// Leads not acted on and approvals waiting over 24 hours (sections 7.1 and 9.4)
Schedule::command('crm:send-escalations')->hourly()->withoutOverlapping();

// SAP cache (docs/SPEC.md section 2.1); each command does nothing until the SAP connection is configured
Schedule::command('crm:sync-items')->everyFifteenMinutes()->withoutOverlapping();
Schedule::command('crm:sync-sales-employees')->hourly()->withoutOverlapping();
Schedule::command('crm:sync-partners')->everyFiveMinutes()->withoutOverlapping();

// the forecast is frozen when each month begins (section 10)
Schedule::command('crm:forecast-snapshot')->monthlyOn(1, '00:15')->timezone(config('app.timezone'))->withoutOverlapping();

// Reports people subscribed to, every morning before the working day (section 16)
Schedule::command('crm:push-reports')->dailyAt('07:10')->timezone(config('app.timezone'))->withoutOverlapping();

// Universe fit scores, every night: doctors' KOL status and SAP links change outside the profile (section 23.2)
Schedule::command('crm:fit-scores')->dailyAt('02:20')->timezone(config('app.timezone'))->withoutOverlapping();

// Tender key dates: reminders each morning (section 23.4)
Schedule::command('crm:tender-reminders')->dailyAt('08:05')->timezone(config('app.timezone'))->withoutOverlapping();

// follow-up drafts for quiet leads and opportunities, before the day starts (docs/SPEC.md section 14)
Schedule::command('crm:draft-follow-ups')->dailyAt('03:10')->timezone(config('app.timezone'))->withoutOverlapping();

// the daily digest (docs/SPEC.md section 17; prototype "Daily digest · 07:30")
Schedule::command('crm:send-digests')->dailyAt(config('crm.digest_time'))->timezone(config('app.timezone'))->withoutOverlapping();

// the CRM's postings against SAP, each night (docs/SPEC.md section 6)
Schedule::command('crm:reconcile')->dailyAt('02:40')->timezone(config('app.timezone'))->withoutOverlapping();

// postings to SAP left behind by a stopped worker are posted again (docs/SPEC.md section 6)
Schedule::command('crm:queue-sweep')->everyFiveMinutes()->withoutOverlapping();
