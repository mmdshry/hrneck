<?php

use App\Domains\AnalyticsReporting\Actions\DispatchDueReportSchedules;
use App\Domains\Campaigns\Actions\LaunchDueScheduledCampaigns;
use App\Domains\Ticketing\Jobs\PollTicketingEmailReadersJob;
use App\Domains\Ticketing\Jobs\ProcessTicketEscalationsJob;
use App\Domains\Ticketing\Jobs\SendDelayedTicketNotificationsJob;
use App\Models\Tenant;
use App\Support\Storage\BackfillStorageLedger;
use App\Support\Storage\StorageLedger;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Stancl\Tenancy\Facades\Tenancy;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('hrneck:dispatch-report-schedules', function (DispatchDueReportSchedules $dispatcher) {
    $total = 0;
    foreach (Tenant::query()->cursor() as $tenant) {
        Tenancy::initialize($tenant);
        $total += $dispatcher->handle();
        Tenancy::end();
    }
    $this->info("Dispatched {$total} scheduled report(s).");
})->purpose('Send due tenant report schedules via SMTP');

Artisan::command('hrneck:launch-scheduled-campaigns', function (LaunchDueScheduledCampaigns $launcher) {
    $total = 0;
    foreach (Tenant::query()->cursor() as $tenant) {
        Tenancy::initialize($tenant);
        $total += $launcher->handle();
        Tenancy::end();
    }
    $this->info("Launched {$total} scheduled training campaign(s).");
})->purpose('Launch training campaigns whose start time has arrived');

Artisan::command('subscriptions:backfill-storage', function (BackfillStorageLedger $backfill) {
    $total = 0;
    foreach (Tenant::query()->get() as $tenant) {
        Tenancy::initialize($tenant);
        $total += $backfill->handle((string) $tenant->id);
        Tenancy::end();
    }
    $this->info("Recorded {$total} existing upload(s) in the storage ledger.");
})->purpose('Add existing uploads to the organization storage ledger');

Artisan::command('subscriptions:prune-unlinked-storage', function (StorageLedger $ledger) {
    $removed = 0;
    foreach (Tenant::query()->pluck('id') as $tenantId) {
        $removed += $ledger->pruneUnlinked((string) $tenantId, now()->subHours(24));
    }
    $this->info("Removed {$removed} unlinked staged upload(s) older than 24 hours.");
})->purpose('Delete staged uploads that were never linked to a record');

Schedule::command('subscriptions:prune-unlinked-storage')->hourly()->withoutOverlapping();
Schedule::command('hrneck:launch-scheduled-campaigns')->everyMinute()->withoutOverlapping();
Schedule::command('hrneck:dispatch-report-schedules')->hourly();
Schedule::command('hrneck:prune-report-archives')->daily();
Schedule::command('hrneck:prune-activity-logs')->daily();
Schedule::command('hrneck:expire-trial-subscriptions')->hourly()->withoutOverlapping();
Schedule::job(new ProcessTicketEscalationsJob)->everyMinute();
Schedule::job(new SendDelayedTicketNotificationsJob)->everyMinute();
Schedule::job(new PollTicketingEmailReadersJob)->everyMinute();
