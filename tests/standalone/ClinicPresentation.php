<?php
// CLI-only synthetic initController → view probe. No framework bootstrap or database.
namespace CodeIgniter\HTTP { class RequestInterface {} class ResponseInterface {} }
namespace Psr\Log { class LoggerInterface {} }
namespace CodeIgniter {
    class Controller {
        public function initController(
            HTTP\RequestInterface $request,
            HTTP\ResponseInterface $response,
            \Psr\Log\LoggerInterface $logger
        ) {}
    }
}
namespace App\Libraries { class IonAuth { public function loggedIn() { return false; } } }

namespace Config {
    class Services
    {
        public static ?int $id;
        public static array $data;
        public static $settings;
        public static function renderer() { return new self(); }
        public static function session() { return new self(); }
        public static function settings() { return self::$settings; }
        public function getData() { return self::$data; }
        public function setVar($key, $value) { self::$data[$key] = $value; }
        public function get($key) {
            return match ($key) {
                'active_clinic_id' => self::$id,
                'global_mode' => self::$id === null,
            };
        }
    }
}

namespace App\Models {
    class SettingsModel
    {
        public static array $rows;
        public static array $reads;
        private bool $scoped = true;
        public function withoutTenantScope() { $this->scoped = false; return $this; }
        public function getGlobalSettings() { return $this->read(0); }
        public function getAllSettings() {
            expectSame($this->scoped, true, 'tenant read uses scoped model');
            return $this->read(\Config\Services::$id);
        }
        private function read($id) {
            self::$reads[] = $id;
            if ($id === 3) throw new \RuntimeException('synthetic private read failure');
            return self::$rows[$id] ?? [];
        }
    }
    class ClinicModel
    {
        public static array $rows;
        public static array $reads;
        public function find($id) {
            self::$reads[] = $id;
            return self::$rows[$id] ?? null;
        }
    }
}

namespace {
    use App\Models\{ClinicModel, SettingsModel};
    use Config\Services;
    use CodeIgniter\HTTP\{RequestInterface, ResponseInterface};

    if (PHP_SAPI !== 'cli') exit;
    $app = dirname(__DIR__, 2) . '/app/';
    require $app . 'Controllers/BaseController.php';
    require $app . 'Libraries/ViewPermissionScope.php';
    require $app . 'Services/SettingsService.php';
    require $app . 'Helpers/settings_helper.php';

    function helper($name) {}
    function log_message($level, $message) { expectSame($message, 'SETTINGS_LOAD_FAILED', 'private failure'); }
    function service($name) { return match ($name) {
        'localeResolver' => null, 'session' => Services::session(),
    }; }
    function view($name, $data) { return json_encode($data['clinic'], JSON_THROW_ON_ERROR); }
    function expectSame($actual, $expected, $case) {
        if ($actual !== $expected) throw new RuntimeException($case);
    }

    class Probe extends App\Controllers\BaseController
    {
        protected function applyRuntimeTimezone(): void {}
        protected function applyLocaleContext(RequestInterface $request): void {}
        public function render(array $data = []) {
            return json_decode($this->view('probe', $data), true, 512, JSON_THROW_ON_ERROR);
        }
    }

    function startProbe(?int $id, array $settings, array $clinics = []): Probe {
        Services::$id = $id;
        Services::$data = SettingsModel::$reads = ClinicModel::$reads = [];
        SettingsModel::$rows = [$id ?? 0 => $settings];
        ClinicModel::$rows = $clinics;
        Services::$settings = new App\Services\SettingsService();
        $probe = new Probe();
        $probe->initController(new RequestInterface(), new ResponseInterface(), new Psr\Log\LoggerInterface());
        return $probe;
    }

    $fields = ['address'=>'A', 'phone'=>'01', 'email'=>'a@example.invalid',
        'website'=>'example.invalid', 'logo_path'=>'logo', 'tagline'=>'أ'];
    $settings = [];
    foreach ($fields as $key => $value) $settings['clinic_' . $key] = $value;
    $rows = [1 => ['name'=>'One'], 2 => ['name'=>'Two']];
    foreach ([
        'configured' => [['clinic_name'=>'Configured'], 'Configured', []],
        'whitespace' => [['clinic_name'=>' '], 'One', [1, 1]],
        'missing' => [[], 'One', [1, 1]],
        'blank' => [['clinic_name'=>''], 'One', [1, 1]],
        'null' => [['clinic_name'=>null], 'One', [1, 1]],
    ] as $case => [$name, $expected, $reads]) {
        $probe = startProbe(1, $name + $settings, $rows);
        expectSame(Services::$data['clinic'], ['name'=>$expected] + $fields, "$case init");
        expectSame($probe->render(), Services::$data['clinic'], "$case view");
        expectSame(SettingsModel::$reads, [1], "$case settings");
        expectSame(ClinicModel::$reads, $reads, "$case fallback");
        echo "$case settings=1 finds=" . count($reads) . PHP_EOL;
    }

    $probe = startProbe(1, [], $rows);
    $override = ['name'=>'', 'extra'=>true];
    expectSame($probe->render(['clinic'=>$override]), $override, 'explicit override');
    expectSame(ClinicModel::$reads, [1], 'override skips view lookup');
    ClinicModel::$rows[1]['name'] = 'Renamed';
    expectSame($probe->render()['name'], 'Renamed', 'same ID rename');
    ClinicModel::$rows = [];
    expectSame($probe->render()['name'], '', 'no longer available');
    ClinicModel::$rows = $rows;
    expectSame($probe->render()['name'], 'One', 'recovered');
    Services::$id = 2;
    expectSame($probe->render()['name'], 'Two', 'fresh fallback ID');
    Services::$id = null;
    expectSame($probe->render()['name'], '', 'lost context');
    expectSame(ClinicModel::$reads, [1, 1, 1, 1, 2], 'fallback sequence');

    $probe = startProbe(null, []);
    expectSame($probe->render()['name'], '', 'global mode');
    foreach ([[1,'First'], [1,'Updated'], [2,'Second'], [0,'Global'], [1,'Back']] as [$id, $name]) {
        Services::$id = $id ?: null;
        SettingsModel::$rows[$id] = ['clinic_name'=>$name, 'clinic_address'=>$name];
        if ($name === 'Updated') settings()->reloadSettings();
        expectSame(settings()->get('clinic_address'), $name, 'direct read before clinic presentation');
        $info = $probe->render();
        expectSame([$info['name'], $info['address']], [$name, $name], 'reload after switch');
        expectSame($probe->render(), $info, 'unchanged context');
    }
    expectSame(SettingsModel::$reads, [0, 1, 1, 2, 0, 1], 'reload sequence');
    expectSame(ClinicModel::$reads, [], 'configured and global');
    $probe = startProbe(1, ['clinic_name'=>'First'] + $settings, $rows);
    Services::$id = 3;
    expectSame($probe->render(), ['name'=>''] + array_fill_keys(array_keys($fields), ''), 'failed switch clears all details');
    Services::$id = 2;
    expectSame($probe->render(), ['name'=>'Two'] + array_fill_keys(array_keys($fields), ''), 'fresh fallback after failure');
    Services::$id = 1;
    expectSame($probe->render(), ['name'=>'First'] + $fields, 'restored context');
    expectSame(SettingsModel::$reads, [1, 3, 2, 1], 'one load per context');
    echo "Override, rename, recovery, switches and global mode passed.\n";
}
