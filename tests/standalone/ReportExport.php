<?php
declare(strict_types=1);

// Invoked by ReportExport.cjs in a fresh CLI process, without CI bootstrap or DB.
namespace CodeIgniter { class Controller { protected $response; } }
namespace CodeIgniter\Filters { interface FilterInterface {} }
namespace CodeIgniter\HTTP { interface RequestInterface {} }
namespace CodeIgniter\Exceptions {
    class PageNotFoundException extends \RuntimeException {
        public static function forPageNotFound(): self { return new self(); }
    }
}
namespace App\Libraries {
    class IonAuth {
        public function loggedIn(): bool { return true; }
        public function getUserId(): int { return 7; }
    }
}
namespace CodeIgniter\Database {
    class BaseBuilder {
        private array $criteria = [];
        public function builder(): self { return $this; }
        public function where($key, $value): self { $this->criteria[$key] = $value; return $this; }
        public function select(): self { return $this; }
        public function orderBy(): self { return $this; }
        public function get(): self { return $this; }
        public function getResultArray(): array
        {
            check($this->criteria === ['clinic_id'=>31, 'created_at >='=>'2026-01-01',
                'created_at <='=>'2026-01-31 23:59:59'], 'clinic and period');
            return [['id'=>71, 'first_name'=>'Fixture & مثال', 'last_name'=>'Sample']];
        }
    }
}
namespace {
    if (PHP_SAPI !== 'cli') exit(1);
    foreach (['Controllers/BaseController','Controllers/Reports','Libraries/ReportOptions','Filters/PermissionFilter','Services/StorageService'] as $file) {
        require __DIR__ . '/../../app/' . $file . '.php';
    }
    function check(bool $ok, string $case): void {
        if (!$ok) throw new RuntimeException($case);
    }
    function lang($key) { return $key; }
    function log_message($level, $message) {
        if ($level === 'error') throw new RuntimeException($message);
    }
    function base_url($path) { return '/' . $path; }
    function session() { return $GLOBALS['fixture']; }
    function redirect() { return session(); }
    function service($name) { return session(); }

    final class Fixture implements CodeIgniter\HTTP\RequestInterface {
        public bool $allowed = true;
        public bool $json = false;
        public array $checks = [];
        public ?int $clinic = 31;
        public array $writes = [];
        public int $status = 200;
        public function __construct(public string $method, public array $post) {}
        public function getUri() { return $this; }
        public function getPath() { return '/reports/export'; }
        public function hasHeader($key) { return $this->json && $key === 'Accept'; }
        public function getHeaderLine() { return 'application/json'; }
        public function getLocale() { return 'en'; }
        public function getMethod() { return $this->method; }
        public function getPost($key) { return $this->post[$key] ?? null; }
        public function get($key) { return $key === 'active_clinic_id' ? $this->clinic : null; }
        public function hasPermission(...$args) {
            $this->checks[] = $args;
            return $this->allowed;
        }
        public function setStatusCode($status) { $this->status = $status; return $this; }
        public function setJSON($data) { return [$this->status, $data]; }
        public function to($path) { return $path === '/' ? $this : $path; }
        public function with($key, $message) { return ['/', $key]; }
        public function storeReport($chunks, $name, $clinic, $format) {
            $this->writes[] = [$name, $clinic, $format, implode('', iterator_to_array($chunks, false))];
            return ['id'=>92];
        }
    }
    final class ExportController extends App\Controllers\Reports {
        public function __construct(Fixture $fixture, object $storage) {
            $this->request = $this->response = $fixture;
            $this->storageService = $storage;
            $this->patientModel = new CodeIgniter\Database\BaseBuilder();
        }
    }
    final class DisabledStorage extends App\Services\StorageService {
        public function __construct() { $this->planGuard = $this; }
        public function canExportReport(...$args) {
            check($args === [31,false], 'activity export entitlement');
            return false;
        }
    }
    function dispatch(Fixture $request, ?object $storage = null) {
        $denial = (new App\Filters\PermissionFilter())->before($request, ['reports','export']);
        check($request->checks === [[7,'reports','export']], 'authority');
        return $denial ?? (new ExportController($request, $storage ?? $request))->export();
    }

    $forms = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
    check(array_column($forms, 'format') === ['pdf','excel'], 'workspace actions');
    foreach (['GET','POST'] as $method) {
        $fixture = new Fixture($method, $forms[0]);
        $fixture->allowed = false;
        check(dispatch($fixture) === ['/','error'] && !$fixture->writes, 'browser permission');
        $fixture = new Fixture($method, $forms[0]);
        $fixture->allowed = false;
        $fixture->json = true;
        [$status, $body] = dispatch($fixture);
        check($status === 403 && $body['error']['code'] === 'forbidden' && !$fixture->writes, 'permission');
    }
    $fixture = new Fixture('GET', []);
    check(dispatch($fixture) === [405,['error'=>'EXPORT_REQUIRES_POST']] && !$fixture->writes, 'GET');
    $fixture = new Fixture('POST', $forms[0]);
    $fixture->clinic = null;
    check(dispatch($fixture) === [403,['error'=>'TENANT_CONTEXT_REQUIRED']] && !$fixture->writes, 'context');
    $fixture = new Fixture('POST', $forms[0]);
    try {
        dispatch($fixture, new DisabledStorage());
        throw new RuntimeException('Expected concealed export');
    } catch (CodeIgniter\Exceptions\PageNotFoundException) {}

    foreach ([...$forms, ['format'=>'csv'] + $forms[1]] as $post) {
        $fixture = new Fixture('POST', $post);
        check(dispatch($fixture) === '/file/download/92' && count($fixture->writes) === 1, 'redirect');
        [$name, $clinic, $format, $content] = $fixture->writes[0];
        $html = $post['format'] === 'pdf';
        check($clinic === 31 && $format === ($html ? 'html' : $post['format']), 'storage');
        check(preg_match('/^report_patients_\d{4}-\d{2}-\d{2}\./', $name) === 1
            && str_ends_with($name, $html ? '.html' : '.csv'), 'filename');
        check($html ? str_starts_with($content, '<!DOCTYPE html>') && str_contains($content, 'Fixture &amp; مثال Sample')
            : str_contains($content, '71,"Fixture & مثال",Sample,'), 'generated rows');
    }
    echo "Reports workspace, GET, three POST formats and six denials passed\n";
}
