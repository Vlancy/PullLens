<?php

use App\Services\Reports\DailyActivityReportService;
use App\Support\Reports\ReportPeriod;

test('daily activity lists the newest day first', function () {
    // SQLite casts a date to its year, so the two days sit either side of new year.
    $this->travelTo('2027-01-10 12:00:00');

    $repository = secretScanRepository();
    secretScanPullRequest($repository, ['opened_at' => '2026-12-28 09:00:00']);
    secretScanPullRequest($repository, ['number' => 8, 'opened_at' => '2027-01-05 09:00:00']);

    $days = app(DailyActivityReportService::class)->handle(ReportPeriod::LastMonth);

    expect(array_map(static fn (array $day): string => substr($day['date'], 0, 4), $days))
        ->toBe(['2027', '2026']);
});
