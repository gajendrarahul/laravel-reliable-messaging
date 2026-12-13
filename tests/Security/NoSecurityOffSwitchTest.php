<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Security;

use PHPUnit\Framework\TestCase;

/**
 * docs/implementation/phase-07-security.md, section 20: never a setting that turns off TLS
 * verification, signature verification or redirect blocking. Nothing in src/ may do it,
 * and the configuration file may not offer it.
 */
final class NoSecurityOffSwitchTest extends TestCase
{
    /**
     * @return array<string, string> a pattern for what must not appear, by what it would do
     */
    private static function forbidden(): array
    {
        return [
            'turning off certificate checks (Guzzle)' => '/[\'"]verify[\'"]\s*=>\s*false/',
            'turning off the peer check' => '/CURLOPT_SSL_VERIFYPEER\s*=>\s*(false|0)\b/',
            'turning off the host name check' => '/CURLOPT_SSL_VERIFYHOST\s*=>\s*(false|0)\b/',
            'turning off the certificate status check' => '/CURLOPT_PROXY_SSL_VERIFY(PEER|HOST)\s*=>\s*(false|0)\b/',
            'following redirects (curl)' => '/CURLOPT_FOLLOWLOCATION\s*=>\s*(true|1)\b/',
            'following redirects (Guzzle)' => '/[\'"]allow_redirects[\'"]\s*=>\s*(true|\[)/',
            'a proxy from the environment' => '/getenv\(\s*[\'"](https?|all)_proxy/i',
            'an unverified TLS context' => '/[\'"]verify_peer(_name)?[\'"]\s*=>\s*false/',
            'a comparison that skips the signature' => '/skip_?signature|verify_?signature\s*=>\s*false|signature_?check\s*=>\s*false/i',
        ];
    }

    public function test_the_source_has_no_way_to_turn_a_check_off(): void
    {
        $hits = [];

        foreach ($this->files(__DIR__.'/../../src') as $path => $code) {
            foreach (self::forbidden() as $what => $pattern) {
                if (preg_match($pattern, $code) === 1) {
                    $hits[] = "{$path}: {$what}";
                }
            }
        }

        self::assertSame([], $hits);
    }

    public function test_the_patterns_do_catch_what_they_describe(): void
    {
        $bad = [
            "['verify' => false]" => 'turning off certificate checks (Guzzle)',
            'CURLOPT_SSL_VERIFYPEER => false' => 'turning off the peer check',
            'CURLOPT_SSL_VERIFYHOST => 0,' => 'turning off the host name check',
            'CURLOPT_FOLLOWLOCATION => true' => 'following redirects (curl)',
            "'allow_redirects' => true" => 'following redirects (Guzzle)',
            "'allow_redirects' => ['max' => 3]" => 'following redirects (Guzzle)',
            "getenv('HTTPS_PROXY')" => 'a proxy from the environment',
        ];

        foreach ($bad as $code => $what) {
            self::assertSame(1, preg_match(self::forbidden()[$what], $code), $code);
        }

        foreach (["['verify' => \$this->caBundle ?? true]", "'allow_redirects' => false", 'CURLOPT_FOLLOWLOCATION => false'] as $fine) {
            foreach (self::forbidden() as $pattern) {
                self::assertSame(0, preg_match($pattern, $fine), $fine);
            }
        }
    }

    /** Classification is IpRangePolicy's binary comparison; PHP's address filters are only an extra assertion in tests. */
    public function test_no_address_is_classified_with_php_filters_alone(): void
    {
        $hits = [];

        foreach ($this->files(__DIR__.'/../../src') as $path => $code) {
            if (preg_match('/filter_var\s*\(|FILTER_FLAG_NO_(PRIV|RES)_RANGE|FILTER_FLAG_GLOBAL_RANGE/', $code) === 1) {
                $hits[] = $path;
            }
        }

        self::assertSame([], $hits);
    }

    public function test_the_configuration_offers_no_such_switch(): void
    {
        $keys = $this->keys((array) require __DIR__.'/../../config/reliable-messaging.php');

        foreach ($keys as $key) {
            self::assertDoesNotMatchRegularExpression('/verify|insecure_tls|disable_tls|skip_|follow_redirects|allow_redirects|ssl_?verif/i', str_replace('allow_insecure_http', '', $key), $key);
        }
    }

    /**
     * @param  array<array-key, mixed>  $config
     * @return list<string>
     */
    private function keys(array $config, string $prefix = ''): array
    {
        $keys = [];

        foreach ($config as $key => $value) {
            $path = $prefix.$key;
            $keys[] = $path;

            if (is_array($value) && ! array_is_list($value)) {
                array_push($keys, ...$this->keys($value, "{$path}."));
            }
        }

        return $keys;
    }

    /**
     * @return \Generator<string, string>
     */
    private function files(string $directory): \Generator
    {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator((string) realpath($directory), \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                yield $file->getPathname() => (string) file_get_contents($file->getPathname());
            }
        }
    }
}
