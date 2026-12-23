<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Documentation;

use Gajendrarahul\ReliableMessaging\Laravel\ReliableMessagingServiceProvider;
use Gajendrarahul\ReliableMessaging\Tests\Support\DocExamples;
use Gajendrarahul\ReliableMessaging\Tests\TestCase;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\ServiceProvider;

/** No sample in the user documentation is left unchecked. */
final class GuideInventoryTest extends TestCase
{
    /** Every example that a test in this folder runs. */
    private const EXECUTED = [
        'README.md' => ['overview'],
        'docs/guides/endpoints.md' => ['archive', 'dead-letters', 'internal-config', 'manage', 'rotate'],
        'docs/guides/getting-started.md' => ['commands', 'event', 'fake', 'processor', 'record', 'source-config'],
        'docs/guides/operations.md' => ['prometheus', 'prometheus-binding', 'prometheus-config', 'schedule'],
        'docs/guides/receiving-webhooks.md' => ['inbox-test', 'processor', 'secret-provider', 'source-config', 'verifier'],
        'docs/guides/recording.md' => ['context', 'idempotent'],
        'docs/guides/tenancy.md' => ['separate-config', 'separate-resolver', 'shared-config', 'shared-resolver'],
        'docs/guides/verifying-signatures.md' => ['verify-node', 'verify-php', 'verify-python'],
    ];

    public function test_every_code_sample_is_run_by_a_test(): void
    {
        foreach (DocExamples::documents() as $document) {
            $ids = [];

            foreach (DocExamples::blocks($document) as $block) {
                // Shell blocks are checked below; the rest of the untagged ones show the wire format.
                if (in_array($block['language'], ['bash', 'ini', 'json', ''], true)) {
                    continue;
                }

                self::assertNotNull($block['id'], "{$document} has a {$block['language']} block without an example name:\n{$block['code']}");
                $ids[] = $block['id'];
            }

            sort($ids);
            self::assertSame(self::EXECUTED[$document] ?? [], $ids, $document);
        }
    }

    /** A reader replaces a section with what is shown, and a section with a key missing is refused. */
    public function test_every_configuration_sample_is_a_whole_section(): void
    {
        $defaults = require ReliableMessagingServiceProvider::configPath();
        $checked = 0;

        foreach (DocExamples::documents() as $document) {
            foreach (DocExamples::blocks($document) as $block) {
                if (! str_starts_with($block['code'], '// config/reliable-messaging.php')) {
                    continue;
                }

                self::assertNotNull($block['id']);
                $config = (new DocExamples($document))->run($block['id'])['returned'];
                self::assertIsArray($config);
                self::assertIsArray($defaults);

                foreach ($config as $section => $values) {
                    self::assertIsArray($values);
                    self::assertIsArray($defaults[$section]);
                    self::assertSame(array_keys($defaults[$section]), array_keys($values), "{$document}: {$block['id']}");
                    $checked++;
                }
            }
        }

        self::assertGreaterThanOrEqual(6, $checked);
    }

    public function test_the_shell_commands_name_real_commands_options_and_tags(): void
    {
        $commands = $this->application()->make(Kernel::class)->all();
        $checked = 0;

        foreach (DocExamples::documents() as $document) {
            foreach (DocExamples::blocks($document) as $block) {
                if ($block['language'] !== 'bash') {
                    continue;
                }

                preg_match_all('/^php artisan (\S+)(.*)$/m', $block['code'], $lines, PREG_SET_ORDER);

                foreach ($lines as [, $name, $arguments]) {
                    // The walkthrough's own commands are defined in one of its samples, which another test runs.
                    if (str_starts_with($name, 'demo:')) {
                        self::assertStringContainsString("command('{$name} ", (string) file_get_contents(DocExamples::root().'/'.$document));

                        continue;
                    }

                    self::assertArrayHasKey($name, $commands, "{$document}: {$name}");
                    preg_match_all('/--([\w-]+)(?:=("[^"]*"|\S+))?/', $arguments, $options, PREG_SET_ORDER);

                    foreach ($options as $option) {
                        self::assertTrue($commands[$name]->getDefinition()->hasOption($option[1]), "{$document}: {$name} has no --{$option[1]}");

                        if ($name === 'vendor:publish' && $option[1] === 'tag') {
                            $tag = $option[2] ?? '';
                            self::assertNotSame('', $tag, "{$document}: --tag needs a value");
                            self::assertNotEmpty(ServiceProvider::pathsToPublish(null, $tag), "{$document}: no publish tag {$tag}");
                        }
                    }

                    $checked++;
                }
            }
        }

        self::assertGreaterThan(10, $checked);
    }
}
