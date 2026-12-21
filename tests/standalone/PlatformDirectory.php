<?php

declare(strict_types=1);

// No bootstrap, database, network or persistent session.
use App\Libraries\RecordChanged;
use App\Services\PlatformAccountReview;
use App\Services\PlatformDirectoryWindow;

require __DIR__.'/../../app/Libraries/RecordChanged.php';
require __DIR__.'/../../app/Services/PlatformAccountReview.php';
require __DIR__.'/../../app/Services/PlatformDirectoryWindow.php';

function check(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

function config(string $name): object
{
    check($name === 'IonAuth', 'Unexpected configuration');
    return (object) ['identity'=>'email'];
}

function session(?string $key = null): mixed
{
    static $store;
    $store ??= new class {
        public array $values = ['user_id'=>7, 'global_mode'=>true];
        public int $writes = 0;
        public function set(string $key, mixed $value): void
        {
            $this->values[$key] = $value;
            ++$this->writes;
        }
    };
    return $key === null ? $store : ($store->values[$key] ?? null);
}

foreach ([
    ['Same', 'same', 'Same', 'عيادة', 'alpha'],
    [[], ['Same'], ['alpha', 'Beta'], ['Same'], ['عيادة'], ['Z'], ['alpha', 'Alpha']],
    [0.0, 9.5, 9.0, 0.0, 120.0 / 12],
    ['2', '10', '01', '1', '12'],
    ['Clinic Staff', 'Super Admin', 'User'],
] as $values) {
    $source = [];
    for ($id = 1; $id <= 521; ++$id) {
        $source[] = [$id, $id % 7, $values[$id % count($values)]];
    }
    foreach ([true, false] as $ascending) {
        $sorted = $source;
        usort($sorted, static fn($a, $b) => $b[1] <=> $a[1] ?: $b[0] <=> $a[0]);
        usort($sorted, static fn($a, $b) => $ascending ? $a[2] <=> $b[2] : $b[2] <=> $a[2]);
        foreach ([[0,1],[0,100],[50,200],[210,100],[250,100],[400,100],[519,200],[521,1]] as [$start,$size]) {
            $window = new PlatformDirectoryWindow(count($source), $start, $size, $ascending);
            foreach ($source as [$id,$created,$key]) $window->consider($id, $created, $key);
            check($window->count() <= min($start+$size, count($source)-$start), 'Excess sort keys');
            check($window->pageIds() === array_column(array_slice($sorted, $start, $size), 0), "Wrong page $start/$size");
        }
    }
}

$snapshots = [];
for ($id = 11; $id <= 210; ++$id) {
    $snapshots[$id] = ['user'=>['email'=>"$id@example.test", 'password'=>'fixture-only', 'active'=>0], 'roles'=>[$id]];
}
$first = PlatformAccountReview::issueDirectory($snapshots + [211=>['user'=>[]]]);
$second = PlatformAccountReview::issueDirectory($snapshots);
check(session()->writes === 2 && count(session('platform_account_directory')) === 400, 'One write per eligible page');
check(count(array_unique([...array_values($first), ...array_values($second)])) === 400, 'Independent reviews');
check(!isset($first[211]) && !str_contains(serialize(session()->values), 'fixture-only'), 'Login and opacity');
check(PlatformAccountReview::take($first[11], 'toggle', 11, 0) === hash('sha256', serialize($snapshots[11])), 'Bound snapshot');
foreach ([[$first[11],11],[$second[11],12],[$second[11],11]] as [$token, $target]) {
    try {
        PlatformAccountReview::take($token, 'toggle', $target, 0);
        throw new RuntimeException('Review replay or wrong target');
    } catch (RecordChanged) {
    }
}
echo "Directory sort windows and batched review issuance passed\n";

// A builder spy checks which rows are requested, without evaluating SQL or booting CI.
final class DirectoryQuery
{
    public array $orders = [];
    public array $fields = [];
    private int $after = 0;
    private ?array $ids = null;
    private array $result;

    public function __construct(private object $trace, private array $fixtures) {}
    public function select(string $columns, bool $escape = true): self
    {
        $this->fields[] = $columns;
        return $this;
    }
    public function orderBy(string $field, string $dir = '', bool $escape = true): self
    {
        $this->orders[] = [$field,$dir];
        return $this;
    }
    public function countAllResults(): int { return count($this->fixtures); }
    public function getRowArray(): array { return ['total'=>count($this->fixtures),'special'=>0]; }
    public function getResultArray(): array { return $this->result; }
    public function where(string $condition, int $id): self
    {
        check($condition === 'users.id >', 'Expected keyset cursor');
        $this->after = $id;
        return $this;
    }
    public function whereIn(string $field, array $ids): self
    {
        check($field === 'users.id' && count($ids) <= 200, 'Unbounded page detail read');
        $this->ids = $ids;
        return $this;
    }
    public function get(?int $length = null, int $start = 0): self
    {
        $this->trace->calls[] = [$length, $start, $this->after, $this->ids, $this->orders, $this->fields];
        if (str_contains($this->fields[0], 'COUNT(*)')) return $this;
        $this->result = array_slice(array_values(array_filter($this->fixtures,
            fn($row) => $row['id'] > $this->after && (!$this->ids || in_array($row['id'], $this->ids, true)))), $start, $length);
        return $this;
    }
}
class_alias(DirectoryQuery::class, CodeIgniter\Database\BaseBuilder::class);
require __DIR__.'/../../app/Services/PlatformDirectory.php';
$fixtures = [];
for ($i = 1; $i <= 513; ++$i) $fixtures[] = ['id'=>$i,'created_on'=>1700000000 + $i % 10];
$trace = (object) ['calls'=>[]];
$page = new App\Services\PlatformDirectory('name', 'asc', 200, 100);
$page->users(new DirectoryQuery($trace, $fixtures));
check(count($trace->calls) === 2 && array_slice($trace->calls[1], 0, 2) === [100,200], 'SQL page window');
check(str_starts_with($trace->calls[1][4][0][0], 'BINARY ') &&
    array_slice($trace->calls[1][4], 1) === [['users.created_on','DESC'],['users.id','DESC']], 'Byte order and tie breaks');
$trace->calls = [];
$page = new App\Services\PlatformDirectory('created_on', 'asc', 400, 100);
$rows = $page->users(new DirectoryQuery($trace, $fixtures));
check(array_column($trace->calls, 0) === [200,200,113,null] &&
    array_column($trace->calls, 2) === [0,200,400,0], 'Bounded keyset batches');
check($trace->calls[0][5] === ['users.id,users.created_on'] && count($trace->calls[3][3]) === 100, 'Read only keys until page selected');
usort($fixtures, static fn($a,$b) => date('Y-m-d',$a['created_on']) <=> date('Y-m-d',$b['created_on'])
    ?: $b['created_on'] <=> $a['created_on'] ?: $b['id'] <=> $a['id']);
check($rows === array_slice($fixtures, 400, 100), 'Restore page order after fetching IDs');
echo "Directory SQL page limits and keyset read shapes passed\n";

// Print uses the table itself. The CSV handler reads labels.name from the embedded config.
define('APPPATH', dirname(__DIR__, 2) . '/app/');
function base_url(string $path): string { return '/' . $path; }
function esc(string $value, string $context = 'html'): string { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
function lang(string $key): string
{
    return str_starts_with($key, 'Studio.') ? ($GLOBALS['studio'][substr($key, 7)] ?? $key) : $key;
}

function renderDirectory(string $directory_mode): DOMXPath
{
    ob_start();
    include APPPATH . 'Views/components/studio_platform_directory.php';
    $html = ob_get_clean();
    $document = new DOMDocument();
    $document->loadHTML('<meta charset="utf-8">' . $html, LIBXML_NONET | LIBXML_NOERROR);
    return new DOMXPath($document);
}

foreach (['en'=>['users'=>'Name', 'clinics'=>'Clinic'], 'ar'=>['users'=>'الاسم', 'clinics'=>'العيادة']] as $locale=>$names) {
    $studio = require APPPATH . "Language/$locale/Studio.php";
    foreach ($names as $mode=>$expected) {
        $view = renderDirectory($mode);
        $header = $view->evaluate('string(//table[@id="platform-directory-table"]/thead/tr/th[1])');
        check($header === $expected, "$locale $mode table and print heading: $header");
        foreach (['asc'=>'platformAscending', 'desc'=>'platformDescending'] as $direction=>$key) {
            $option = $view->evaluate("string(//select[@id='platform-directory-order']/option[@value='0:$direction'])");
            check($option === "$expected · " . $studio[$key], "$locale $mode $direction sort label: $option");
        }
        $json = $view->evaluate('string(//script[@id="platform-directory-config"])');
        $directory = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        check($directory['columns'][0] === 'name' && $directory['labels']['name'] === $header, "$locale $mode CSV name heading");
    }
}
echo "English and Arabic user and clinic table, sort and CSV labels passed\n";
