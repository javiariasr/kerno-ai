<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Application\Chat;

interface AnswerRenderer
{
    /**
     * HTML seguro de una respuesta en Markdown. Se genera al mostrarla y no se
     * guarda: así, una mejora del saneador se aplica también a las antiguas.
     *
     * @param list<int> $citations números que se muestran como insignia; un
     *                             [n] que no esté aquí se queda en texto
     */
    public function toHtml(string $markdown, array $citations = []): string;
}
