<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Infrastructure\GoogleDrive;

/**
 * Clave JSON de una cuenta de servicio de Google Cloud (D14), validada:
 * tipo service_account, campos obligatorios, clave privada RSA PEM de al
 * menos 2048 bits y token_uri de Google por HTTPS (la aserción JWT firmada
 * nunca se envía a otro sitio).
 *
 * El secreto no sale por accidente: no hay __toString, var_dump y print_r
 * muestran la clave oculta (__debugInfo), no se puede serializar y los
 * parámetros que lo llevan son #[\SensitiveParameter] (fuera de las trazas
 * de las excepciones).
 */
final class GoogleServiceAccountKey
{
    public const string TYPE = 'service_account';
    private const array TRUSTED_TOKEN_HOSTS = ['oauth2.googleapis.com', 'accounts.google.com'];
    private const int MIN_RSA_BITS = 2048;

    private function __construct(
        private readonly string $projectId,
        private readonly string $privateKeyId,
        #[\SensitiveParameter]
        private ?string $privateKey,
        private readonly string $clientEmail,
        private readonly string $tokenUri,
        #[\SensitiveParameter]
        private ?string $json,
    ) {
    }

    /**
     * @throws InvalidServiceAccountKey
     */
    public static function fromJson(#[\SensitiveParameter] string $json): self
    {
        try {
            $data = json_decode($json, true, 16, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw InvalidServiceAccountKey::notJson();
        }
        if (!\is_array($data)) {
            throw InvalidServiceAccountKey::notJson();
        }

        $type = $data['type'] ?? null;
        if (self::TYPE !== $type) {
            throw InvalidServiceAccountKey::notAServiceAccount(\is_string($type) ? $type : get_debug_type($type));
        }

        $clientEmail = strtolower(self::requiredString($data, 'client_email'));
        if (false === filter_var($clientEmail, \FILTER_VALIDATE_EMAIL)) {
            throw InvalidServiceAccountKey::invalidClientEmail();
        }

        $tokenUri = self::requiredString($data, 'token_uri');
        $parts = parse_url($tokenUri);
        if (!\is_array($parts) || 'https' !== ($parts['scheme'] ?? null) || !\in_array($parts['host'] ?? null, self::TRUSTED_TOKEN_HOSTS, true) || isset($parts['user']) || isset($parts['port'])) {
            throw InvalidServiceAccountKey::untrustedTokenUri();
        }

        $privateKey = self::requiredString($data, 'private_key');
        self::assertRsaPrivateKey($privateKey);

        return new self(
            self::requiredString($data, 'project_id'),
            self::requiredString($data, 'private_key_id'),
            $privateKey,
            $clientEmail,
            $tokenUri,
            $json,
        );
    }

    public function projectId(): string
    {
        return $this->projectId;
    }

    public function privateKeyId(): string
    {
        return $this->privateKeyId;
    }

    /**
     * Email de la cuenta: con él se comparten las carpetas y es el "iss" del
     * JWT. No es secreto.
     */
    public function clientEmail(): string
    {
        return $this->clientEmail;
    }

    public function tokenUri(): string
    {
        return $this->tokenUri;
    }

    /**
     * Clave privada PEM, para firmar la aserción JWT (paso 4).
     */
    public function privateKey(): string
    {
        return $this->privateKey ?? throw self::wiped();
    }

    /**
     * El JSON original, para cifrarlo con CredentialCipher.
     */
    public function json(): string
    {
        return $this->json ?? throw self::wiped();
    }

    /**
     * Sobrescribe en memoria la clave y el JSON cuando ya no hacen falta.
     * Es de mejor esfuerzo: sodium_memzero solo sobrescribe una cadena que
     * nadie más comparte; si no, solo suelta esta referencia. Después,
     * privateKey() y json() lanzan una excepción.
     */
    public function wipe(): void
    {
        if (null !== $this->privateKey) {
            sodium_memzero($this->privateKey);
        }
        if (null !== $this->json) {
            sodium_memzero($this->json);
        }
    }

    /**
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return [
            'projectId' => $this->projectId,
            'privateKeyId' => $this->privateKeyId,
            'clientEmail' => $this->clientEmail,
            'tokenUri' => $this->tokenUri,
            'privateKey' => '[oculta]',
        ];
    }

    public function __serialize(): array
    {
        throw new \LogicException('GoogleServiceAccountKey no se puede serializar.');
    }

    private static function wiped(): \LogicException
    {
        return new \LogicException('La clave de la cuenta de servicio ya se ha borrado de memoria.');
    }

    /**
     * @param array<mixed> $data
     */
    private static function requiredString(array $data, string $field): string
    {
        $value = $data[$field] ?? null;
        if (!\is_string($value) || '' === trim($value)) {
            throw InvalidServiceAccountKey::missingField($field);
        }

        return trim($value);
    }

    private static function assertRsaPrivateKey(#[\SensitiveParameter] string $pem): void
    {
        $key = openssl_pkey_get_private($pem);
        // La cola de errores de OpenSSL es global: se vacía para que ningún
        // mensaje posterior arrastre restos de este análisis.
        while (false !== openssl_error_string()) {
        }
        if (false === $key) {
            throw InvalidServiceAccountKey::invalidPrivateKey();
        }

        $details = openssl_pkey_get_details($key);
        if (false === $details || \OPENSSL_KEYTYPE_RSA !== ($details['type'] ?? null)) {
            throw InvalidServiceAccountKey::invalidPrivateKey();
        }
        $bits = $details['bits'] ?? 0;
        if (!\is_int($bits) || $bits < self::MIN_RSA_BITS) {
            throw InvalidServiceAccountKey::weakPrivateKey(\is_int($bits) ? $bits : 0);
        }
    }
}
