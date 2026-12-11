<?php

declare(strict_types=1);

namespace App\Tests\Unit\DocumentIngestion\Infrastructure\Security;

use App\DocumentIngestion\Domain\Source\EncryptedCredentials;
use App\DocumentIngestion\Domain\Source\Exception\UndecryptableCredentials;
use App\DocumentIngestion\Infrastructure\Security\InvalidEncryptionKey;
use App\DocumentIngestion\Infrastructure\Security\SodiumCredentialCipher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SodiumCredentialCipherTest extends TestCase
{
    private const string SECRET = '{"type":"service_account","private_key":"-----BEGIN PRIVATE KEY-----\nMIIE...\n-----END PRIVATE KEY-----\n","client_email":"kerno@proyecto.iam.gserviceaccount.com"}';

    public function testRoundTrip(): void
    {
        $cipher = new SodiumCredentialCipher(self::key());

        $encrypted = $cipher->encrypt(self::SECRET);

        self::assertSame(self::SECRET, $cipher->decrypt($encrypted));
        self::assertSame(1, $encrypted->keyVersion());
        self::assertStringStartsWith('v1:', $encrypted->value);
        self::assertStringNotContainsString('service_account', $encrypted->value);
    }

    public function testPayloadIsNoncePlusCiphertextWithItsMac(): void
    {
        $encrypted = (new SodiumCredentialCipher(self::key()))->encrypt('abc');

        $payload = base64_decode(substr($encrypted->value, 3), true);

        self::assertIsString($payload);
        self::assertSame(\SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + \SODIUM_CRYPTO_SECRETBOX_MACBYTES + 3, \strlen($payload));
    }

    public function testRoundTripOfLargeAndMultibyteContent(): void
    {
        $cipher = new SodiumCredentialCipher(self::key());
        $secret = str_repeat("clave ñ € \u{1F511}\n", 800);

        self::assertSame($secret, $cipher->decrypt($cipher->encrypt($secret)));
    }

    public function testEveryEncryptionUsesANewNonce(): void
    {
        $cipher = new SodiumCredentialCipher(self::key());

        $first = $cipher->encrypt(self::SECRET);
        $second = $cipher->encrypt(self::SECRET);

        self::assertNotSame($first->value, $second->value);
        self::assertNotSame(self::nonceOf($first), self::nonceOf($second));
        self::assertSame(self::SECRET, $cipher->decrypt($second));
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function tamperedPositions(): iterable
    {
        yield 'nonce' => [0];
        yield 'MAC' => [\SODIUM_CRYPTO_SECRETBOX_NONCEBYTES];
        yield 'texto cifrado' => [\SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + \SODIUM_CRYPTO_SECRETBOX_MACBYTES + 5];
    }

    /**
     * Poly1305 detecta cualquier cambio.
     */
    #[DataProvider('tamperedPositions')]
    public function testTamperedPayloadIsRejected(int $position): void
    {
        $cipher = new SodiumCredentialCipher(self::key());
        $payload = (string) base64_decode(substr($cipher->encrypt(self::SECRET)->value, 3), true);
        $payload[$position] = \chr(\ord($payload[$position]) ^ 0x01);

        $this->expectException(UndecryptableCredentials::class);
        $cipher->decrypt(new EncryptedCredentials('v1:'.base64_encode($payload)));
    }

    public function testAnotherKeyCannotDecrypt(): void
    {
        $encrypted = (new SodiumCredentialCipher(self::key()))->encrypt(self::SECRET);

        try {
            (new SodiumCredentialCipher(self::key('otra')))->decrypt($encrypted);
            self::fail('Se esperaba UndecryptableCredentials.');
        } catch (UndecryptableCredentials $e) {
            self::assertStringNotContainsString($encrypted->value, $e->getMessage());
        }
    }

    public function testTruncatedPayloadIsRejected(): void
    {
        $this->expectException(UndecryptableCredentials::class);
        (new SodiumCredentialCipher(self::key()))->decrypt(new EncryptedCredentials('v1:QUJD'));
    }

    public function testUnknownKeyVersionIsRejected(): void
    {
        $cipher = new SodiumCredentialCipher(self::key());
        $encrypted = $cipher->encrypt(self::SECRET);

        $this->expectException(UndecryptableCredentials::class);
        $this->expectExceptionMessage('versión de clave 2');
        $cipher->decrypt(new EncryptedCredentials('v2:'.substr($encrypted->value, 3)));
    }

    public function testMissingKeyIsAConfigurationError(): void
    {
        $this->expectException(InvalidEncryptionKey::class);
        $this->expectExceptionMessage('Falta INTEGRATION_ENCRYPTION_KEY');
        new SodiumCredentialCipher('');
    }

    /**
     * @return iterable<string, array{positive-int}>
     */
    public static function wrongKeyLengths(): iterable
    {
        yield '16 bytes' => [16];
        yield '31 bytes' => [31];
        yield '33 bytes' => [33];
        yield '64 bytes' => [64];
    }

    /**
     * @param positive-int $length
     */
    #[DataProvider('wrongKeyLengths')]
    public function testKeyMustBeExactly32Bytes(int $length): void
    {
        $key = random_bytes($length);

        try {
            new SodiumCredentialCipher($key);
            self::fail('Se esperaba InvalidEncryptionKey.');
        } catch (InvalidEncryptionKey $e) {
            self::assertStringContainsString(\sprintf('mide %d', $length), $e->getMessage());
            self::assertStringNotContainsString($key, $e->getMessage());
            self::assertStringNotContainsString(base64_encode($key), $e->getMessage());
        }
    }

    public function testKeyIsNotShownWhenDumpedNorSerializable(): void
    {
        $key = self::key();
        $cipher = new SodiumCredentialCipher($key);

        self::assertStringNotContainsString($key, print_r($cipher, true));
        ob_start();
        var_dump($cipher);
        self::assertStringNotContainsString($key, (string) ob_get_clean());

        $this->expectException(\LogicException::class);
        serialize($cipher);
    }

    public function testPlaintextNeverAppearsInDecryptionErrors(): void
    {
        $cipher = new SodiumCredentialCipher(self::key());
        $encrypted = $cipher->encrypt(self::SECRET);

        try {
            (new SodiumCredentialCipher(self::key('otra')))->decrypt($encrypted);
            self::fail('Se esperaba UndecryptableCredentials.');
        } catch (UndecryptableCredentials $e) {
            self::assertStringNotContainsString('private_key', $e->getMessage());
            self::assertStringNotContainsString('private_key', $e->getTraceAsString());
        }
    }

    private static function key(string $seed = 'clave'): string
    {
        return hash('sha256', $seed, true);
    }

    private static function nonceOf(EncryptedCredentials $credentials): string
    {
        return substr((string) base64_decode(substr($credentials->value, 3), true), 0, \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    }
}
