<?php

declare(strict_types=1);

namespace App\Tests\External\DocumentIngestion;

use App\DocumentIngestion\Domain\Document\DocumentFormat;
use App\DocumentIngestion\Domain\Document\DocumentId;
use App\DocumentIngestion\Domain\Document\FileName;
use App\DocumentIngestion\Domain\Document\OwningDepartmentId;
use App\DocumentIngestion\Domain\Embedding\Exception\EmbeddingFailed;
use App\DocumentIngestion\Domain\Extraction\DocumentElement;
use App\DocumentIngestion\Domain\Extraction\ElementType;
use App\DocumentIngestion\Domain\Extraction\ExtractedDocument;
use App\DocumentIngestion\Domain\Storage\StorageKey;
use App\DocumentIngestion\Infrastructure\Docling\DoclingDocumentMapper;
use App\DocumentIngestion\Infrastructure\Docling\DoclingHttpExtractor;
use App\DocumentIngestion\Infrastructure\Ollama\OllamaEmbeddingGenerator;
use App\Shared\Infrastructure\Health\DoclingHealthCheck;
use App\Tests\Support\DocumentIngestion\DoclingFixture;
use App\Tests\Support\DocumentIngestion\InMemoryDocumentStorage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\HttpClient\HttpClient;

/**
 * Contra los contenedores reales de docling-serve y Ollama. Excluido por
 * defecto (phpunit.dist.xml); se ejecuta con:
 *
 *     docker compose exec app bin/phpunit --group external
 */
#[Group('external')]
final class RealAiEnginesTest extends TestCase
{
    private const string SOURCES = DoclingFixture::DIRECTORY.'/source';

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function documents(): iterable
    {
        yield 'pdf con texto' => ['pdf-texto', 'propuesta-texto.pdf'];
        yield 'pdf escaneado' => ['pdf-escaneado', 'procedimiento-escaneado.pdf'];
        yield 'docx' => ['docx', 'procedimiento.docx'];
        yield 'xlsx' => ['xlsx', 'tarifas.xlsx'];
        yield 'pptx' => ['pptx', 'presentacion.pptx'];
    }

    #[DataProvider('documents')]
    public function testDoclingExtractsWhatTheRecordedFixtureContains(string $fixture, string $source): void
    {
        $format = DoclingFixture::FORMATS[$fixture];
        $key = StorageKey::forOriginal(
            new OwningDepartmentId('0193a5b0-0000-7000-8000-000000000001'),
            new DocumentId('0193a5b0-0000-7000-8000-0000000000d1'),
            $format,
        );
        $storage = new InMemoryDocumentStorage();
        $storage->store($key, self::SOURCES.'/'.$source);

        $extractor = new DoclingHttpExtractor(
            HttpClient::createForBaseUri(self::env('DOCLING_BASE_URL'), ['timeout' => (float) self::env('DOCLING_REQUEST_TIMEOUT')]),
            $storage,
            new DoclingDocumentMapper(),
            new NativeClock(),
            (int) self::env('DOCLING_CONVERSION_TIMEOUT'),
        );

        $document = $extractor->extract($key, $format, new FileName($source));
        $expected = DoclingFixture::extracted($fixture);

        self::assertTrue($document->hasContent());
        self::assertSame($expected->pageCount, $document->pageCount);
        self::assertSame(self::headings($expected), self::headings($document));
        self::assertSame(self::countByType($expected), self::countByType($document));
    }

    public function testOllamaEmbedsDocumentsWithTheConfiguredModel(): void
    {
        $generator = $this->ollama();

        $embeddings = $generator->embedDocuments([
            'El contrato de mantenimiento tiene una duración de doce meses.',
            'Tarifa T2 para pymes con un 5 % de descuento.',
        ]);

        self::assertCount(2, $embeddings);
        self::assertCount((int) self::env('EMBEDDING_DIMENSIONS'), $embeddings[0]->values);
        self::assertNotEquals($embeddings[0]->values, $embeddings[1]->values);
    }

    public function testOllamaRejectsATextLongerThanTheContext(): void
    {
        $this->expectException(EmbeddingFailed::class);

        $this->ollama()->embedDocuments([str_repeat('mantenimiento preventivo de equipos ', 2000)]);
    }

    public function testDoclingHealthCheckIsUp(): void
    {
        $result = (new DoclingHealthCheck(HttpClient::create(), self::env('DOCLING_BASE_URL')))->check();

        self::assertTrue($result->healthy, (string) $result->error);
    }

    private function ollama(): OllamaEmbeddingGenerator
    {
        $timeout = (int) self::env('OLLAMA_EMBEDDING_TIMEOUT');

        return new OllamaEmbeddingGenerator(
            HttpClient::createForBaseUri(self::env('OLLAMA_BASE_URL'), ['timeout' => (float) $timeout]),
            self::env('OLLAMA_EMBEDDING_MODEL'),
            (int) self::env('EMBEDDING_DIMENSIONS'),
            (int) self::env('EMBEDDING_BATCH_SIZE'),
            $timeout,
        );
    }

    private static function env(string $name): string
    {
        $value = $_SERVER[$name] ?? $_ENV[$name] ?? getenv($name);
        self::assertIsString($value, \sprintf('Falta la variable de entorno %s.', $name));

        return $value;
    }

    /**
     * @return list<string>
     */
    private static function headings(ExtractedDocument $document): array
    {
        return array_values(array_map(
            static fn (DocumentElement $element): string => $element->headingLevel.' '.$element->text,
            array_filter($document->elements, static fn (DocumentElement $element): bool => ElementType::Heading === $element->type),
        ));
    }

    /**
     * @return array<string, int>
     */
    private static function countByType(ExtractedDocument $document): array
    {
        $counts = [];
        foreach ($document->elements as $element) {
            $counts[$element->type->value] = ($counts[$element->type->value] ?? 0) + 1;
        }
        ksort($counts);

        return $counts;
    }
}
