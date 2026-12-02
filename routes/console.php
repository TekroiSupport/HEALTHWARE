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
