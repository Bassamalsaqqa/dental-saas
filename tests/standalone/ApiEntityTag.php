<?php

declare(strict_types=1);

use App\Libraries\ApiEntityTag;
use CodeIgniter\HTTP\Request;

if (PHP_SAPI !== 'cli') exit(2);
$root = dirname(__DIR__, 2);
require $root . '/app/Libraries/RecordRevision.php';
require $root . '/app/Libraries/ApiEntityTag.php';
foreach (['Header', 'MessageInterface', 'MessageTrait', 'Message', 'OutgoingRequestInterface',
          'OutgoingRequest', 'RequestInterface', 'RequestTrait', 'Request'] as $name) {
    require $root . '/system/HTTP/' . $name . '.php';
}

// Exercise CI's actual header handling without booting the framework or a database.
$request = new class extends Request {
    public function __construct() {}
};
$row = ['id' => 41, 'clinic_id' => 3, 'notes' => 'Reviewed', 'updated_at' => '2026-01-01 10:00:00'];
$tag = static fn (array $locked) => ApiEntityTag::of('finance', $locked, ['payments' => [11]]);
$current = $tag($row);
if (ApiEntityTag::condition($request, $tag) !== null) throw new Error('Legacy write gained a precondition.');
if ($current !== $tag(array_reverse($row, true))) throw new Error('Column order changed the validator.');
if ($current === ApiEntityTag::of('finance', $row, ['payments' => [11, 12]])) throw new Error('Receipt change missed.');
if ($current === ApiEntityTag::of('appointment', $row, ['payments' => [11]])) throw new Error('Resource collision.');

foreach ([$current, ' "other,tag", ' . $current, 'W/' . $current . ', ' . $current] as $line) {
    $request->setHeader('if-match', $line);
    $check = ApiEntityTag::condition($request, $tag);
    if (!$check($row)) throw new Error('Current strong tag rejected.');
    foreach (['notes' => 'Same second', 'clinic_id' => 4, 'id' => 42] as $key => $value) {
        if ($check([$key => $value] + $row)) throw new Error('Stale tag accepted for ' . $key);
    }
}
foreach (['', ' ', 'W/' . $current, trim($current, '"'), '"other"', '*, ' . $current, $current . ', invalid'] as $line) {
    $request->setHeader('If-Match', $line);
    $check = ApiEntityTag::condition($request, $tag);
    if ($check === null || $check($row)) throw new Error('Invalid or nonmatching condition accepted.');
}
$request->setHeader('If-Match', '*');
if (!ApiEntityTag::condition($request, $tag)($row)) throw new Error('Existence check rejected.');
echo "API entity tag checks passed.\n";
