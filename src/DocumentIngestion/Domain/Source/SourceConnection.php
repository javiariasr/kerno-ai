<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Source;

use App\DocumentIngestion\Domain\Source\Exception\InvalidSourceConnection;

/**
 * Credenciales de acceso a un proveedor (una cuenta de servicio de Google,
 * D14), cifradas. principalEmail es la cuenta con la que hay que compartir
 * las carpetas; no es secreta y se muestra en la interfaz.
 *
 * Se registra después de comprobar las credenciales contra el proveedor, así
 * que empieza activa.
 */
final class SourceConnection
{
    public const int MAX_NAME_LENGTH = 100;
    public const int MAX_EMAIL_LENGTH = 180;
    private const int ERROR_MAX_LENGTH = 1000;

    private string $name;
    private string $principalEmail;
    private ConnectionStatus $status;
    private \DateTimeImmutable $lastCheckedAt;
    private ?string $lastError = null;
    private \DateTimeImmutable $updatedAt;

    /**
     * Bloqueo optimista: lo incrementa la persistencia. El dominio no lo lee.
     *
     * @phpstan-ignore property.onlyWritten
     */
    private int $version = 1;

    private function __construct(
        private readonly SourceConnectionId $id,
        private readonly SourceProvider $provider,
        string $name,
        private EncryptedCredentials $credentials,
        string $principalEmail,
        private readonly SourceUserId $createdBy,
        private readonly \DateTimeImmutable $createdAt,
    ) {
        $this->name = self::validName($name);
        $this->principalEmail = self::validEmail($principalEmail);
        $this->status = ConnectionStatus::Active;
        $this->lastCheckedAt = $createdAt;
        $this->updatedAt = $createdAt;
    }

    public static function register(
        SourceConnectionId $id,
        SourceProvider $provider,
        string $name,
        EncryptedCredentials $credentials,
        string $principalEmail,
        SourceUserId $createdBy,
        \DateTimeImmutable $now,
    ): self {
        return new self($id, $provider, $name, $credentials, $principalEmail, $createdBy, $now);
    }

    /**
     * Sustituye las credenciales (rotación de la clave de la cuenta de
     * servicio). Como en el registro, se llama tras comprobarlas.
     */
    public function replaceCredentials(EncryptedCredentials $credentials, string $principalEmail, \DateTimeImmutable $now): void
    {
        $this->credentials = $credentials;
        $this->principalEmail = self::validEmail($principalEmail);
        $this->markVerified($now);
    }

    public function rename(string $name, \DateTimeImmutable $now): void
    {
        $this->name = self::validName($name);
        $this->updatedAt = $now;
    }

    public function markVerified(\DateTimeImmutable $now): void
    {
        $this->status = ConnectionStatus::Active;
        $this->lastError = null;
        $this->lastCheckedAt = $now;
        $this->updatedAt = $now;
    }

    public function markInvalid(string $error, \DateTimeImmutable $now): void
    {
        $error = trim($error);
        if ('' === $error) {
            throw InvalidSourceConnection::emptyError();
        }

        $this->status = ConnectionStatus::Invalid;
        $this->lastError = mb_substr($error, 0, self::ERROR_MAX_LENGTH);
        $this->lastCheckedAt = $now;
        $this->updatedAt = $now;
    }

    public function isActive(): bool
    {
        return ConnectionStatus::Active === $this->status;
    }

    public function id(): SourceConnectionId
    {
        return $this->id;
    }

    public function provider(): SourceProvider
    {
        return $this->provider;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function credentials(): EncryptedCredentials
    {
        return $this->credentials;
    }

    public function principalEmail(): string
    {
        return $this->principalEmail;
    }

    public function status(): ConnectionStatus
    {
        return $this->status;
    }

    public function lastCheckedAt(): \DateTimeImmutable
    {
        return $this->lastCheckedAt;
    }

    public function lastError(): ?string
    {
        return $this->lastError;
    }

    public function createdBy(): SourceUserId
    {
        return $this->createdBy;
    }

    public function createdAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function updatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    private static function validName(string $name): string
    {
        $normalized = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        if ('' === $normalized || mb_strlen($normalized) > self::MAX_NAME_LENGTH) {
            throw InvalidSourceConnection::invalidName($name);
        }

        return $normalized;
    }

    private static function validEmail(string $email): string
    {
        $normalized = strtolower(trim($email));
        if (\strlen($normalized) > self::MAX_EMAIL_LENGTH || false === filter_var($normalized, \FILTER_VALIDATE_EMAIL)) {
            throw InvalidSourceConnection::invalidPrincipalEmail($email);
        }

        return $normalized;
    }
}
