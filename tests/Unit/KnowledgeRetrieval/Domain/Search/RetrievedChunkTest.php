<?php

declare(strict_types=1);

namespace App\Tests\Unit\KnowledgeRetrieval\Domain\Search;

use App\Tests\Support\KnowledgeRetrieval\RetrievedChunks;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RetrievedChunkTest extends TestCase
{
    #[DataProvider('locations')]
    public function testLocationLabel(string $format, ?int $page, ?string $section, ?string $expected): void
    {
        self::assertSame($expected, RetrievedChunks::chunk(format: $format, page: $page, section: $section)->locationLabel());
    }

    /**
     * @return iterable<string, array{string, ?int, ?string, ?string}>
     */
    public static function locations(): iterable
    {
        yield 'página' => ['pdf', 4, 'Tarifas', 'Página 4'];
        yield 'diapositiva' => ['pptx', 3, 'Motor', 'Diapositiva 3'];
        yield 'hoja, aunque tenga página' => ['xlsx', 1, 'Tarifas › Mantenimiento', 'Hoja Tarifas'];
        yield 'hoja sin nombre' => ['xlsx', 1, null, 'Página 1'];
        yield 'sección en DOCX' => ['docx', null, 'Condiciones › Garantía', 'Condiciones › Garantía'];
        yield 'desconocida' => ['docx', null, null, null];
    }
}
