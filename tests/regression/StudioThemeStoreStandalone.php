<?php
declare(strict_types=1);

// Standalone process only. No framework bootstrap, driver or SQL execution.
use App\Services\StudioThemeCatalog as Catalog;
use App\Services\StudioThemeStore;

final class ThemeMemoryConnection
{
    public int $transDepth = 0;
    public array $writes = [];
    public array $locks = [];
    public ?string $policy = null;
    public string $platform = '{}';
    public array $clinics = [];
    public ?string $revision = null;

    public function __construct(public ?string $saved) {}
    public function tableExists($name): bool { return true; }
    public function escapeIdentifiers($name): string { return $name; }
    public function prefixTable($name): string { return $name; }
    public function transStatus(): bool { return true; }
    public function transBegin(): bool { ++$this->transDepth; return true; }
    public function transCommit(): bool { --$this->transDepth; return true; }
    public function transRollback(): void { --$this->transDepth; }
    public function affectedRows(): int { return 1; }

    public function query(string $statement, array $args): object
    {
        if (str_contains($statement, 'WHERE scope_key IN')) {
            $this->snapshot = [
                ['scope_key'=>'platform','version'=>7,'payload_json'=>$this->platform],
                ['scope_key'=>'clinic:12','version'=>3,'payload_json'=>$this->saved],
            ];
            return $this;
        }
        if (str_ends_with($statement, 'FOR UPDATE')) $this->locks[] = $args[0];
        $row = match ($args[0]) {
            'platform' => ['version'=>7, 'payload_json'=>json_encode(Catalog::normalize([]))],
            12 => ['id'=>12, 'status'=>'active'],
            'clinic:12' => ['version'=>3, 'payload_json'=>$this->saved],
            'catalog' => ['version'=>1, 'payload_json'=>$this->policy],
        };
        return new class($row) {
            public function __construct(private array $row) {}
            public function getRowArray(): array { return $this->row; }
        };
    }

    private array $snapshot = [];
    public function table($name): self { $this->snapshot = $this->clinics; return $this; }
    public function join(...$args): self { return $this; }
    public function orderBy(...$args): self { return $this; }
    public function limit(...$args): self { return $this; }
    public function getResultArray(): array { return $this->snapshot; }
    public function where(...$args): self { return $this; }
    public function select($fields): self { return $this; }
    public function get(): self { return $this; }
    public function getRowArray(): array { return ['payload_json'=>$this->revision]; }
    public function insert(array $row): bool { $this->writes[] = $row; return true; }
    public function update(array $row): bool { $this->writes[] = $row; return true; }
}

class_alias(ThemeMemoryConnection::class, CodeIgniter\Database\BaseConnection::class);
foreach (['StudioThemeContrastException','StudioThemeCatalog','StudioThemeStore'] as $service) {
    require dirname(__DIR__, 2).'/app/Services/'.$service.'.php';
}

function verify(bool $ok, string $label): void
{
    if (!$ok) throw new RuntimeException($label);
}

function attempt(ThemeMemoryConnection $db, ?array $input, bool $allowed = true, int $version = 3, int $platform = 7, ?int $revert = null): array
{
    return (new StudioThemeStore($db, true))->publish(12, 4, $version, $platform, $input, 'Synthetic test',
        static function ($connection, $clinic, $actor) use ($db, $allowed) {
            verify($connection === $db && $db->transDepth === 1 && $clinic === 12 && $actor === 4
                && $db->locks === ['platform',12,'clinic:12'], 'Authorize under ordered locks');
            return $allowed;
        }, $revert);
}

$base = Catalog::normalize([]);
$legacy = $base;
unset($legacy['colors']['action-secondary'], $legacy['colors']['action-secondary-hover']);
$fallback = $legacy;
$fallback['colors']['ink'] = '#555555';
$reordered = array_reverse($base, true);
$reordered['colors'] = array_reverse($base['colors'], true);
$upper = $base;
$upper['colors'] = array_map('strtoupper', $base['colors']);
foreach ([$legacy, $fallback, $reordered, $upper] as $stored) {
    $db = new ThemeMemoryConnection(json_encode($stored, JSON_THROW_ON_ERROR));
    $expected = Catalog::normalize($stored);
    $result = attempt($db, $expected);
    verify($result['theme'] === $expected && $result['version'] === 3 && !$result['inherited']
        && !$db->writes && !$db->transDepth, 'Canonical retry');
}
$db = new ThemeMemoryConnection(json_encode($base));
$db->revision = json_encode($legacy);
verify(attempt($db, null, revert: 1)['version'] === 3 && !$db->writes, 'Equivalent recovery');

$changed = $base;
$changed['colors']['action-secondary'] = '#bbcdbb';
foreach ([[json_encode($legacy), $changed], [null, $base], [json_encode($base), null], ['{', null], ['null', null], [null, null]] as [$raw, $input]) {
    $db = new ThemeMemoryConnection($raw);
    $result = attempt($db, $input);
    $noop = $raw === null && $input === null;
    verify($result['inherited'] === ($input === null) && $result['version'] === ($noop ? 3 : 4)
        && count($db->writes) === ($noop ? 0 : 2), 'Inheritance identity and real changes');
    if (!$noop) {
        verify($db->writes[0]['before_json'] === $raw && $db->writes[0]['payload_json'] === $db->writes[1]['payload_json']
            && $db->writes[1]['payload_json'] === ($input === null ? null : json_encode($input)), 'Exact history');
    }
}

$db = new ThemeMemoryConnection(null);
$db->policy = json_encode(['enabled'=>['high-contrast']]);
try {
    (new StudioThemeStore($db, true))->publish(null, 4, 7, 7, $base, 'Synthetic platform', static fn() => true);
    throw new RuntimeException('Disabled platform preset bypassed policy on retry');
} catch (DomainException $e) {
    verify(str_contains($e->getMessage(), 'unavailable') && !$db->writes && !$db->transDepth, 'Platform catalog before equality');
}

$disabled = ['preset'=>'high-contrast'];
$policy = json_encode(['enabled'=>['studio-forest']]);
$db = new ThemeMemoryConnection(json_encode(Catalog::normalize($disabled)));
$db->policy = $policy;
verify(attempt($db, $disabled)['version'] === 3 && !$db->writes, 'Retain existing disabled preset');
foreach ([
    [json_encode($legacy), [$base, false], 'not authorized'],
    [json_encode($legacy), [$base, true, 2], 'Clinic theme changed'],
    [json_encode($legacy), [$base, true, 3, 6], 'Platform theme changed'],
    [json_encode($legacy), [$disabled], 'unavailable'],
    ['null', [$base], 'Invalid stored theme'],
    ['{', [$base], 'Syntax error'],
    ['{', [null, false], 'not authorized'],
    ['{', [null, true, 2], 'Clinic theme changed'],
    ['{', [null, true, 3, 6], 'Platform theme changed'],
    [json_encode($base), [['colors'=>['action-secondary'=>'#000000']]], 'contrast'],
] as [$raw, $args, $error]) {
    $db = new ThemeMemoryConnection($raw);
    $db->policy = $policy;
    try {
        attempt($db, ...$args);
        throw new RuntimeException('Expected denial '.$error);
    } catch (DomainException|JsonException $e) {
        verify(str_contains($e->getMessage(), $error) && !$db->writes && !$db->transDepth, $error);
    }
}
$platformTheme = Catalog::normalize(['preset'=>'slate-sage']);
foreach (['{SENTINEL', 'null', '{"preset":"SENTINEL"}', null, json_encode($base)] as $raw) {
    $db = new ThemeMemoryConnection($raw);
    $db->platform = json_encode($platformTheme);
    $store = new StudioThemeStore($db, true);
    $state = $store->load(12);
    $invalid = $raw !== null && $raw !== json_encode($base);
    verify($state['version'] === 3 && $state['platform_version'] === 7
        && $state['inherited'] === ($raw === null) && $state['invalid_override'] === $invalid
        && $state['theme'] === ($invalid || $raw === null ? $platformTheme : $base)
        && !isset($state['payload_json']) && !str_contains(json_encode($state), 'SENTINEL'), 'Clinic read isolation');
    $db->clinics = [['payload_json'=>json_encode($base)], ['payload_json'=>$raw], ['payload_json'=>json_encode($platformTheme)]];
    $rows = $store->clinicOverrides()['rows'];
    verify($rows[0]['preset'] === $base['preset'] && $rows[2]['preset'] === 'slate-sage'
        && $rows[1]['invalid_override'] === $invalid && $rows[1]['inherited'] === ($raw === null)
        && $rows[1]['preset'] === ($invalid || $raw === null ? null : $base['preset'])
        && !array_column($rows, 'payload_json') && !$db->writes, 'Clinic list isolation');
    if ($invalid) {
        attempt($db, null);
        verify($db->writes[0]['before_json'] === $raw && $db->writes[0]['action'] === 'inherit'
            && $db->writes[0]['reason'] === 'Synthetic test' && $db->writes[0]['actor_id'] === 4
            && $db->writes[0]['version'] === 4 && $db->writes[1]['payload_json'] === null, 'Exact recovery evidence');
    }
}
foreach (['{', 'null'] as $broken) {
    foreach ([null, 12] as $clinic) {
        $db = new ThemeMemoryConnection('{SENTINEL');
        $db->platform = $broken;
        try {
            (new StudioThemeStore($db, true))->load($clinic);
            throw new RuntimeException('Malformed platform accepted');
        } catch (DomainException|JsonException $e) {
            verify(!$db->writes, 'Broken platform stays read only');
        }
    }
}
echo "Studio theme store standalone passed\n";
