<?php

declare(strict_types=1);

namespace App\Tests\Support\DocumentIngestion;

use App\DocumentIngestion\Domain\Document\DocumentFormat;
use App\DocumentIngestion\Domain\Extraction\ExtractedDocument;
use App\DocumentIngestion\Infrastructure\Docling\DoclingDocumentMapper;

/**
 * Respuestas reales de docling-serve grabadas en tests/Fixtures/Docling
 * (record.sh).
 */
final class DoclingFixture
{
    public const string DIRECTORY = __DIR__.'/../../Fixtures/Docling';

    public const array FORMATS = [
        'pdf-texto' => DocumentFormat::Pdf,
        'pdf-escaneado' => DocumentFormat::Pdf,
        'docx' => DocumentFormat::Docx,
        'xlsx' => DocumentFormat::Xlsx,
        'pptx' => DocumentFormat::Pptx,
    ];

    /**
     * Cuerpo grabado de una de las respuestas: submit, status o result.
     */
    public static function response(string $name, string $step): string
    {
        $contents = file_get_contents(self::DIRECTORY.'/'.$name.'.'.$step.'.json');
        \assert(\is_string($contents));

        return $contents;
    }

    /**
     * @return array<mixed>
     */
    public static function jsonContent(string $name): array
    {
        $result = json_decode(self::response($name, 'result'), true, flags: \JSON_THROW_ON_ERROR);
        \assert(\is_array($result) && \is_array($result['document']) && \is_array($result['document']['json_content']));

        return $result['document']['json_content'];
    }

    public static function extracted(string $name): ExtractedDocument
    {
        return (new DoclingDocumentMapper())->map(self::jsonContent($name), self::FORMATS[$name]);
    }
}
