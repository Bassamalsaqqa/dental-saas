<?php
declare(strict_types=1);
require __DIR__.'/Bridge.php';
use Tests\unit\ProviderBridge;

$ok = 'fgets(STDIN); echo "start\n"; fgets(STDIN); echo "done\n";';
foreach ([
    [$ok, null],
    [$ok.'exit(7);', 'Browser exit 7'],
    [$ok.'echo "extra\n";', 'Unexpected browser output'],
    ['fgets(STDIN); echo "done\n";', 'Expected start'],
    ['fgets(STDIN); echo "start\n"; fgets(STDIN);', 'Incomplete browser protocol'],
    ['sleep(10);', 'Browser deadline exceeded'],
    ['fgets(STDIN); sleep(10);', 'Browser deadline exceeded'],
] as [$code,$expected]) {
    $error = null;
    try {
        $data = $code === 'sleep(10);' ? [str_repeat('x', 2000000)] : [];
        ProviderBridge::run([PHP_BINARY,'-r',$code], __DIR__, $data, ['start'], fn()=>[], 1);
    } catch (RuntimeException $e) {
        $error = $e->getMessage();
    }
    if ($error !== $expected) throw new RuntimeException("Expected $expected, got $error");
}
echo "7 offline bridge checks passed\n";
