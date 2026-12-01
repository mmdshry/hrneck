@php
    $tones = [
        'no_action' => '#334155',
        'incomplete' => '#B45309',
        'failed' => '#DC2626',
        'passed' => '#047857',
    ];
    $isSingle = $report['mode'] === 'single';
    $preparedFor = __('reports.prepared_for', ['brand' => $report['brand'], 'organization' => $report['organization']]);
    $generatedAt = __('reports.generated_at', ['datetime' => $report['generated_at']]);
    $wordmarkSrc = \App\Domains\AnalyticsReporting\Support\ReportPdf::wordmarkDataUri();
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
  <meta charset="utf-8">
  <title>{{ $report['title'] }}</title>
  @include('reports.partials.styles')
</head>
<body>
  @include('reports.partials.chrome', [
      'headerTitle' => $report['title'],
      'footerLines' => [$preparedFor, __('reports.confidential').' '.$generatedAt],
  ])

  <div class="cover">
    <table class="cover-card" cellspacing="0" cellpadding="0">
      <tr>
        <td class="cover-brand">
          @if($wordmarkSrc)
            <img src="{{ $wordmarkSrc }}" alt="HRneck" width="300" height="70">
          @endif
          <div class="spark"></div>
        </td>
        <td>
          <h1>{{ $report['title'] }}</h1>
          <p>{{ $report['period_label'] }}</p>
          @if($isSingle && $report['org_user'])
            <p>{{ $report['org_user']['name'] }} &lt;{{ $report['org_user']['email'] }}&gt;</p>
          @endif
          <p class="muted">{{ $preparedFor }}</p>
          <p class="muted">{{ $generatedAt }}</p>
        </td>
      </tr>
    </table>
  </div>

  <div class="page">
    <table class="section-head" cellspacing="0" cellpadding="0">
      <tr>
        <td class="section-icon">@include('reports.partials.icon', ['name' => 'summary', 'size' => 16])</td>
        <td class="section-title"><h2>{{ __('reports.contents') }}</h2></td>
      </tr>
    </table>
    <table class="toc" cellspacing="0" cellpadding="0">
      <tbody>
        @foreach($report['contents'] as $item)
          <tr>
            <td class="toc-num">{{ $item['number'] }}</td>
            <td>{{ $item['title'] }}</td>
          </tr>
        @endforeach
      </tbody>
    </table>
  </div>

  @if($isSingle)
    <div class="page">
      <table class="section-head" cellspacing="0" cellpadding="0">
        <tr>
          <td class="section-icon">@include('reports.partials.icon', ['name' => 'summary', 'size' => 16])</td>
          <td class="section-title"><h2>{{ __('reports.org_user_section') }}</h2></td>
        </tr>
      </table>
      @if($report['org_user'])
        <table class="profile" cellspacing="0" cellpadding="0">
          <tr>
            <td><strong>{{ __('reports.col_name') }}</strong><br>{{ $report['org_user']['name'] }}</td>
            <td><strong>{{ __('reports.col_email') }}</strong><br>{{ $report['org_user']['email'] }}</td>
            <td><strong>{{ __('reports.col_group') }}</strong><br>{{ $report['org_user']['group'] !== '' ? $report['org_user']['group'] : __('reports.em_dash') }}</td>
          </tr>
          <tr>
            <td><strong>{{ __('reports.col_department') }}</strong><br>{{ $report['org_user']['department'] !== '' ? $report['org_user']['department'] : __('reports.em_dash') }}</td>
            <td><strong>{{ __('reports.col_job_title') }}</strong><br>{{ $report['org_user']['job_title'] !== '' ? $report['org_user']['job_title'] : __('reports.em_dash') }}</td>
            <td><strong>{{ __('reports.col_org_user_number') }}</strong><br>{{ $report['org_user']['org_user_number'] !== '' ? $report['org_user']['org_user_number'] : __('reports.em_dash') }}</td>
          </tr>
        </table>
      @endif
    </div>
  @endif

  <div class="page">
    <table class="section-head" cellspacing="0" cellpadding="0">
      <tr>
        <td class="section-icon">@include('reports.partials.icon', ['name' => 'summary', 'size' => 16])</td>
        <td class="section-title">
          <h2>{{ __('reports.summary_section_alt', ['number' => $isSingle ? '02' : '01']) }}</h2>
          <div class="muted">{{ $report['period_label'] }}</div>
        </td>
      </tr>
    </table>
    <p>{{ __('reports.assigned_trainings_count') }} <strong>{{ $report['summary']['assigned'] }}</strong></p>
    <p class="muted">{{ $isSingle ? __('reports.share_org_user') : __('reports.share_roster') }}</p>
    <table class="cards" cellspacing="8" cellpadding="0">
      <tr>
        @foreach($report['status_order'] as $key)
          @php $color = $tones[$key]; @endphp
          <td style="border-top: 3px solid {{ $color }};">
            @include('reports.partials.icon', ['name' => $key, 'size' => 18, 'color' => $color])
            <div class="status-label">{{ $report['status_labels'][$key] }}</div>
            <div class="big">{{ $report['summary']['percents'][$key] }}%</div>
            <div class="count-line">{{ __('reports.of_assigned', ['count' => $report['summary']['counts'][$key], 'total' => $report['summary']['assigned']]) }}</div>
            @include('reports.partials.bar', ['percent' => $report['summary']['percents'][$key], 'color' => $color])
          </td>
        @endforeach
      </tr>
    </table>
    @if($isSingle && $report['org_user'])
      <p class="muted" style="margin-top: 10px;">{{ __('reports.remedial_assignments', ['count' => $report['org_user']['remedial_count']]) }}</p>
    @endif
    <p class="legend">{{ __('reports.bars_legend_org_user') }}</p>
  </div>

  @if($isSingle)
    <div class="page">
      <table class="section-head" cellspacing="0" cellpadding="0">
        <tr>
          <td class="section-icon">@include('reports.partials.icon', ['name' => 'training', 'size' => 16])</td>
          <td class="section-title"><h2>{{ __('reports.assignments_section') }}</h2></td>
        </tr>
      </table>
      @if(count($report['assignments']) === 0)
        <p class="empty">{{ __('reports.no_assignments') }}</p>
      @else
        <table class="data" cellspacing="0" cellpadding="0">
          <thead>
            <tr>
              <th>{{ __('reports.col_campaign') }}</th>
              <th>{{ __('reports.col_course') }}</th>
              <th>{{ __('reports.col_group') }}</th>
              <th>{{ __('reports.col_status') }}</th>
              <th>{{ __('reports.col_remedial') }}</th>
              <th>{{ __('reports.col_date') }}</th>
            </tr>
          </thead>
          <tbody>
            @foreach($report['assignments'] as $row)
              <tr>
                <td>{{ $row['campaign'] }}</td>
                <td>{{ $row['course'] }}</td>
                <td>{{ $row['group'] }}</td>
                <td>{{ $row['status_label'] }}</td>
                <td>{{ $row['is_remedial'] ? __('reports.yes') : __('reports.no') }}</td>
                <td>{{ $row['date'] }}</td>
              </tr>
            @endforeach
          </tbody>
        </table>
      @endif
    </div>
  @else
    <div class="page">
      <table class="section-head" cellspacing="0" cellpadding="0">
        <tr>
          <td class="section-icon">@include('reports.partials.icon', ['name' => 'training', 'size' => 16])</td>
          <td class="section-title"><h2>{{ __('reports.org_users_section') }}</h2></td>
        </tr>
      </table>
      @if($report['truncated'])
        <p class="muted">{{ __('reports.org_users_truncated') }}</p>
      @endif
      <p class="muted">{{ __('reports.completion_intro') }}</p>
      @if(count($report['org_users']) === 0)
        <p class="empty">{{ __('reports.no_org_users') }}</p>
      @else
        <table class="data" cellspacing="0" cellpadding="0">
          <thead>
            <tr>
              <th>{{ __('reports.col_name') }}</th>
              <th>{{ __('reports.col_email') }}</th>
              <th>{{ __('reports.col_group') }}</th>
              <th>{{ __('reports.col_assigned') }}</th>
              <th>{{ __('reports.col_passed') }}</th>
              <th>{{ __('reports.col_failed') }}</th>
              <th>{{ __('reports.col_incomplete') }}</th>
              <th>{{ __('reports.col_no_action_short') }}</th>
              <th>{{ __('reports.col_completion') }}</th>
              <th>{{ __('reports.col_remedial') }}</th>
            </tr>
          </thead>
          <tbody>
            @foreach($report['org_users'] as $row)
              <tr>
                <td>{{ $row['name'] }}</td>
                <td>{{ $row['email'] }}</td>
                <td>{{ $row['group'] }}</td>
                <td>{{ $row['assigned'] }}</td>
                <td>{{ $row['passed'] }}</td>
                <td>{{ $row['failed'] }}</td>
                <td>{{ $row['incomplete'] }}</td>
                <td>{{ $row['no_action'] }}</td>
                <td>{{ $row['completion_rate'] }}% ({{ $row['passed'] }}/{{ $row['assigned'] }})</td>
                <td>{{ $row['remedial_count'] }}</td>
              </tr>
            @endforeach
          </tbody>
        </table>
      @endif
    </div>
  @endif
</body>
</html>
