<?php

// Fails when line coverage in a Clover report is below the minimum. Usage: php tools/coverage-check.php build/clover.xml 90

$file = $argv[1] ?? 'build/clover.xml';
$minimum = (float) ($argv[2] ?? 90);
$xml = is_file($file) ? simplexml_load_file($file) : false;

if ($xml === false) {
    fwrite(STDERR, "Coverage report $file not found.\n");
    exit(1);
}

$metrics = $xml->project->metrics;
$statements = (int) $metrics['statements'];
$covered = (int) $metrics['coveredstatements'];
$percent = $statements === 0 ? 100.0 : 100 * $covered / $statements;

printf("Line coverage: %.1f %% (minimum %.0f %%)\n", $percent, $minimum);
exit($percent + 1e-9 < $minimum ? 1 : 0);
