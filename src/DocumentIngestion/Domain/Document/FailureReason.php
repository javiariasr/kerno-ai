<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Document;

enum FailureReason: string
{
    /** El contenido no corresponde al formato declarado o Docling no lo admite. */
    case UnsupportedFormat = 'unsupported_format';
    /** Docling rechazó el archivo (dañado, cifrado…). */
    case ExtractionFailed = 'extraction_failed';
    /** La extracción no produjo ningún fragmento de texto. */
    case EmptyContent = 'empty_content';
    /** Ollama rechazó los textos o devolvió vectores no válidos. */
    case EmbeddingFailed = 'embedding_failed';
    /** Quien subió el documento ya no está activo o perdió el departamento (D8). */
    case UploaderNotAuthorized = 'uploader_not_authorized';
    /** La conversión superó DOCLING_CONVERSION_TIMEOUT en todos los intentos. */
    case Timeout = 'timeout';
    /** Docling u Ollama no respondieron en ninguno de los intentos. */
    case ServiceUnavailable = 'service_unavailable';
}
