<?php
// CI4 has already set the response and exposes its HTTP status as $code.
$statusPageCode = $code ?? $statusCode ?? 500;
require __DIR__ . '/studio_status.php';
