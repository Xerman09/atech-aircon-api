<?php
declare(strict_types=1);

// Minimal PHP CLI test runner. Usage: php tests/run.php
// Runs every tests/*Test.php file; each returns array<string, callable>.
require __DIR__ . '/../bin/bootstrap.php';
require __DIR__ . '/TestCase.php';

$passed = 0;
$failed = 0;
foreach (glob(__DIR__ . '/*Test.php') ?: [] as $file) {
    /** @var array<string, callable> $tests */
    $tests = require $file;
    echo basename($file) . PHP_EOL;
    foreach ($tests as $name => $test) {
        try {
            $test();
            $passed++;
            echo "  PASS  {$name}" . PHP_EOL;
        } catch (Throwable $e) {
            $failed++;
            echo "  FAIL  {$name}: " . $e->getMessage() . PHP_EOL;
        }
    }
}
echo PHP_EOL . "{$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed > 0 ? 1 : 0);
