"""Compare isolated PHP rendering only. Run from the checkout root, no CI or database boot."""
import json
from pathlib import Path
import statistics
import subprocess
import tempfile

root = Path.cwd()
base = 'a6635a7b0b7b3e07c57b1e47b4a5e335ddc0f340'
fixture = (root / 'tests/standalone/ReportWorkspace.php').read_text()
fixture = fixture[:fixture.index("        $fixture = new Fixture();")]
fixture = fixture.replace("__DIR__ . '/../../app/'", "getcwd() . '/app/'")
fixture = fixture.replace("require APPPATH . 'Controllers/Reports.php';", "require $argv[1];")
fixture = fixture.replace('include APPPATH . "Views/$name.php"', 'include $GLOBALS["argv"][2]')
fixture = fixture.replace("if ($limit === 300) \\session()->patientReads++;", """
            if ($limit === 300) {
                \\session()->patientReads++;
                return array_map(fn($id) => ['id'=>$id, 'patient_number'=>"P$id", 'first_name'=>"Synthetic",
                    'last_name'=>"Test $id", 'phone'=>"555$id"], range(1,300));
            }
""")
fixture += """
        for ($i = 0; $i <= 5; $i++) {
            $fixture = new Fixture();
            $fixture->query = ['report_type'=>'appointments', 'date_range'=>'1'];
            $start = hrtime(true);
            $html = $fixture->index();
            $elapsed = (hrtime(true) - $start) / 1000000;
            check($fixture->status === 200 && str_contains($html, 'data-studio-patient-picker'), 'render');
        }
        echo json_encode([$locale, strlen($html), $fixture->patientReads, $fixture->reportReads, $elapsed]), PHP_EOL;
    }
}
"""
paths = ['app/Controllers/Reports.php', 'app/Views/reports/content.php']
samples = {}
with tempfile.TemporaryDirectory(prefix='reports-d-') as tmp:
    script = Path(tmp) / 'measure.php'
    script.write_text(fixture)
    old = []
    for path in paths:
        copy = Path(tmp) / Path(path).name
        copy.write_bytes(subprocess.check_output(['git', 'show', f'{base}:{path}']))
        old.append(copy)
    for pair in range(30):
        for name, files in ([('before', old), ('after', paths)][::1 if pair % 2 else -1]):
            lines = subprocess.check_output(['php', '-n', script, *files], text=True).splitlines()
            for line in lines:
                locale, size, preload, counts, ms = json.loads(line)
                samples.setdefault((locale, name, size, preload, counts), []).append(ms)
for key, values in sorted(samples.items()):
    assert len(values) == 30
    print(*key, len(values), round(statistics.median(values), 3), round(sorted(values)[28], 3))
