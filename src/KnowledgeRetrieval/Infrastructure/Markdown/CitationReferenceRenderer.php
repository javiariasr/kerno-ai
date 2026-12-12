<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Infrastructure\Markdown;

use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;
use League\CommonMark\Util\HtmlElement;

/**
 * Insignia que lleva a la tarjeta de la fuente (citations_controller.js). El
 * único dato variable es un número.
 */
final readonly class CitationReferenceRenderer implements NodeRendererInterface
{
    public function render(Node $node, ChildNodeRendererInterface $childRenderer): HtmlElement
    {
        if (!$node instanceof CitationReference) {
            throw new \InvalidArgumentException(\sprintf('Nodo no admitido: %s.', $node::class));
        }

        return new HtmlElement('button', [
            'type' => 'button',
            'class' => 'citation',
            'data-action' => 'citations#show',
            'data-citations-number-param' => (string) $node->number,
            'aria-label' => \sprintf('Ver la fuente %d', $node->number),
        ], \sprintf('[%d]', $node->number));
    }
}
