<?php

declare(strict_types=1);

use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\Catch_;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

// Parse complete calls, including nested expressions and multiline context arrays.
function diagnosticViolations(string $source): array
{
    static $parser;
    $parser ??= (new ParserFactory())->createForNewestSupportedVersion();
    $nodes = $parser->parse($source);
    $finder = new NodeFinder();
    $printer = new Standard();
    $violations = [];
    $catches = $finder->findInstanceOf($nodes, Catch_::class);
    $assignments = $finder->findInstanceOf($nodes, Expr\Assign::class);
    foreach ($finder->findInstanceOf($nodes, Expr\FuncCall::class) as $call) {
        if (!$call->name instanceof Name || strtolower($call->name->getLast()) !== 'log_message') {
            continue;
        }
        $patterns = ['(?:->|\?->)(?:getMessage|getTraceAsString|errors)\(', '\{message\}'];
        foreach ($catches as $catch) {
            if ($catch->var && $catch->getStartFilePos() < $call->getStartFilePos()
                && $catch->getEndFilePos() >= $call->getEndFilePos()) {
                $patterns[] = '\$' . $catch->var->name . '\b';
            }
        }
        $unsafe = '/' . implode('|', $patterns) . '/i';
        // Existing class-only attribution and type checks do not serialize the exception.
        $render = static fn ($expr) => preg_replace(
            '/(?:get_class\(\$\w+\)|\$\w+::class|\$\w+ instanceof [a-zA-Z0-9_\\\\]+)/',
            'type',
            $printer->prettyPrintExpr($expr)
        );
        $log = $render($call);
        $bad = preg_match($unsafe, $log);
        foreach ($assignments as $assignment) {
            if ($assignment->getEndFilePos() < $call->getStartFilePos()
                && $assignment->var instanceof Expr\Variable && is_string($assignment->var->name)
                && preg_match('/\$' . $assignment->var->name . '\b/', $log)
                && preg_match($unsafe, $render($assignment->expr))) {
                $bad = true;
            }
        }
        if ($bad) {
            $violations[] = $call->getStartLine();
        }
    }
    return $violations;
}

$probe = <<<'SOURCE'
<?php
try {} catch (Throwable $failure) {
    $alias = $failure->getMessage();
    log_message('error', $alias);
    log_message('warning', 'failed', [
        'exception' => $failure,
    ]);
    log_message('critical', 'failed {message}', ['message' => 'synthetic']);
    log_message('error', substr(
        $failure->getMessage(), 0, 12
    ));
    log_message('error', json_encode($model->errors()));
    log_message('error', 'type={type}', ['type' => get_class($failure)]);
}
SOURCE;
if (diagnosticViolations($probe) !== [4, 5, 8, 9, 12]) {
    throw new RuntimeException('Diagnostic source probe failed');
}

chdir(dirname(__DIR__, 2));
// The audited reason comes through preg_match output, beyond the simple alias scan.
function fixedOnboardingDiagnostic(string $source): bool
{
    $nodes = (new ParserFactory())->createForNewestSupportedVersion()->parse($source);
    $finder = new NodeFinder();
    $method = $finder->findFirst($nodes, static fn ($node) =>
        $node instanceof PhpParser\Node\Stmt\ClassMethod && $node->name->toString() === 'processCreateClinic');
    if (!$method) {
        return false;
    }
    $logs = $finder->find($method->stmts, static fn ($node) =>
        $node instanceof Expr\FuncCall && $node->name instanceof Name
        && strtolower($node->name->getLast()) === 'log_message');
    return count($logs) === 1 && count($logs[0]->args) === 2
        && $logs[0]->args[0]->value instanceof PhpParser\Node\Scalar\String_
        && $logs[0]->args[0]->value->value === 'error'
        && $logs[0]->args[1]->value instanceof PhpParser\Node\Scalar\String_
        && $logs[0]->args[1]->value->value === 'CONTROL_PLANE_ONBOARDING_FAILED';
}

$onboarding = file_get_contents('app/Controllers/ControlPlane/Onboarding.php');
$withReason = str_replace("'CONTROL_PLANE_ONBOARDING_FAILED'", "'CONTROL_PLANE_ONBOARDING_FAILED', ['reason' => \$reasonCode]", $onboarding);
if (!fixedOnboardingDiagnostic($onboarding) || fixedOnboardingDiagnostic($withReason)) {
    throw new RuntimeException('Onboarding failure must log only the fixed event without context');
}

exec("git ls-files -- 'app/*.php' ':!app/Database/Migrations/**'", $paths, $status);
if ($status !== 0 || !$paths) {
    throw new RuntimeException('Cannot enumerate tracked application PHP');
}
$failures = [];
foreach ($paths as $path) {
    $source = file_get_contents($path);
    if (stripos($source, 'log_message') !== false) {
        foreach (diagnosticViolations($source) as $line) {
            $failures[] = "$path:$line";
        }
    }
}
if ($failures) {
    throw new RuntimeException(implode("\n", $failures));
}
echo "Diagnostic source checks passed\n";
