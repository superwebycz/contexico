<?php

// Summary of Playwright JSON reports for scripts/user-tests.sh: counts passed, skipped (with the reason) and failed
// tests, so that a skipped test is never reported as passed. Usage: php scripts/playwright-summary.php <report.json>...

$counts = ['passed' => 0, 'skipped' => 0, 'failed' => 0];
$skipped = [];

$walk = function (array $suite) use (&$walk, &$counts, &$skipped): void {
    foreach ($suite['suites'] ?? [] as $child) {
        $walk($child);
    }
    foreach ($suite['specs'] ?? [] as $spec) {
        foreach ($spec['tests'] ?? [] as $test) {
            $results = $test['results'] ?? [];
            $status = $results === [] ? 'skipped' : (string) end($results)['status'];
            if ($status === 'skipped') {
                $counts['skipped']++;
                $reasons = [];
                foreach (array_merge($test['annotations'] ?? [], $results === [] ? [] : (end($results)['annotations'] ?? [])) as $annotation) {
                    if (($annotation['type'] ?? '') === 'skip' && ($annotation['description'] ?? '') !== '') {
                        $reasons[] = $annotation['description'];
                    }
                }
                $skipped[] = ($spec['file'] ?? '').' › '.($spec['title'] ?? '').' — '.($reasons === [] ? 'no reason given' : implode('; ', array_unique($reasons)));
            } elseif ($status === 'passed') {
                $counts['passed']++;
            } else {
                $counts['failed']++;
            }
        }
    }
};

foreach (array_slice($argv, 1) as $file) {
    $report = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
    if (! is_array($report)) {
        fwrite(STDERR, "No report: $file\n");

        continue;
    }
    foreach ($report['suites'] ?? [] as $suite) {
        $walk($suite);
    }
}

printf("passed %d, skipped %d, failed %d\n", $counts['passed'], $counts['skipped'], $counts['failed']);
foreach ($skipped as $line) {
    echo "SKIPPED: $line\n";
}
