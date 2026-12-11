<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Infrastructure\Security;

use App\DocumentIngestion\Domain\Source\CredentialCipher;
use App\DocumentIngestion\Domain\Source\EncryptedCredentials;
use App\DocumentIngestion\Domain\Source\Exception\UndecryptableCredentials;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * XSalsa20-Poly1305 (sodium_crypto_secretbox) con un nonce aleatorio por
 * cifrado. Formato: "v1:" . base64(nonce . texto cifrado con su MAC).
 *
 * La versión identifica la clave: para rotarla habrá que aceptar la anterior
 * al descifrar y volver a cifrar las conexiones con la nueva.
 *
 * La clave se valida al instanciar el servicio. Symfony lo instancia solo
 * cuando alguien lo usa: sin clave la aplicación arranca y solo fallan las
 * operaciones con orígenes remotos.
 */
final class SodiumCredentialCipher implements CredentialCipher
{
    private const int KEY_VERSION = 1;

    /**
     * null tras __destruct(). sodium_memzero solo sobrescribe la memoria si
     * nadie más comparte la cadena (por ejemplo la caché de variables de
     * entorno); si no, solo suelta esta referencia.
     */
    private ?string $key;

    /**
     * @throws InvalidEncryptionKey si falta o no mide 32 bytes
     */
    public function __construct(
        #[Autowire('%env(base64:INTEGRATION_ENCRYPTION_KEY)%')]
        #[\SensitiveParameter]
        string $key,
    ) {
        if ('' === $key) {
            throw InvalidEncryptionKey::missing();
        }
        if (\SODIUM_CRYPTO_SECRETBOX_KEYBYTES !== \strlen($key)) {
            throw InvalidEncryptionKey::wrongLength(\strlen($key));
        }

        $this->key = $key;
    }

    public function __destruct()
    {
        if (null !== $this->key) {
            sodium_memzero($this->key);
        }
    }

    public function encrypt(#[\SensitiveParameter] string $plaintext): EncryptedCredentials
    {
        $nonce = random_bytes(\SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $payload = $nonce.sodium_crypto_secretbox($plaintext, $nonce, $this->key());
        sodium_memzero($plaintext);

        return new EncryptedCredentials(\sprintf('v%d:%s', self::KEY_VERSION, sodium_bin2base64($payload, \SODIUM_BASE64_VARIANT_ORIGINAL)));
    }

    public function decrypt(EncryptedCredentials $credentials): string
    {
        $version = $credentials->keyVersion();
        if (self::KEY_VERSION !== $version) {
            throw UndecryptableCredentials::unknownKeyVersion($version);
        }

        try {
            $payload = sodium_base642bin(substr($credentials->value, (int) strpos($credentials->value, ':') + 1), \SODIUM_BASE64_VARIANT_ORIGINAL);
        } catch (\SodiumException) {
            throw UndecryptableCredentials::malformed();
        }
        if (\strlen($payload) < \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + \SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
            throw UndecryptableCredentials::malformed();
        }

        $plaintext = sodium_crypto_secretbox_open(
            substr($payload, \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($payload, 0, \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            $this->key(),
        );
        if (false === $plaintext) {
            throw UndecryptableCredentials::authenticationFailed();
        }

        return $plaintext;
    }

    /**
     * Ni var_dump ni el profiler muestran la clave.
     *
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return ['key' => '[oculta]'];
    }

    public function __serialize(): array
    {
        throw new \LogicException('SodiumCredentialCipher no se puede serializar.');
    }

    private function key(): string
    {
        return $this->key ?? throw new \LogicException('La clave ya se ha borrado de memoria.');
    }
}
