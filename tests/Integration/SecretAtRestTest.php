<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Contracts\SecretCipher;
use Gajendrarahul\ReliableMessaging\Domain\Security\SigningSecret;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\SecretDecryptionFailed;
use Gajendrarahul\ReliableMessaging\Infrastructure\Security\LaravelSecretCipher;
use Gajendrarahul\ReliableMessaging\Tests\Support\HttpDeliveryTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\IndependentVerifier;
use Illuminate\Contracts\Encryption\StringEncrypter;
use Illuminate\Encryption\Encrypter;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * docs/security/secret-management.md, "APP_KEY rotation": ciphertexts written under an
 * old key still work while that key is in APP_PREVIOUS_KEYS, and stop being readable
 * (a configuration failure that dead-letters, never an unsigned request) when it is not.
 */
final class SecretAtRestTest extends HttpDeliveryTestCase
{
    private const OLD_KEY = 'old-app-key-32-bytes-long-123456';

    private const NEW_KEY = 'new-app-key-32-bytes-long-654321';

    #[DataProvider('engines')]
    public function test_a_secret_written_under_the_old_key_is_signed_with_while_the_old_key_is_listed(string $server): void
    {
        $db = $this->httpDatabase($server);
        $receiver = $this->receiver();
        $old = $this->encrypter(self::OLD_KEY);
        $stored = $old->encryptString(self::SECRET);

        $this->useAppKeys(self::NEW_KEY, [self::OLD_KEY]);
        $id = $this->sendTo($db, $receiver->url(), ['secret_encrypted' => $stored]);

        self::assertSame(['delivered', null, null], $this->outcome($db, $id));
        $request = $receiver->requests()[0];
        self::assertTrue(IndependentVerifier::verifies(self::SECRET, $request->header('webhook-id'), $request->header('webhook-timestamp'), $request->body, $request->header('webhook-signature')));
    }

    #[DataProvider('engines')]
    public function test_without_the_old_key_nothing_is_sent_and_the_delivery_dead_letters(string $server): void
    {
        $db = $this->httpDatabase($server);
        $receiver = $this->receiver();
        $stored = $this->encrypter(self::OLD_KEY)->encryptString(self::SECRET);

        $this->useAppKeys(self::NEW_KEY, []);
        $id = $this->sendTo($db, $receiver->url(), ['secret_encrypted' => $stored]);

        self::assertSame(['dead_lettered', 'configuration', 'secret_decrypt_failed'], $this->outcome($db, $id));
        self::assertSame([], $receiver->requests(), 'There is no unsigned mode.');
    }

    public function test_a_secret_is_not_readable_from_its_ciphertext_without_the_key(): void
    {
        $stored = $this->encrypter(self::OLD_KEY)->encryptString(self::SECRET);

        self::assertStringNotContainsString(self::SECRET, $stored);
        self::assertStringNotContainsString(substr(self::SECRET, 6), $stored);
        self::assertStringNotContainsString(base64_encode(self::SECRET), $stored);
    }

    public function test_the_failure_to_decrypt_shows_neither_the_ciphertext_nor_the_secret(): void
    {
        $stored = $this->encrypter(self::OLD_KEY)->encryptString(self::SECRET);

        try {
            (new LaravelSecretCipher($this->encrypter(self::NEW_KEY)))->decrypt($stored);
            self::fail('It decrypted.');
        } catch (SecretDecryptionFailed $e) {
            $text = $e->getMessage().$e->getTraceAsString().get_debug_type($e->getPrevious());
            self::assertStringNotContainsString($stored, $text);
            self::assertStringNotContainsString(substr(self::SECRET, 6), $text);
            self::assertNull($e->getPrevious());
        }
    }

    public function test_each_encryption_of_the_same_secret_differs(): void
    {
        $cipher = new LaravelSecretCipher($this->encrypter(self::OLD_KEY));
        $secret = new SigningSecret(self::SECRET);

        self::assertNotSame($cipher->encrypt($secret), $cipher->encrypt($secret));
        self::assertSame(self::SECRET, $cipher->decrypt($cipher->encrypt($secret))->reveal());
    }

    /**
     * @param  list<string>  $previous
     */
    private function useAppKeys(string $key, array $previous): void
    {
        $encrypter = $this->encrypter($key);
        $encrypter->previousKeys($previous);
        $this->application()->instance(StringEncrypter::class, $encrypter);
        $this->application()->forgetInstance(SecretCipher::class);
    }

    private function encrypter(string $key): Encrypter
    {
        return new Encrypter($key, 'aes-256-cbc');
    }
}
