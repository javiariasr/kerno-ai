<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Infrastructure\GoogleDrive;

use App\DocumentIngestion\Domain\Document\DocumentFormat;
use App\DocumentIngestion\Domain\Document\Exception\InvalidFileName;
use App\DocumentIngestion\Domain\Document\FileName;
use App\DocumentIngestion\Domain\Source\Exception\InvalidRemoteReference;
use App\DocumentIngestion\Domain\Source\Exception\RemoteAccessDenied;
use App\DocumentIngestion\Domain\Source\Exception\RemoteFileNotFound;
use App\DocumentIngestion\Domain\Source\Exception\RemoteSourceUnavailable;
use App\DocumentIngestion\Domain\Source\RemoteDocumentSource;
use App\DocumentIngestion\Domain\Source\RemoteFile;
use App\DocumentIngestion\Domain\Source\RemoteFingerprint;
use App\DocumentIngestion\Domain\Source\RemoteFolder;
use App\DocumentIngestion\Domain\Source\RemoteId;
use App\DocumentIngestion\Domain\Source\SourceConnection;
use App\DocumentIngestion\Domain\Source\SourceProvider;

/**
 * Google Drive con una cuenta de servicio (D14, D15) y la API v3, sin la
 * librería de Google.
 *
 * - supportsAllDrives=true en files.get y files.list, e
 *   includeItemsFromAllDrives=true en files.list, para que las unidades
 *   compartidas funcionen igual que "Mi unidad". files.export no admite
 *   esos parámetros.
 * - El listado es completo y recursivo (D22). Si una página o subcarpeta
 *   falla, el generador lanza la excepción: nunca termina como si el
 *   listado estuviera completo (D19).
 * - Los accesos directos se devuelven marcados (isShortcut) para que
 *   ImportPolicy los descarte, y nunca se sigue su destino (D21): podría
 *   estar fuera de la carpeta vinculada y de su departamento.
 * - Documentos, Hojas y Presentaciones de Google se exportan a DOCX, XLSX y
 *   PPTX con un máximo de 10 MB (D21); el resto de formatos nativos no se
 *   exporta y queda como no admitido.
 */
final readonly class GoogleDriveDocumentSource implements RemoteDocumentSource
{
    public const string FOLDER_MIME_TYPE = 'application/vnd.google-apps.folder';
    public const string SHORTCUT_MIME_TYPE = 'application/vnd.google-apps.shortcut';
    public const int EXPORT_MAX_BYTES = 10 * 1024 * 1024;

    private const array EXPORT_FORMATS = [
        'application/vnd.google-apps.document' => DocumentFormat::Docx,
        'application/vnd.google-apps.spreadsheet' => DocumentFormat::Xlsx,
        'application/vnd.google-apps.presentation' => DocumentFormat::Pptx,
    ];

    private const int PAGE_SIZE = 1000;
    private const string FILE_FIELDS = 'id,name,mimeType,size,md5Checksum,sha256Checksum,modifiedTime,version';

    public function __construct(
        private GoogleDriveClient $client,
        private ServiceAccountTokenProvider $tokens,
    ) {
    }

    public function supports(SourceProvider $provider): bool
    {
        return match ($provider) {
            SourceProvider::GoogleDrive => true,
        };
    }

    public function verifyConnection(SourceConnection $connection): void
    {
        // Se descarta el token en caché para comprobar de verdad la clave.
        $this->tokens->forget($connection);
        $this->tokens->accessToken($connection);
    }

    public function describeFolder(SourceConnection $connection, RemoteId $folderId): RemoteFolder
    {
        try {
            $item = $this->client->getJson($connection, 'files/'.rawurlencode($folderId->value), [
                'fields' => 'id,name,mimeType,trashed,driveId',
                'supportsAllDrives' => 'true',
            ], $folderId);
        } catch (RemoteFileNotFound $e) {
            throw RemoteAccessDenied::because(\sprintf('La carpeta %s no existe o no está compartida con la cuenta de servicio.', $folderId), $e);
        }

        if (self::FOLDER_MIME_TYPE !== ($item['mimeType'] ?? null)) {
            throw RemoteAccessDenied::because(\sprintf('El elemento %s de Drive no es una carpeta.', $folderId));
        }
        if (true === ($item['trashed'] ?? false)) {
            throw RemoteAccessDenied::because(\sprintf('La carpeta %s está en la papelera de Drive.', $folderId));
        }

        $name = $item['name'] ?? null;
        $driveId = $item['driveId'] ?? null;
        try {
            return new RemoteFolder(
                $folderId,
                \is_string($name) && '' !== trim($name) ? trim($name) : $folderId->value,
                \is_string($driveId) ? new RemoteId($driveId) : null,
            );
        } catch (InvalidRemoteReference $e) {
            throw RemoteSourceUnavailable::because('La API de Drive devolvió una carpeta con datos no válidos.', $e);
        }
    }

    /**
     * Recorrido en anchura con un registro de carpetas visitadas: una
     * carpeta con varios padres se lista una sola vez.
     */
    public function listFilesRecursively(SourceConnection $connection, RemoteId $folderId): iterable
    {
        // Comprobar la raíz es imprescindible: si se borró o dejó de estar
        // compartida, files.list devuelve una lista vacía en lugar de un
        // error, y eso borraría todos los documentos importados.
        $root = $this->describeFolder($connection, $folderId);

        $pending = [$root->id->value];
        $visited = [$root->id->value => true];
        while (null !== ($parent = array_shift($pending))) {
            $pageToken = null;
            do {
                $page = $this->client->getJson($connection, 'files', $this->listQuery($parent, $root, $pageToken));
                if (true === ($page['incompleteSearch'] ?? false)) {
                    throw RemoteSourceUnavailable::because(\sprintf('Drive no pudo listar por completo la carpeta %s.', $parent));
                }

                $items = $page['files'] ?? [];
                if (!\is_array($items)) {
                    throw RemoteSourceUnavailable::because('La API de Drive devolvió un listado con un formato inesperado.');
                }
                foreach ($items as $item) {
                    if (!\is_array($item)) {
                        throw RemoteSourceUnavailable::because('La API de Drive devolvió un listado con un formato inesperado.');
                    }
                    if (self::FOLDER_MIME_TYPE === ($item['mimeType'] ?? null)) {
                        $id = self::requiredString($item, 'id');
                        if (!isset($visited[$id])) {
                            $visited[$id] = true;
                            $pending[] = $id;
                        }

                        continue;
                    }

                    yield self::toRemoteFile($item);
                }

                $next = $page['nextPageToken'] ?? null;
                $pageToken = \is_string($next) && '' !== $next ? $next : null;
            } while (null !== $pageToken);
        }
    }

    public function download(SourceConnection $connection, RemoteFile $file, string $targetPath, int $maxBytes): void
    {
        if ($file->isShortcut) {
            throw new \LogicException(\sprintf('El acceso directo %s no se descarga (D21).', $file->id));
        }

        $path = 'files/'.rawurlencode($file->id->value);
        if (null !== $file->exportFormat) {
            $this->client->download($connection, $path.'/export', [
                'mimeType' => $file->exportFormat->mimeType(),
            ], $file->id, true, $targetPath, min($maxBytes, self::EXPORT_MAX_BYTES));

            return;
        }

        $this->client->download($connection, $path, [
            'alt' => 'media',
            'supportsAllDrives' => 'true',
        ], $file->id, false, $targetPath, $maxBytes);
    }

    /**
     * @return array<string, string|int>
     */
    private function listQuery(string $parent, RemoteFolder $root, ?string $pageToken): array
    {
        $query = [
            'q' => \sprintf("'%s' in parents and trashed = false", addcslashes($parent, "\\'")),
            'pageSize' => self::PAGE_SIZE,
            'fields' => 'nextPageToken,incompleteSearch,files('.self::FILE_FIELDS.')',
            'supportsAllDrives' => 'true',
            'includeItemsFromAllDrives' => 'true',
        ];
        // En una unidad compartida se busca solo dentro de ella.
        if (null !== $root->driveId) {
            $query['corpora'] = 'drive';
            $query['driveId'] = $root->driveId->value;
        }
        if (null !== $pageToken) {
            $query['pageToken'] = $pageToken;
        }

        return $query;
    }

    /**
     * @param array<mixed> $item
     */
    private static function toRemoteFile(array $item): RemoteFile
    {
        $id = self::requiredString($item, 'id');
        $mimeType = self::requiredString($item, 'mimeType');
        $isShortcut = self::SHORTCUT_MIME_TYPE === $mimeType;
        $exportFormat = self::EXPORT_FORMATS[$mimeType] ?? null;
        $isNative = str_starts_with($mimeType, 'application/vnd.google-apps.');

        try {
            $modifiedAt = new \DateTimeImmutable(self::requiredString($item, 'modifiedTime'))->setTimezone(new \DateTimeZone('UTC'));
        } catch (\Exception $e) {
            throw RemoteSourceUnavailable::because(\sprintf('La fecha de modificación del archivo %s no es válida.', $id), $e);
        }

        try {
            return new RemoteFile(
                new RemoteId($id),
                self::fileName($item['name'] ?? null, $id),
                $mimeType,
                $isNative ? null : self::size($item['size'] ?? null, $id),
                self::fingerprint($item, $id),
                $modifiedAt,
                $exportFormat,
                $isShortcut,
            );
        } catch (InvalidRemoteReference $e) {
            throw RemoteSourceUnavailable::because(\sprintf('La API de Drive devolvió datos no válidos para el archivo %s.', $id), $e);
        }
    }

    private static function fileName(mixed $name, string $id): FileName
    {
        try {
            return new FileName(\is_string($name) ? $name : '');
        } catch (InvalidFileName) {
            // Drive admite nombres que FileName no (vacíos o solo con
            // caracteres de control): el id sirve para identificarlo.
            return new FileName($id);
        }
    }

    private static function size(mixed $size, string $id): ?int
    {
        if (null === $size) {
            return null;
        }
        // Drive devuelve el tamaño (int64) como cadena.
        if (\is_string($size) && 1 === preg_match('/^\d{1,18}$/D', $size)) {
            return (int) $size;
        }
        if (\is_int($size) && $size >= 0) {
            return $size;
        }

        throw RemoteSourceUnavailable::because(\sprintf('El tamaño del archivo %s no es válido.', $id));
    }

    /**
     * sha256 o md5 para los binarios; los formatos nativos no tienen
     * checksum y se usa el número de versión, que Drive incrementa con cada
     * cambio (D16).
     *
     * @param array<mixed> $item
     */
    private static function fingerprint(array $item, string $id): RemoteFingerprint
    {
        $sha256 = $item['sha256Checksum'] ?? null;
        if (\is_string($sha256) && 1 === preg_match('/^[0-9a-fA-F]{64}$/D', $sha256)) {
            return RemoteFingerprint::sha256($sha256);
        }
        $md5 = $item['md5Checksum'] ?? null;
        if (\is_string($md5) && 1 === preg_match('/^[0-9a-fA-F]{32}$/D', $md5)) {
            return RemoteFingerprint::md5($md5);
        }
        $version = $item['version'] ?? null;
        if (\is_string($version) && '' !== $version || \is_int($version)) {
            return RemoteFingerprint::revision((string) $version);
        }

        throw RemoteSourceUnavailable::because(\sprintf('La API de Drive no devolvió checksum ni versión del archivo %s.', $id));
    }

    /**
     * @param array<mixed> $item
     */
    private static function requiredString(array $item, string $field): string
    {
        $value = $item[$field] ?? null;
        if (!\is_string($value) || '' === $value) {
            throw RemoteSourceUnavailable::because(\sprintf('La API de Drive devolvió un elemento sin "%s".', $field));
        }

        return $value;
    }
}
