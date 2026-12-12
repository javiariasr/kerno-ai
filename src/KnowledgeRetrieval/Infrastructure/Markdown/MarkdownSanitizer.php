<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Infrastructure\Markdown;

use App\KnowledgeRetrieval\Application\Chat\AnswerRenderer;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Extension\Table\TableExtension;
use League\CommonMark\MarkdownConverter;

/**
 * Markdown del modelo a HTML seguro (D34). El modelo puede repetir lo que un
 * documento malicioso le pida, así que su salida se trata como texto ajeno:
 * el HTML se muestra escapado y no se genera ningún enlace ni imagen, tampoco
 * a direcciones internas. Listas, tablas, énfasis y código sí. Las citas
 * válidas se convierten en insignias que abren la fuente en la propia página.
 */
final readonly class MarkdownSanitizer implements AnswerRenderer
{
    public function toHtml(string $markdown, array $citations = []): string
    {
        return trim(self::converter($citations)->convert(mb_scrub($markdown, 'UTF-8'))->getContent());
    }

    /**
     * @param list<int> $citations
     */
    private static function converter(array $citations): MarkdownConverter
    {
        $environment = new Environment([
            'html_input' => 'escape',
            'allow_unsafe_links' => false,
            // Un documento hostil podría pedir miles de niveles para agotar la memoria.
            'max_nesting_level' => 20,
            'max_delimiters_per_line' => 200,
        ]);
        $environment->addExtension(new CommonMarkCoreExtension());
        $environment->addExtension(new TableExtension());
        $environment->addRenderer(Link::class, new TextOnlyLinkRenderer(), 100);
        $environment->addRenderer(Image::class, new TextOnlyLinkRenderer(), 100);

        $environment->addInlineParser(new CitationReferenceParser($citations), 1000);
        $environment->addRenderer(CitationReference::class, new CitationReferenceRenderer());

        return new MarkdownConverter($environment);
    }
}
