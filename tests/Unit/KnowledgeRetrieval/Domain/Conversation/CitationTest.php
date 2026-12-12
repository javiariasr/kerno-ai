<?php

declare(strict_types=1);

namespace App\Tests\Unit\KnowledgeRetrieval\Domain\Conversation;

use App\KnowledgeRetrieval\Domain\Conversation\Citation;
use App\KnowledgeRetrieval\Domain\Conversation\Exception\InvalidCitation;
use App\KnowledgeRetrieval\Domain\Search\SourceDocumentId;
use App\Tests\Support\KnowledgeRetrieval\RetrievedChunks;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CitationTest extends TestCase
{
    public function testCopiesTheChunkItComesFrom(): void
    {
        $chunk = RetrievedChunks::chunk();
        $citation = Citation::fromChunk(1, $chunk);

        self::assertSame(1, $citation->index);
        self::assertSame(RetrievedChunks::DOCUMENT, $citation->documentId->value);
        self::assertSame('Tarifa 2026.pdf', $citation->documentTitle);
        self::assertSame('google_drive', $citation->sourceType);
        self::assertSame('drive-file-1', $citation->externalId);
        self::assertSame('Página 4', $citation->locationLabel);
        self::assertSame($chunk->content, $citation->excerpt);
        self::assertSame($chunk->contentHash, $citation->contentHash);
        self::assertSame(2, $citation->documentGeneration);
    }

    public function testCannotBeModified(): void
    {
        $class = new \ReflectionClass(Citation::class);
        self::assertTrue($class->isReadOnly());
        self::assertTrue($class->isFinal());

        $property = new \ReflectionProperty(Citation::class, 'excerpt');
        $this->expectException(\Error::class);
        $property->setValue(Citation::fromChunk(1, RetrievedChunks::chunk()), 'Otro texto.');
    }

    public function testLongExcerptIsCutButTheHashIsOfTheWholeChunk(): void
    {
        $content = str_repeat('ñ', Citation::EXCERPT_MAX_LENGTH + 500);
        $citation = Citation::fromChunk(1, RetrievedChunks::chunk($content));

        self::assertSame(Citation::EXCERPT_MAX_LENGTH, mb_strlen($citation->excerpt));
        self::assertStringEndsWith('ñ…', $citation->excerpt);
        self::assertSame(hash('sha256', $content), $citation->contentHash);
    }

    #[DataProvider('invalidCitations')]
    public function testRejectsIncompleteCitations(int $index, string $title, string $source, string $excerpt, string $hash, int $generation): void
    {
        $this->expectException(InvalidCitation::class);

        new Citation($index, new SourceDocumentId(RetrievedChunks::DOCUMENT), $title, $source, null, null, $excerpt, $hash, $generation);
    }

    /**
     * @return iterable<string, array{int, string, string, string, string, int}>
     */
    public static function invalidCitations(): iterable
    {
        $hash = hash('sha256', 'texto');

        yield 'índice 0' => [0, 'a.pdf', 'upload', 'texto', $hash, 1];
        yield 'sin título' => [1, ' ', 'upload', 'texto', $hash, 1];
        yield 'sin origen' => [1, 'a.pdf', '', 'texto', $hash, 1];
        yield 'sin extracto' => [1, 'a.pdf', 'upload', "\n", $hash, 1];
        yield 'hash corto' => [1, 'a.pdf', 'upload', 'texto', 'abc', 1];
        yield 'hash con salto de línea' => [1, 'a.pdf', 'upload', 'texto', $hash."\n", 1];
        yield 'generación 0' => [1, 'a.pdf', 'upload', 'texto', $hash, 0];
    }
}
