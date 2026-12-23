<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Support;

/**
 * The fenced code blocks of the user documentation. A block is named by an
 * "example:" comment on the line before it, and the doc tests run blocks by name.
 * Blocks of one instance share a PHP namespace, so a class declared in one can be
 * used by the next, as a reader would use it.
 */
final class DocExamples
{
    private readonly string $namespace;

    public function __construct(private readonly string $document)
    {
        $this->namespace = 'LrmDocExample'.bin2hex(random_bytes(6));
    }

    /**
     * @return list<string> the user documentation, relative to the package root
     */
    public static function documents(): array
    {
        $guides = glob(self::root().'/docs/guides/*.md') ?: [];

        return ['README.md', ...array_map(static fn (string $path): string => 'docs/guides/'.basename($path), $guides)];
    }

    public static function root(): string
    {
        return dirname(__DIR__, 2);
    }

    /**
     * @return list<array{id: string|null, language: string, code: string}>
     */
    public static function blocks(string $document): array
    {
        $text = (string) file_get_contents(self::root().'/'.$document);
        preg_match_all('/(?:^<!-- example: ([\w-]+) -->\n)?^```([\w-]*)\n(.*?)^```$/ms', $text, $matches, PREG_SET_ORDER);

        return array_map(static fn (array $match): array => [
            'id' => $match[1] === '' ? null : $match[1],
            'language' => $match[2],
            'code' => $match[3],
        ], $matches);
    }

    public function code(string $id, ?string $from = null): string
    {
        $from ??= $this->document;

        foreach (self::blocks($from) as $block) {
            if ($block['id'] === $id) {
                return $block['code'];
            }
        }

        throw new \RuntimeException("{$from} has no example \"{$id}\".");
    }

    /**
     * Runs a PHP block.
     *
     * @param  array<string, mixed>  $variables  visible to the block
     * @param  string|null  $from  take the block from another document, keeping this namespace
     * @return array{returned: mixed, variables: array<string, mixed>}
     */
    public function run(string $id, array $variables = [], ?string $from = null): array
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'lrm-example');
        // A sample is written as a file of an application, in App\Messaging. Here each run gets its own namespace.
        $code = str_replace(
            ["<?php\n", "namespace App\\Messaging;\n", 'App\\Messaging\\'],
            ['', '', $this->namespace.'\\'],
            $this->code($id, $from),
        );
        file_put_contents($file, "<?php\nnamespace {$this->namespace};\n".$code);

        try {
            // Not static: a sample may declare closures that are bound later, as console commands are.
            return (function (string $__file, array $__variables): array {
                extract($__variables);
                $__returned = require $__file;
                $__defined = get_defined_vars();
                unset($__defined['__file'], $__defined['__variables'], $__defined['__returned']);

                return ['returned' => $__returned, 'variables' => $__defined];
            })($file, $variables);
        } finally {
            unlink($file);
        }
    }

    /** The full name of a class that a block declares. */
    public function name(string $class): string
    {
        return $this->namespace.'\\'.$class;
    }
}
