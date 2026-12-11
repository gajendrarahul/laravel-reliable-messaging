<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Architecture\Support;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Finds class names a PHP file refers to (imports and fully qualified names)
 * by tokenizing it, without loading the code.
 */
final class ImportScanner
{
    /**
     * @param  list<string>  $forbiddenPrefixes  namespace prefixes, e.g. "Illuminate\\"
     * @return list<string> "relative/path.php: Name" for every forbidden reference
     */
    public static function violations(string $directory, array $forbiddenPrefixes): array
    {
        $violations = [];

        foreach (self::phpFiles($directory) as $file) {
            foreach (self::referencedNames((string) file_get_contents($file)) as $name) {
                foreach ($forbiddenPrefixes as $prefix) {
                    if ($name === rtrim($prefix, '\\') || str_starts_with($name, $prefix)) {
                        $violations[] = substr($file, strlen($directory) + 1).': '.$name;
                    }
                }
            }
        }

        sort($violations);

        return array_values(array_unique($violations));
    }

    /**
     * @return list<string>
     */
    public static function phpFiles(string $directory): array
    {
        if (! is_dir($directory)) {
            return [];
        }

        $files = [];
        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }

        sort($files);

        return $files;
    }

    /**
     * @return list<string>
     */
    private static function referencedNames(string $code): array
    {
        $names = [];
        $previous = null;

        foreach (\PhpToken::tokenize($code) as $token) {
            if ($token->isIgnorable()) {
                continue;
            }

            $isName = $token->is([T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])
                || ($token->is(T_STRING) && $previous?->is(T_USE) === true);

            if ($isName && $previous?->is(T_NAMESPACE) !== true) {
                $names[] = ltrim($token->text, '\\');
            }

            $previous = $token;
        }

        return $names;
    }
}
