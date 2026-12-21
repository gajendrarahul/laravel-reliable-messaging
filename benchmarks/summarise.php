<?php

declare(strict_types=1);

/*
 * The median, minimum and maximum of each metric over its repeats.
 *
 *     php benchmarks/summarise.php benchmarks/results/<date>-<env>/<engine>-results.csv
 *
 * Prints a Markdown table, so that it can be pasted into a report.
 */

$file = $_SERVER['argv'][1] ?? '';

if (! is_string($file) || ! is_file($file)) {
    fwrite(STDERR, "Usage: php benchmarks/summarise.php <results.csv>\n");
    exit(2);
}

$handle = fopen($file, 'r');
assert($handle !== false);
fgetcsv($handle, escape: '');
$groups = [];

while (($row = fgetcsv($handle, escape: '')) !== false) {
    if (count($row) < 6) {
        continue;
    }

    [$scenario, $configuration, , $metric, $value, $unit] = $row;
    $groups["{$scenario}\t{$configuration}\t{$metric}\t{$unit}"][] = (float) $value;
}

fclose($handle);
echo "| Scenario | Configuration | Metric | Median | Min | Max | Repeats | Unit |\n|---|---|---|---:|---:|---:|---:|---|\n";

foreach ($groups as $key => $values) {
    [$scenario, $configuration, $metric, $unit] = explode("\t", $key);

    if ($metric === 'exit_code') {
        continue;
    }

    sort($values);
    $count = count($values);
    $median = $count % 2 === 1 ? $values[intdiv($count, 2)] : ($values[$count / 2 - 1] + $values[$count / 2]) / 2;
    printf("| %s | %s | %s | %.2f | %.2f | %.2f | %d | %s |\n", $scenario, $configuration, $metric, $median, $values[0], $values[$count - 1], $count, $unit);
}
