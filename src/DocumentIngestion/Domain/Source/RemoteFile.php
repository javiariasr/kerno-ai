<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Source;

use App\DocumentIngestion\Domain\Document\DocumentFormat;
use App\DocumentIngestion\Domain\Document\FileName;
use App\DocumentIngestion\Domain\Source\Exception\InvalidRemoteReference;

/**
 * Metadatos de un archivo remoto obtenidos al listar una carpeta, antes de
 * descargarlo.
 *
 * - sizeBytes es null en los formatos nativos del proveedor (Google Docs,
 *   Sheets, Slides): no tienen tamaño hasta exportarlos.
 * - exportFormat es el formato al que el adaptador exporta un archivo
 *   nativo; null en los archivos binarios.
 * - isShortcut marca los accesos directos, que nunca se importan (D21): el
 *   archivo al que apuntan puede estar fuera de la carpeta vinculada.
 *
 * El tipo MIME es el que declara el proveedor y solo sirve para descartar
 * archivos sin descargarlos: el formato real se detecta sobre el contenido.
 */
final readonly class RemoteFile
{
    public const int MAX_MIME_TYPE_LENGTH = 255;

    public string $mimeType;

    public function __construct(
        public RemoteId $id,
        public FileName $name,
        string $mimeType,
        public ?int $sizeBytes,
        public RemoteFingerprint $fingerprint,
        public \DateTimeImmutable $modifiedAt,
        public ?DocumentFormat $exportFormat = null,
        public bool $isShortcut = false,
    ) {
        $normalized = strtolower(trim($mimeType));
        if ('' === $normalized || \strlen($normalized) > self::MAX_MIME_TYPE_LENGTH || 1 === preg_match('/[^\x21-\x7E]/', $normalized)) {
            throw InvalidRemoteReference::invalidMimeType($mimeType);
        }
        if (null !== $sizeBytes && $sizeBytes < 0) {
            throw InvalidRemoteReference::invalidSize($sizeBytes);
        }
        if (null !== $exportFormat && $isShortcut) {
            throw InvalidRemoteReference::shortcutCannotBeExported($id);
        }

        $this->mimeType = $normalized;
    }

    public function isExport(): bool
    {
        return null !== $this->exportFormat;
    }

    /**
     * Formato que tendrá el archivo descargado según los metadatos, o null
     * si no es un formato admitido (D11).
     */
    public function expectedFormat(): ?DocumentFormat
    {
        return $this->exportFormat ?? DocumentFormat::tryFromMimeType($this->mimeType);
    }
}
