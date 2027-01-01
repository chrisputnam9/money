<?php
// Run every standalone test script in tests/ in its own PHP subprocess.
$files = glob(__DIR__ . '/*.php');
sort($files);

$passed = 0;
$failed = 0;

foreach ($files as $file)
{
    if (basename($file) === 'run.php')
    {
        continue;
    }

    $name = basename($file);
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($file) . ' 2>&1';
    $output = [];
    $code = 0;
    exec($cmd, $output, $code);

    if ($code === 0)
    {
        $passed++;
        echo "PASS {$name}" . PHP_EOL;
    }
    else
    {
        $failed++;
        echo "FAIL {$name} (exit {$code})" . PHP_EOL;
        foreach ($output as $line)
        {
            echo "  {$line}" . PHP_EOL;
        }
    }
}

echo PHP_EOL . "Summary: {$passed} passed, {$failed} failed." . PHP_EOL;
exit($failed > 0 ? 1 : 0);
