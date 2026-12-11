<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Infrastructure\GoogleDrive;

use App\DocumentIngestion\Domain\Source\Exception\RemoteAccessDenied;
use App\DocumentIngestion\Domain\Source\Exception\RemoteFileNotFound;
use App\DocumentIngestion\Domain\Source\Exception\RemoteFileTooLarge;
use App\DocumentIngestion\Domain\Source\Exception\RemoteSourceUnavailable;
use App\DocumentIngestion\Domain\Source\RemoteId;
use App\DocumentIngestion\Domain\Source\SourceConnection;
use Symfony\Component\HttpClient\RetryableHttpClient;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Peticiones GET autenticadas a la API v3 de Drive.
 *
 * Reintenta los errores transitorios (GoogleDriveRetryStrategy) y, si
 * Google rechaza el token (401), pide uno nuevo una sola vez. Los errores se
 * traducen a las excepciones del puerto:
 *
 * - 404 → RemoteFileNotFound
 * - 403 por permisos, 401 y el resto de 4xx → RemoteAccessDenied
 * - 403 exportSizeLimitExceeded → RemoteFileTooLarge (exportación)
 * - red, 429, 5xx y cuota agotada tras los reintentos → RemoteSourceUnavailable
 *
 * El token va en la cabecera Authorization y nunca en la URL, así que no
 * aparece en los mensajes de error, que solo llevan el estado HTTP, el
 * motivo y el mensaje de Google.
 */
final class GoogleDriveClient
{
    public const string BASE_URI = 'https://www.googleapis.com/drive/v3/';

    private const float IDLE_TIMEOUT_SECONDS = 60.0;
    private const float JSON_MAX_DURATION_SECONDS = 120.0;

    private readonly HttpClientInterface $http;

    public function __construct(
        HttpClientInterface $httpClient,
        private readonly ServiceAccountTokenProvider $tokens,
        int $maxRetries = 4,
        int $retryDelayMs = 1000,
    ) {
        $this->http = new RetryableHttpClient($httpClient, new GoogleDriveRetryStrategy($retryDelayMs), $maxRetries);
    }

    /**
     * @param array<string, string|int> $query
     *
     * @return array<mixed>
     *
     * @throws RemoteFileNotFound      solo si se indica $file
     * @throws RemoteAccessDenied
     * @throws RemoteSourceUnavailable
     */
    public function getJson(SourceConnection $connection, string $path, array $query, ?RemoteId $file = null): array
    {
        $response = $this->send($connection, $path, $query, ['max_duration' => self::JSON_MAX_DURATION_SECONDS]);

        try {
            $status = $response->getStatusCode();
            $body = $response->getContent(false);
        } catch (ExceptionInterface $e) {
            throw self::networkFailure($e);
        }

        if (200 !== $status) {
            throw self::failure(GoogleDriveError::fromResponse($status, $body), $file, false);
        }

        try {
            $data = json_decode($body, true, 64, \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw RemoteSourceUnavailable::because('La API de Drive devolvió una respuesta que no es JSON.', $e);
        }
        if (!\is_array($data)) {
            throw RemoteSourceUnavailable::because('La API de Drive devolvió una respuesta inesperada.');
        }

        return $data;
    }

    /**
     * Escribe el cuerpo de la respuesta en $targetPath por partes y corta la
     * transferencia en cuanto supera $maxBytes. Si falla, borra lo escrito.
     *
     * @param array<string, string|int> $query
     *
     * @throws RemoteFileTooLarge
     * @throws RemoteFileNotFound
     * @throws RemoteAccessDenied
     * @throws RemoteSourceUnavailable
     */
    public function download(SourceConnection $connection, string $path, array $query, RemoteId $file, bool $isExport, string $targetPath, int $maxBytes): void
    {
        $response = $this->send($connection, $path, $query, []);

        try {
            $status = $response->getStatusCode();
            if (200 !== $status) {
                throw self::failure(GoogleDriveError::fromResponse($status, $response->getContent(false)), $file, $isExport);
            }

            $length = $response->getHeaders(false)['content-length'][0] ?? null;
            if (is_numeric($length) && (int) $length > $maxBytes) {
                $response->cancel();
                throw self::tooLarge($file, $isExport, $maxBytes);
            }

            $this->writeTo($response, $file, $isExport, $targetPath, $maxBytes);
        } catch (ExceptionInterface $e) {
            $response->cancel();
            throw self::networkFailure($e);
        }
    }

    /**
     * @param array<string, string|int> $query
     * @param array<string, mixed>      $options
     */
    private function send(SourceConnection $connection, string $path, array $query, array $options): ResponseInterface
    {
        for ($attempt = 1; ; ++$attempt) {
            $token = $this->tokens->accessToken($connection);
            try {
                $response = $this->http->request('GET', self::BASE_URI.$path, [
                    'query' => $query,
                    'auth_bearer' => $token,
                    'timeout' => self::IDLE_TIMEOUT_SECONDS,
                ] + $options);
                $status = $response->getStatusCode();
            } catch (ExceptionInterface $e) {
                throw self::networkFailure($e);
            }

            // Un 401 indica que Google ya no acepta el token (revocado o
            // caducado antes de lo previsto): se pide otro una vez.
            if (401 !== $status || $attempt > 1) {
                return $response;
            }
            $response->cancel();
            $this->tokens->forget($connection);
        }
    }

    private function writeTo(ResponseInterface $response, RemoteId $file, bool $isExport, string $targetPath, int $maxBytes): void
    {
        $handle = @fopen($targetPath, 'w');
        if (false === $handle) {
            $response->cancel();
            throw new \RuntimeException(\sprintf('No se puede escribir el archivo temporal "%s".', $targetPath));
        }

        $completed = false;
        $written = 0;
        try {
            foreach ($this->http->stream($response) as $chunk) {
                $data = $chunk->getContent();
                $written += \strlen($data);
                if ($written > $maxBytes) {
                    $response->cancel();
                    throw self::tooLarge($file, $isExport, $maxBytes);
                }
                if ('' !== $data && false === fwrite($handle, $data)) {
                    $response->cancel();
                    throw new \RuntimeException(\sprintf('No se pudo escribir en el archivo temporal "%s".', $targetPath));
                }
            }
            $completed = true;
        } finally {
            fclose($handle);
            if (!$completed) {
                @unlink($targetPath);
            }
        }
    }

    private static function failure(GoogleDriveError $error, ?RemoteId $file, bool $isExport): \RuntimeException
    {
        if (404 === $error->status) {
            return null !== $file
                ? RemoteFileNotFound::withId($file)
                : RemoteAccessDenied::because('Drive no encuentra el recurso: '.$error->describe());
        }
        if (429 === $error->status || $error->status >= 500 || $error->hasReason(...GoogleDriveRetryStrategy::RATE_LIMIT_REASONS)) {
            return RemoteSourceUnavailable::because('La API de Drive no está disponible tras varios intentos: '.$error->describe());
        }
        if ($isExport && null !== $file && $error->hasReason('exportSizeLimitExceeded')) {
            return RemoteFileTooLarge::export($file, $error->describe());
        }

        return RemoteAccessDenied::because('Drive denegó el acceso: '.$error->describe());
    }

    private static function tooLarge(RemoteId $file, bool $isExport, int $maxBytes): RemoteFileTooLarge
    {
        return $isExport
            ? RemoteFileTooLarge::export($file, \sprintf('el archivo exportado supera %d bytes', $maxBytes))
            : RemoteFileTooLarge::download($file, $maxBytes);
    }

    private static function networkFailure(ExceptionInterface $e): RemoteSourceUnavailable
    {
        return RemoteSourceUnavailable::because('Error de red con la API de Drive: '.$e->getMessage(), $e);
    }
}
