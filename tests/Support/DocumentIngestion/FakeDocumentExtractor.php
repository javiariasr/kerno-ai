<?php

declare(strict_types=1);

namespace App\Tests\Support\DocumentIngestion;

use App\DocumentIngestion\Domain\Document\DocumentFormat;
use App\DocumentIngestion\Domain\Document\FileName;
use App\DocumentIngestion\Domain\Extraction\DocumentElement;
use App\DocumentIngestion\Domain\Extraction\DocumentExtractor;
use App\DocumentIngestion\Domain\Extraction\ExtractedDocument;
use App\DocumentIngestion\Domain\Storage\StorageKey;

/**
 * Extractor determinista para los tests de Application: devuelve el
 * documento programado (por defecto, dos secciones) o lanza la excepción
 * programada, y cuenta las llamadas.
 */
final class FakeDocumentExtractor implements DocumentExtractor
{
    public int $calls = 0;

    private ?ExtractedDocument $result = null;

    /** @var list<\Throwable> */
    private array $failures = [];

    public function returns(ExtractedDocument $document): void
    {
        $this->result = $document;
    }

    /**
     * Las próximas llamadas lanzan estas excepciones, una por llamada.
     */
    public function failWith(\Throwable ...$failures): void
    {
        $this->failures = array_values($failures);
    }

    public function extract(StorageKey $original, DocumentFormat $format, FileName $fileName): ExtractedDocument
    {
        ++$this->calls;
        $failure = array_shift($this->failures);
        if (null !== $failure) {
            throw $failure;
        }

        return $this->result ?? self::twoSections();
    }

    public static function twoSections(): ExtractedDocument
    {
        return new ExtractedDocument([
            DocumentElement::heading('Condiciones', 1, 1),
            DocumentElement::paragraph('El contrato dura doce meses y se renueva de forma automática.', 1),
            DocumentElement::heading('Tarifas', 1, 2),
            DocumentElement::paragraph('La revisión anual de un split mural cuesta 85 euros.', 2),
        ], 2);
    }
}
