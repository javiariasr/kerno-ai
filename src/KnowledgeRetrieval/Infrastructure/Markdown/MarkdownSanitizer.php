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
 * a direcciones internas. Listas, tablas, énfasis y código sí.
 */
final readonly class MarkdownSanitizer implements AnswerRenderer
{
    private MarkdownConverter $converter;

    public function __construct()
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

        $this->converter = new MarkdownConverter($environment);
    }

    public function toHtml(string $markdown): string
    {
        return trim($this->converter->convert(mb_scrub($markdown, 'UTF-8'))->getContent());
    }
}
