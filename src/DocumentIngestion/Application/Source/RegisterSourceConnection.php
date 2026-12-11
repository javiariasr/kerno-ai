<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Application\Source;

use App\IdentityAccess\Application\Security\SecurityContext;
use App\Shared\Application\Bus\Command;

/**
 * Alta de una conexión (D25). Las credenciales llegan ya cifradas
 * (CredentialCipher, en Infrastructure): el JSON en claro nunca pasa por
 * Application ni por el bus (D14).
 *
 * @param string $encryptedCredentials valor de EncryptedCredentials ("v1:…")
 * @param string $principalEmail       email de la cuenta de servicio, leído de la clave antes de cifrarla
 */
final readonly class RegisterSourceConnection implements Command
{
    public function __construct(
        public SecurityContext $actor,
        public string $connectionId,
        public string $provider,
        public string $name,
        public string $encryptedCredentials,
        public string $principalEmail,
    ) {
    }

    /**
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return ['connectionId' => $this->connectionId, 'provider' => $this->provider, 'name' => $this->name, 'principalEmail' => $this->principalEmail, 'encryptedCredentials' => '[cifradas]'];
    }
}
