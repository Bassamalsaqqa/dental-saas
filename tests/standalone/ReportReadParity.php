<?php
declare(strict_types=1);

// Instrument the actual report routes with the database-free Studio fixture.
require __DIR__ . '/ReportWorkspace.php';

foreach (['en', 'ar'] as $locale) {
    foreach (['Reports', 'TenantMisc', 'Studio', 'Finance', 'FinanceDay', 'Treatment', 'UI', 'Examination'] as $file) {
        foreach (require APPPATH . "Language/$locale/$file.php" as $key => $value) {
            $labels["$file.$key"] = $value;
        }
    }
    foreach (['overview', 'patients', 'appointments', 'treatments', 'examinations'] as $type) {
        $fixture = new Fixture();
        $fixture->query = ['report_type'=>$type, 'date_mode'=>'custom',
            'custom_from'=>'2026-01-15', 'custom_to'=>'2026-03-03'];
        if ($type === 'patients') $fixture->query['patient_id'] = '71';
        $html = $fixture->index();
        check($fixture->status === 200 && str_contains($html, 'reports-summary'), "$type screen");
        check($fixture->monthlyReads === (int) ($type === 'examinations') && !$fixture->ageReads,
            "$type only reads visible breakdowns");
        if ($type === 'patients') {
            check($fixture->reportReads === 1 && str_contains($html, '<strong>42</strong>'),
                'registrations include missing gender without a second period count');
        }
        $fixture->monthlyReads = 0;
        [$status, $chart] = $fixture->getChartData();
        check($status === 200, "$type chart");
        if ($type === 'patients') {
            check($fixture->ageReads === 1 && isset($chart['age_groups']['65+'])
                && $chart['new_vs_returning'] === ['new'=>42, 'returning'=>17]
                && $chart['_detail_tables'][0]['row_count'] === 42, 'chart cohorts and detail count');
        } else {
            $months = $type === 'overview' ? $chart['charts']['monthly_patients'] : $chart["monthly_$type"];
            check($fixture->monthlyReads === 1 && array_column($months, 'month_key') === ['2026-01','2026-02','2026-03']
                && array_column($months, 'count') === [0,0,0], "$type complete chart contract");
        }
        if ($type === 'overview') {
            $fixture->monthlyReads = 0;
            $fixture->query['format'] = 'csv';
            check($fixture->export() === '/file/download/92' && !$fixture->monthlyReads
                && str_contains(end($fixture->files), '6543.21'), 'export reads only summary inputs');
        }
    }
}
echo "EN/AR screen, chart and export aggregate read parity passed.\n";
