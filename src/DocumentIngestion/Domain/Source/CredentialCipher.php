<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Source;

use App\DocumentIngestion\Domain\Source\Exception\UndecryptableCredentials;

/**
 * Cifrado en reposo de las credenciales de una conexión (D14). Solo los
 * adaptadores de Infrastructure lo usan: el texto en claro no pasa por
 * Application ni por el bus.
 */
interface CredentialCipher
{
    public function encrypt(#[\SensitiveParameter] string $plaintext): EncryptedCredentials;

    /**
     * @throws UndecryptableCredentials si el texto está manipulado, se cifró
     *                                  con otra clave o con una versión de
     *                                  clave desconocida
     */
    public function decrypt(EncryptedCredentials $credentials): string;
}
