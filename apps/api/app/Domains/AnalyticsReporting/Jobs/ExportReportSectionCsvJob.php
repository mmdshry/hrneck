<?php

namespace App\Domains\AnalyticsReporting\Jobs;

use App\Domains\AnalyticsReporting\Actions\BuildOrgDetailedReport;
use App\Domains\AnalyticsReporting\Models\ReportArchive;
use App\Domains\Realtime\Support\LiveTopics;
use App\Domains\Realtime\Support\PublishLive;
use App\Support\OrgTimezone;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Stancl\Tenancy\Facades\Tenancy;

class ExportReportSectionCsvJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * @param  array<string, mixed>  $filters
     */
    public function __construct(
        public string $tenantId,
        public string $section,
        public array $filters = [],
    ) {}

    public function handle(BuildOrgDetailedReport $reports): void
    {
        $ownsTenancy = tenant() === null;
        if ($ownsTenancy) {
            Tenancy::initialize($this->tenantId);
        }

        try {
            $filters = $this->filters;
            foreach (['from', 'to'] as $key) {
                if (is_string($filters[$key] ?? null) && $filters[$key] !== '') {
                    $filters[$key] = Carbon::parse($filters[$key])->utc();
                }
            }

            $relative = 'reports/'.$this->tenantId.'/csv-'.$this->section.'-'.Str::uuid().'.csv';
            $absolute = Storage::disk('local')->path($relative);
            $directory = dirname($absolute);
            if (! is_dir($directory)) {
                mkdir($directory, 0775, true);
            }

            $reports->writeCsvFile($this->section, $filters, $absolute);

            $from = $filters['from'] ?? null;
            $to = $filters['to'] ?? null;
            $periodKey = $from instanceof Carbon && $to instanceof Carbon
                ? $from->toDateString().'..'.$to->toDateString()
                : 'all';

            ReportArchive::query()->create([
                'name' => 'CSV '.Str::headline($this->section),
                'scope' => 'csv',
                'period_type' => 'range',
                'period_key' => $periodKey,
                'format' => 'csv',
                'disk_path' => $relative,
                'timezone' => OrgTimezone::current(),
                'options' => ['section' => $this->section],
                'status' => 'ready',
                'generated_at' => now(),
            ]);

            PublishLive::org([LiveTopics::REPORTS_EXPORT]);
        } finally {
            if ($ownsTenancy) {
                Tenancy::end();
            }
        }
    }
}
