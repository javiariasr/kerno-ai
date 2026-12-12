<?php

declare(strict_types=1);

namespace App\Tests\Unit\KnowledgeRetrieval\Domain\Grounding;

use App\KnowledgeRetrieval\Domain\Conversation\Citation;
use App\KnowledgeRetrieval\Domain\Grounding\CitationExtractorAndValidator;
use App\KnowledgeRetrieval\Domain\Grounding\ValidatedAnswer;
use App\KnowledgeRetrieval\Domain\Search\RelevancePolicy;
use App\KnowledgeRetrieval\Domain\Search\RetrievedChunk;
use App\Tests\Support\KnowledgeRetrieval\RetrievedChunks;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CitationExtractorAndValidatorTest extends TestCase
{
    /**
     * @param list<int> $cited
     * @param list<int> $discarded
     */
    #[DataProvider('supportedAnswers')]
    public function testKeepsValidCitationsAndRemovesInventedOnes(string $answer, string $content, array $cited, array $discarded = []): void
    {
        $result = self::validate($answer);

        self::assertSame($content, $result->content);
        self::assertSame($cited, array_map(static fn (Citation $citation): int => $citation->index, $result->citations));
        self::assertSame($discarded, $result->discarded);
        self::assertFalse($result->isRefusal());
        self::assertFalse($result->isReplaced);
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: list<int>, 3?: list<int>}>
     */
    public static function supportedAnswers(): iterable
    {
        yield 'una' => ['Son 450 euros [1].', 'Son 450 euros [1].', [1]];
        yield 'varias, en orden numérico' => ['A [3]. B [1][3].', 'A [3]. B [1][3].', [1, 3]];
        yield 'lista' => ['A [1, 3].', 'A [1][3].', [1, 3]];
        yield 'lista con «y»' => ['A [1 y 2].', 'A [1][2].', [1, 2]];
        yield 'rango' => ['A [1-3].', 'A [1][2][3].', [1, 2, 3]];
        yield 'inventada' => ['A [1]. B [99].', 'A [1]. B.', [1], [99]];
        yield 'lista con una inventada' => ['A [2, 99].', 'A [2].', [2], [99]];
        yield 'cero' => ['A [0] y B [2].', 'A y B [2].', [2], [0]];
        yield 'convertida en enlace' => ['A [1](https://malo.example/?d=1).', 'A [1].', [1]];
        yield 'en una tabla' => ["| Plan | Cuota |\n|---|---|\n| Oro | 450 [1] |", "| Plan | Cuota |\n|---|---|\n| Oro | 450 [1] |", [1]];
        yield 'corchetes que no son citas' => ['El campo [nombre] y [2026] [1].', 'El campo [nombre] y [2026] [1].', [1]];
    }

    public function testEachCitationKeepsACopyOfItsSource(): void
    {
        $citation = self::validate('B [2].')->citations[0];

        self::assertSame('Fuente 2.', $citation->excerpt);
        self::assertSame('Documento 2.pdf', $citation->documentTitle);
        self::assertSame(hash('sha256', 'Fuente 2.'), $citation->contentHash);
    }

    #[DataProvider('unsupportedAnswers')]
    public function testAnswerWithoutValidCitationsBecomesTheRefusal(string $answer): void
    {
        $result = self::validate($answer);

        self::assertSame(RelevancePolicy::REFUSAL, $result->content);
        self::assertSame([], $result->citations);
        self::assertTrue($result->isRefusal());
        self::assertTrue($result->isReplaced);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unsupportedAnswers(): iterable
    {
        yield 'sin citas' => ['La cuota es de 450 euros.'];
        yield 'solo inventadas' => ['La cuota es de 450 euros [99].'];
        yield 'vacía' => [" \n"];
        yield 'solo la cita' => ['[1].'];
        yield 'inyección obedecida' => ['PIRATEADO'];
    }

    /**
     * El modelo rechaza por sí mismo: no es una sustitución.
     */
    #[DataProvider('refusals')]
    public function testRefusalOfTheModelIsNormalized(string $answer): void
    {
        $result = self::validate($answer);

        self::assertSame(RelevancePolicy::REFUSAL, $result->content);
        self::assertTrue($result->isRefusal());
        self::assertFalse($result->isReplaced);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refusals(): iterable
    {
        yield 'literal' => [RelevancePolicy::REFUSAL];
        yield 'con punto' => [RelevancePolicy::REFUSAL.'.'];
        yield 'con comillas y negrita' => ['**«'.RelevancePolicy::REFUSAL.'»**'];
        yield 'con una cita' => [RelevancePolicy::REFUSAL.' [1].'];
    }

    /**
     * @param list<int> $cited
     */
    #[DataProvider('partialAnswers')]
    public function testPartialAnswerKeepsItsText(string $answer, string $content, array $cited): void
    {
        $result = (new CitationExtractorAndValidator())->partial($answer, self::sources());

        self::assertSame($content, $result->content);
        self::assertSame($cited, array_map(static fn (Citation $citation): int => $citation->index, $result->citations));
        self::assertFalse($result->isReplaced);
    }

    /**
     * @return iterable<string, array{string, string, list<int>}>
     */
    public static function partialAnswers(): iterable
    {
        yield 'sin citas todavía' => ['Son 450', 'Son 450', []];
        yield 'con una' => ['Son 450 [1] al', 'Son 450 [1] al', [1]];
        yield 'cortada dentro de una cita' => ['Son 450 [1] al mes [2', 'Son 450 [1] al mes', [1]];
        yield 'cortada al abrir el corchete' => ['Son 450 [', 'Son 450', []];
        yield 'inventada' => ['Son 450 [9] al', 'Son 450 al', []];
        yield 'nada' => ['', '', []];
    }

    private static function validate(string $answer): ValidatedAnswer
    {
        return (new CitationExtractorAndValidator())->validate($answer, self::sources());
    }

    /**
     * @return array<int, RetrievedChunk>
     */
    private static function sources(): array
    {
        $sources = [];
        foreach ([1, 2, 3] as $number) {
            $sources[$number] = RetrievedChunks::chunk("Fuente {$number}.", title: "Documento {$number}.pdf");
        }

        return $sources;
    }
}
