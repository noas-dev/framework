<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

$testFiles = [
    __DIR__ . '/Unit/HttpTest.php',
    __DIR__ . '/Unit/KernelTest.php',
    __DIR__ . '/Integration/ApplicationTest.php',
    __DIR__ . '/Integration/ProtocolTest.php',
];

/** @var array<string, Closure(): void> $tests */
$tests = [];
foreach ($testFiles as $testFile) {
    $suite = require $testFile;
    if (!is_array($suite)) {
        throw new RuntimeException('Test suite must return an array: ' . $testFile);
    }
    foreach ($suite as $name => $test) {
        if (!is_string($name) || !$test instanceof Closure) {
            throw new RuntimeException('Test cases must be named closures: ' . $testFile);
        }
        if (isset($tests[$name])) {
            throw new RuntimeException('Duplicate test case name: ' . $name);
        }
        $tests[$name] = $test;
    }
}

$passed = 0;
foreach ($tests as $name => $test) {
    if (isset($argv[1]) && !str_contains($name, $argv[1])) {
        continue;
    }
    $test();
    $passed++;
    echo "PASS: {$name}\n";
}
if ($passed === 0) {
    throw new RuntimeException('No tests matched the requested selection.');
}
echo "\n{$passed} tests passed successfully!\n";
