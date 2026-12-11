<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Unit;

use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\InvalidConfiguration;
use Gajendrarahul\ReliableMessaging\Laravel\ConfigValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ConfigValidatorHttpTest extends TestCase
{
    public function test_the_default_http_settings_are_valid(): void
    {
        $settings = (new ConfigValidator)->validate($this->config());

        self::assertSame(
            [65536, 2048, 'LaravelReliableMessaging/1.x', null, null],
            [$settings->httpMaxResponseBytes, $settings->httpExcerptBytes, $settings->httpUserAgent, $settings->httpProxy, $settings->httpCaBundle],
        );
    }

    /**
     * @return array<string, array{string, mixed}>
     */
    public static function invalid(): array
    {
        return [
            'no response allowed' => ['max_response_bytes', 0],
            'a huge excerpt' => ['response_excerpt_bytes', 16385],
            'a negative excerpt' => ['response_excerpt_bytes', -1],
            'an empty user agent' => ['user_agent', ''],
            'a user agent that adds a header' => ['user_agent', "x\r\nX-Injected: 1"],
            'an empty proxy' => ['proxy', ''],
            'a certificate file that is not there' => ['ca_bundle', '/does/not/exist.pem'],
            // There is no way to turn certificate checking off.
            'verification switched off' => ['ca_bundle', false],
        ];
    }

    #[DataProvider('invalid')]
    public function test_a_bad_value_names_its_key(string $key, mixed $value): void
    {
        $config = $this->config();
        self::assertIsArray($config['http']);
        $config['http'][$key] = $value;

        $this->expectException(InvalidConfiguration::class);
        $this->expectExceptionMessage("http.{$key}");

        (new ConfigValidator)->validate($config);
    }

    /**
     * @return array<array-key, mixed>
     */
    private function config(): array
    {
        $config = require dirname(__DIR__, 2).'/config/reliable-messaging.php';
        self::assertIsArray($config);

        return $config;
    }
}
