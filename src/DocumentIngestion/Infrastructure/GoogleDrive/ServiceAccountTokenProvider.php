<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Infrastructure\GoogleDrive;

use App\DocumentIngestion\Domain\Source\CredentialCipher;
use App\DocumentIngestion\Domain\Source\Exception\RemoteAccessDenied;
use App\DocumentIngestion\Domain\Source\Exception\RemoteSourceUnavailable;
use App\DocumentIngestion\Domain\Source\Exception\UndecryptableCredentials;
use App\DocumentIngestion\Domain\Source\SourceConnection;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Token de acceso OAuth 2.0 de una cuenta de servicio (D15): aserción JWT
 * firmada con RS256 y canjeada en el token_uri de la clave.
 *
 * - Ámbito único drive.readonly: la cuenta nunca puede modificar Drive.
 * - El token solo se guarda en la memoria de este proceso, como mucho 55
 *   minutos; nunca en la base de datos ni en una caché compartida. Si las
 *   credenciales de la conexión cambian, el token anterior deja de usarse.
 * - La clave privada se descifra solo para firmar y se borra después.
 * - Ningún mensaje de error incluye el token, la aserción ni la clave.
 */
final class ServiceAccountTokenProvider
{
    public const string SCOPE = 'https://www.googleapis.com/auth/drive.readonly';
    public const string GRANT_TYPE = 'urn:ietf:params:oauth:grant-type:jwt-bearer';

    /** Vida máxima del token en caché, por debajo de la hora que concede Google. */
    private const int CACHE_SECONDS = 55 * 60;

    /** Margen para no usar un token que caduque durante la petición. */
    private const int EXPIRY_MARGIN_SECONDS = 60;

    private const int ASSERTION_LIFETIME_SECONDS = 3600;
    private const float TIMEOUT_SECONDS = 30.0;

    /** @var array<string, array{token: string, expiresAt: int}> */
    private array $tokens = [];

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly CredentialCipher $cipher,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @throws RemoteAccessDenied      credenciales ilegibles o rechazadas por Google
     * @throws RemoteSourceUnavailable
     */
    public function accessToken(SourceConnection $connection): string
    {
        $cacheKey = self::cacheKey($connection);
        $now = $this->clock->now()->getTimestamp();
        $cached = $this->tokens[$cacheKey] ?? null;
        if (null !== $cached && $cached['expiresAt'] > $now) {
            return $cached['token'];
        }

        $this->forget($connection);
        [$token, $expiresIn] = $this->exchange($connection, $now);
        $this->tokens[$cacheKey] = [
            'token' => $token,
            'expiresAt' => $now + min(self::CACHE_SECONDS, $expiresIn - self::EXPIRY_MARGIN_SECONDS),
        ];

        return $token;
    }

    /**
     * Descarta el token de la conexión (Google lo rechazó o se verifica de
     * nuevo la conexión).
     */
    public function forget(SourceConnection $connection): void
    {
        $prefix = $connection->id()->value.'|';
        foreach (array_keys($this->tokens) as $key) {
            if (str_starts_with($key, $prefix)) {
                unset($this->tokens[$key]);
            }
        }
    }

    /**
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return ['tokens' => \sprintf('[%d en memoria]', \count($this->tokens))];
    }

    public function __serialize(): array
    {
        throw new \LogicException('ServiceAccountTokenProvider no se puede serializar.');
    }

    /**
     * @return array{string, int}
     */
    private function exchange(SourceConnection $connection, int $now): array
    {
        $key = $this->decryptKey($connection);
        try {
            $tokenUri = $key->tokenUri();
            $assertion = $this->signedAssertion($key, $now);
        } finally {
            $key->wipe();
        }

        try {
            $response = $this->httpClient->request('POST', $tokenUri, [
                'body' => ['grant_type' => self::GRANT_TYPE, 'assertion' => $assertion],
                'timeout' => self::TIMEOUT_SECONDS,
                'max_duration' => self::TIMEOUT_SECONDS,
            ]);
            $status = $response->getStatusCode();
            $body = $response->getContent(false);
        } catch (ExceptionInterface $e) {
            throw RemoteSourceUnavailable::because('No se pudo contactar con el servicio de autenticación de Google: '.$e::class, $e);
        } finally {
            sodium_memzero($assertion);
        }

        $data = self::decode($body);
        if (200 === $status) {
            $token = $data['access_token'] ?? null;
            $expiresIn = $data['expires_in'] ?? null;
            if (!\is_string($token) || '' === $token || !\is_int($expiresIn) || $expiresIn <= self::EXPIRY_MARGIN_SECONDS) {
                throw RemoteSourceUnavailable::because('La respuesta del servicio de autenticación de Google no contiene un token válido.');
            }

            return [$token, $expiresIn];
        }

        $detail = self::errorDetail($data, $status);
        if (429 === $status || $status >= 500) {
            throw RemoteSourceUnavailable::because('El servicio de autenticación de Google no responde: '.$detail);
        }

        throw RemoteAccessDenied::because('Google rechazó las credenciales de la cuenta de servicio: '.$detail);
    }

    private function decryptKey(SourceConnection $connection): GoogleServiceAccountKey
    {
        try {
            $json = $this->cipher->decrypt($connection->credentials());
        } catch (UndecryptableCredentials $e) {
            throw RemoteAccessDenied::because('Las credenciales de la conexión no se pueden descifrar: '.$e->getMessage(), $e);
        }

        try {
            return GoogleServiceAccountKey::fromJson($json);
        } catch (InvalidServiceAccountKey $e) {
            throw RemoteAccessDenied::because('Las credenciales de la conexión no son una clave de cuenta de servicio válida: '.$e->getMessage(), $e);
        } finally {
            sodium_memzero($json);
        }
    }

    private function signedAssertion(GoogleServiceAccountKey $key, int $now): string
    {
        $header = ['alg' => 'RS256', 'typ' => 'JWT', 'kid' => $key->privateKeyId()];
        $claims = [
            'iss' => $key->clientEmail(),
            'scope' => self::SCOPE,
            'aud' => $key->tokenUri(),
            'iat' => $now,
            'exp' => $now + self::ASSERTION_LIFETIME_SECONDS,
        ];
        $input = self::base64Url(json_encode($header, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES))
            .'.'.self::base64Url(json_encode($claims, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES));

        $privateKey = openssl_pkey_get_private($key->privateKey());
        $signature = '';
        $signed = false !== $privateKey && openssl_sign($input, $signature, $privateKey, \OPENSSL_ALGO_SHA256);
        // La cola de errores de OpenSSL es global: se vacía para que ningún
        // mensaje posterior arrastre restos de la firma.
        while (false !== openssl_error_string()) {
        }
        if (!$signed || !\is_string($signature)) {
            throw RemoteAccessDenied::because('No se pudo firmar la aserción con la clave de la cuenta de servicio.');
        }

        return $input.'.'.self::base64Url($signature);
    }

    private static function cacheKey(SourceConnection $connection): string
    {
        return $connection->id()->value.'|'.hash('sha256', $connection->credentials()->value);
    }

    private static function base64Url(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    /**
     * @return array<mixed>
     */
    private static function decode(string $body): array
    {
        try {
            $data = json_decode($body, true, 16, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }

        return \is_array($data) ? $data : [];
    }

    /**
     * Solo el código y la descripción de error de OAuth, recortados: nunca
     * el cuerpo entero de la respuesta.
     *
     * @param array<mixed> $data
     */
    private static function errorDetail(array $data, int $status): string
    {
        $error = \is_string($data['error'] ?? null) ? $data['error'] : 'http_'.$status;
        $description = \is_string($data['error_description'] ?? null) ? ' ('.mb_substr($data['error_description'], 0, 200).')' : '';

        return \sprintf('HTTP %d, %s%s', $status, $error, $description);
    }
}
