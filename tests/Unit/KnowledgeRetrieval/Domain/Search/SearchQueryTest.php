<?php

declare(strict_types=1);

namespace App\Tests\Unit\KnowledgeRetrieval\Domain\Search;

use App\KnowledgeRetrieval\Domain\Search\Exception\InvalidSearchQuery;
use App\KnowledgeRetrieval\Domain\Search\SearchQuery;
use App\KnowledgeRetrieval\Domain\Search\SourceDepartmentId;
use App\Tests\Support\KnowledgeRetrieval\RetrievedChunks;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SearchQueryTest extends TestCase
{
    public function testNormalizesTheTextAndExtractsItsCodes(): void
    {
        $query = new SearchQuery("  ¿Precio\tde\n AX-200B?\u{200B} ", [new SourceDepartmentId(RetrievedChunks::DEPARTMENT)]);

        self::assertSame('¿Precio de AX-200B?', $query->text);
        self::assertSame(['AX-200B'], $query->exactCodes);
        self::assertSame(6, $query->limit);
        self::assertTrue($query->hasAuthorizedDepartments());
    }

    public function testNoDepartmentsIsValidButNotSearchable(): void
    {
        self::assertFalse((new SearchQuery('hola', []))->hasAuthorizedDepartments());
    }

    #[DataProvider('invalidQueries')]
    public function testRejectsInvalidQueries(string $text, int $limit, string $message): void
    {
        $this->expectException(InvalidSearchQuery::class);
        $this->expectExceptionMessage($message);

        new SearchQuery($text, [], $limit);
    }

    /**
     * @return iterable<string, array{string, int, string}>
     */
    public static function invalidQueries(): iterable
    {
        yield 'vacía' => [" \n\u{200B}", 6, 'vacía'];
        yield 'no UTF-8' => ["\xC3\x28", 6, 'UTF-8'];
        yield 'demasiado larga' => [str_repeat('ñ', SearchQuery::MAX_LENGTH + 1), 6, '2001 caracteres'];
        yield 'límite 0' => ['hola', 0, 'límite'];
        yield 'límite alto' => ['hola', SearchQuery::MAX_LIMIT + 1, 'límite'];
    }

    public function testMaximumLengthCountsCharactersNotBytes(): void
    {
        self::assertSame(SearchQuery::MAX_LENGTH, mb_strlen((new SearchQuery(str_repeat('ñ', SearchQuery::MAX_LENGTH), []))->text));
    }
}
