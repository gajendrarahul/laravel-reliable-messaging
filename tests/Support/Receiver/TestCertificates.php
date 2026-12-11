<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Support\Receiver;

/**
 * A certificate authority made for this test run, and server certificates signed
 * by it. Nothing is committed, so nothing can expire in the repository, and
 * certificate checking never has to be turned off.
 */
final class TestCertificates
{
    private const CONFIG = <<<'INI'
        [req]
        distinguished_name = name
        [name]
        [authority]
        basicConstraints = critical,CA:TRUE
        keyUsage = critical,keyCertSign,cRLSign
        subjectKeyIdentifier = hash
        [server]
        basicConstraints = CA:FALSE
        extendedKeyUsage = serverAuth
        authorityKeyIdentifier = keyid
        subjectAltName = DNS:receiver.test,IP:127.0.0.1,IP:::1
        INI;

    private static ?self $instance = null;

    /**
     * @param  string  $authority  PEM file of the certificate authority, for http.ca_bundle
     * @param  string  $server  certificate and key for receiver.test, valid
     * @param  string  $expired  the same, already expired
     */
    private function __construct(
        public readonly string $authority,
        public readonly string $server,
        public readonly string $expired,
    ) {}

    public static function get(): self
    {
        return self::$instance ??= self::create();
    }

    private static function create(): self
    {
        $directory = sys_get_temp_dir().'/lrm-certificates-'.getmypid().'-'.bin2hex(random_bytes(4));
        mkdir($directory, 0700);
        file_put_contents($directory.'/openssl.cnf', self::CONFIG);

        $options = ['config' => $directory.'/openssl.cnf', 'digest_alg' => 'sha256'];
        // An elliptic curve key has no size to choose, but PHP 8.3 refuses to
        // make one unless private_key_bits is at least 384.
        $key = static fn (): \OpenSSLAsymmetricKey => openssl_pkey_new(
            $options + ['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1', 'private_key_bits' => 2048],
        ) ?: throw new \RuntimeException('No key: '.openssl_error_string());

        $sign = static function (string $name, \OpenSSLAsymmetricKey $subject, ?\OpenSSLCertificate $authority, \OpenSSLAsymmetricKey $signer, int $days, string $section) use ($options): \OpenSSLCertificate {
            $request = openssl_csr_new(['commonName' => $name], $subject, $options);

            if (! $request instanceof \OpenSSLCertificateSigningRequest) {
                throw new \RuntimeException('No request: '.openssl_error_string());
            }

            return openssl_csr_sign($request, $authority, $signer, $days, $options + ['x509_extensions' => $section], random_int(1, PHP_INT_MAX))
                ?: throw new \RuntimeException('Not signed: '.openssl_error_string());
        };

        $write = static function (string $file, \OpenSSLCertificate $certificate, ?\OpenSSLAsymmetricKey $private = null) use ($directory, $options): string {
            openssl_x509_export($certificate, $pem);
            $keyPem = '';

            if ($private !== null) {
                openssl_pkey_export($private, $keyPem, null, $options);
            }

            file_put_contents("{$directory}/{$file}", $pem.$keyPem);

            return "{$directory}/{$file}";
        };

        $authorityKey = $key();
        $authority = $sign('LRM test authority', $authorityKey, null, $authorityKey, 2, 'authority');
        $serverKey = $key();

        $certificates = new self(
            $write('authority.pem', $authority),
            $write('server.pem', $sign('receiver.test', $serverKey, $authority, $authorityKey, 1, 'server'), $serverKey),
            // Valid for no time at all.
            $write('expired.pem', $sign('receiver.test', $serverKey, $authority, $authorityKey, 0, 'server'), $serverKey),
        );

        register_shutdown_function(static function () use ($directory): void {
            foreach (glob($directory.'/*') ?: [] as $file) {
                unlink($file);
            }

            rmdir($directory);
        });

        return $certificates;
    }
}
