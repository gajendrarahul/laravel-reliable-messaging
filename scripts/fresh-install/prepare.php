<?php

declare(strict_types=1);

// Does to a new application what docs/guides/getting-started.md tells a reader to do, with the
// samples of that page written to the files it names. Usage: php prepare.php <app> <code|inbox>

[, $app, $step] = $argv;

/** The PHP block of the guide that is named by an "example:" comment. */
$example = static function (string $id): string {
    $text = (string) file_get_contents(__DIR__.'/../../docs/guides/getting-started.md');

    if (preg_match('/^<!-- example: '.preg_quote($id, '/').' -->\n```php\n(.*?)^```$/ms', $text, $match) !== 1) {
        throw new RuntimeException("The guide has no example {$id}.");
    }

    return $match[1];
};

/** Replaces one section of the published configuration with the one given. */
$replaceSection = static function (string $section, array $values) use ($app): void {
    $file = $app.'/config/reliable-messaging.php';
    $config = (string) file_get_contents($file);
    $pattern = "/^    '{$section}' => \\[\n.*?^    \\],\n/ms";
    $new = "    '{$section}' => ".var_export($values, true).",\n";

    // var_export() would freeze env() and class names, so the guide's own text is used when given.
    $config = preg_replace_callback($pattern, static fn (): string => $values['source'] ?? $new, $config, 1, $count);

    if ($count !== 1) {
        throw new RuntimeException("The published configuration has no {$section} section.");
    }

    file_put_contents($file, $config);
};

if ($step === 'code') {
    mkdir($app.'/app/Messaging');
    file_put_contents($app.'/app/Messaging/OrderPlaced.php', $example('event'));
    file_put_contents($app.'/app/Messaging/LogOrderPlaced.php', $example('processor'));
    file_put_contents($app.'/routes/console.php', "\n".$example('commands'), FILE_APPEND);

    // Step 3 of the guide.
    $published = require __DIR__.'/../../config/reliable-messaging.php';
    $replaceSection('security', array_replace($published['security'], [
        'allow_insecure_http' => true,
        'allowed_ports' => [443, 8000],
        'allowed_cidrs' => ['127.0.0.0/8'],
    ]));

    exit(0);
}

// Step 7: the text between "return [" and "];" is the section.
if (preg_match('/^return \[\n(.*)^\];$/ms', $example('source-config'), $match) !== 1) {
    throw new RuntimeException('The source sample is not a returned array.');
}

$replaceSection('inbox', ['source' => $match[1]]);
