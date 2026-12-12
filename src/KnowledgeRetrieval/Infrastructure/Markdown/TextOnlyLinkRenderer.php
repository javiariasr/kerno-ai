<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Infrastructure\Markdown;

use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;

/**
 * Muestra el texto de enlaces e imágenes, sin su destino. Una imagen externa
 * se pediría al abrir la respuesta, y con ella viajarían los datos que una
 * inyección hubiera puesto en la URL; un enlace haría lo mismo con un clic.
 */
final readonly class TextOnlyLinkRenderer implements NodeRendererInterface
{
    public function render(Node $node, ChildNodeRendererInterface $childRenderer): string
    {
        if (!$node instanceof Link && !$node instanceof Image) {
            throw new \InvalidArgumentException(\sprintf('Nodo no admitido: %s.', $node::class));
        }

        $text = $childRenderer->renderNodes($node->children());

        // «[1]: https://…» convierte la cita [1] en un enlace cuyo texto es
        // solo «1»: se le devuelven los corchetes.
        return 1 === preg_match('/^\d{1,3}$/D', $text) ? '['.$text.']' : $text;
    }
}
