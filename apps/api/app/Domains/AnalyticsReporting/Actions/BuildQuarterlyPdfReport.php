<?php

namespace App\Domains\AnalyticsReporting\Actions;

use App\Domains\AnalyticsReporting\Support\ReportPdf;
use App\Support\OrgTimezone;
use Illuminate\Support\Facades\Storage;

class BuildQuarterlyPdfReport
{
    public function __construct(
        private readonly BuildBusinessReportMetrics $businessMetrics,
        private readonly BuildOrgUserReportMetrics $orgUserMetrics,
    ) {}

    /**
     * @param  array{
     *   include_training?: bool,
     *   timezone?: string,
     *   period_type?: string,
     *   mode?: string,
     *   org_user_id?: int|null,
     *   group_id?: int|null,
     *   org_user_ids?: list<int>
     * }  $options
     * @return array{path: string, absolute: string, metrics: array<string, mixed>}
     */
    public function handle(string $periodKey, string $scope = 'business', array $options = []): array
    {
        $safePeriodKey = preg_replace('/[^0-9A-Za-z\-]/', '', $periodKey) ?? '';
        if ($safePeriodKey === '' || ! preg_match('/^\d{4}-(?:0[1-9]|1[0-2]|Q[1-4])$/', $safePeriodKey)) {
            throw new \InvalidArgumentException('Invalid report period key.');
        }

        $includeTraining = $options['include_training'] ?? true;
        $timezone = $options['timezone'] ?? null;
        if (! is_string($timezone) || trim($timezone) === '') {
            $timezone = OrgTimezone::current();
        }

        if ($scope === 'user') {
            $report = $this->orgUserMetrics->handle($safePeriodKey, $timezone, [
                'mode' => $options['mode'] ?? 'single',
                'org_user_id' => $options['org_user_id'] ?? null,
                'group_id' => $options['group_id'] ?? null,
                'org_user_ids' => $options['org_user_ids'] ?? [],
                'include_training' => (bool) $includeTraining,
            ]);
            $html = view('reports.user', ['report' => $report])->render();
            $suffix = ($options['mode'] ?? 'single') === 'list'
                ? 'list'
                : (string) ($options['org_user_id'] ?? 'org_user');
            $suffix = preg_replace('/[^0-9A-Za-z\-]/', '', $suffix) ?: 'org_user';
            $relative = 'reports/'.(tenant('id') ?: 'central').'/'.$safePeriodKey.'-user-'.$suffix.'.pdf';
        } else {
            $report = $this->businessMetrics->handle($safePeriodKey, $timezone, (bool) $includeTraining);
            $html = view('reports.quarterly', ['report' => $report])->render();
            $relative = 'reports/'.(tenant('id') ?: 'central').'/'.$safePeriodKey.'-'.$scope.'.pdf';
        }

        Storage::disk('local')->put($relative, ReportPdf::render($html));

        return [
            'path' => $relative,
            'absolute' => Storage::disk('local')->path($relative),
            'metrics' => $report,
        ];
    }
}
