<?php
declare(strict_types=1);

// php -n tests/standalone/ReportNavigation.php. Reuse the database-free Studio fixture.
namespace CodeIgniter\Database {
    final class RawSql {
        public function __construct(public string $expression) {}
    }
}

namespace {
    require __DIR__ . '/ReportWorkspace.php';

    final class DetailRows extends CodeIgniter\Database\BaseBuilder {
        public array $matches = [];
        public function orWhere($field, $value) {
            $this->matches[] = [$field, $value];
            return $this;
        }
        public function getResultArray() {
            return [['id'=>71, 'patient_id'=>'P501', 'full_name'=>'Synthetic']];
        }
    }

    foreach (['en', 'ar'] as $locale) {
        foreach (['ReportNavigation','TenantMisc','Treatment','Studio'] as $file) {
            foreach (require APPPATH . "Language/$locale/$file.php" as $key => $value) {
                $labels["$file.$key"] = $value;
            }
        }
        $fixture = new Fixture();
        $today = new DateTimeImmutable('today');
        foreach (['1'=>'Y-m-d', 'month'=>'Y-m-01'] as $range => $format) {
            $fixture->query = ['date_range'=>(string) $range, 'compare_mode'=>'previous_period'];
            $html = $fixture->index();
            $scope = filters($html);
            check($scope['custom_from'] === $today->format($format)
                && $scope['custom_to'] === $today->format('Y-m-d') && $scope['date_mode'] === 'custom',
                'detail and export replay exact dates');
            check(str_contains($html, esc(lang('ReportNavigation.month')))
                && str_contains($html, esc(lang('ReportNavigation.today'))), 'localized periods');
            [, $data] = $fixture->getChartData();
            check($data['_filters']['compare_end_date'] === date('Y-m-d', strtotime($scope['custom_from'].' -1 day')),
                'comparison ends before applied period');
        }
        $rows = new DetailRows();
        $fixture->permission = false;
        (new ReflectionProperty(App\Controllers\Reports::class, 'db'))->setValue($fixture, $rows);
        $fixture->query = ['report_type'=>'patients', 'table_id'=>'patients', 'date_range'=>'1'];
        foreach ([true, false] as $allowed) {
            $fixture->directory = $allowed;
            [$status, $page] = $fixture->getDetailData();
            check($status === 200 && ($page['rows'][0]['row_href'] ?? null) === ($allowed ? '/patient/71' : null),
                'patient permission and internal identifier');
            check(str_contains($fixture->index(), 'href="/patient/71" target="_blank" rel="noopener"') === $allowed,
                'rendered link retains the report');
        }
        $fixture->query = ['report_type'=>'treatments', 'table_id'=>'treatments',
            'q'=>lang('Treatment.status_values')['active']];
        [$status, $page] = $fixture->getDetailData();
        check($status === 200 && in_array(['r.status','active'], $rows->matches, true)
            && !isset($page['rows'][0]['row_href']), 'localized search and restricted treatment link');
    }
    echo "EN/AR report periods, localized search and permitted record navigation passed\n";
}
