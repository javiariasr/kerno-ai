<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Infrastructure\Markdown;

use League\CommonMark\Parser\Inline\InlineParserInterface;
use League\CommonMark\Parser\Inline\InlineParserMatch;
use League\CommonMark\Parser\InlineParserContext;

/**
 * Reconoce las citas [n] de la respuesta. Se registra antes que los enlaces
 * de Markdown, para que «[1]: https://…» no pueda convertir una cita en otra
 * cosa. Dentro del código no se aplica.
 */
final readonly class CitationReferenceParser implements InlineParserInterface
{
    /**
     * @param list<int> $numbers
     */
    public function __construct(
        private array $numbers,
    ) {
    }

    public function getMatchDefinition(): InlineParserMatch
    {
        return InlineParserMatch::regex('\[\d{1,3}\]');
    }

    public function parse(InlineParserContext $inlineContext): bool
    {
        $number = (int) trim($inlineContext->getFullMatch(), '[]');
        if (!\in_array($number, $this->numbers, true)) {
            return false;
        }

        $inlineContext->getCursor()->advanceBy($inlineContext->getFullMatchLength());
        $inlineContext->getContainer()->appendChild(new CitationReference($number));

        return true;
    }
}
