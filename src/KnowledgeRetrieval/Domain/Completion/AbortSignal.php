<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Domain\Completion;

/**
 * Petición de parar una generación en curso, por ejemplo porque el usuario
 * cerró la página. Quien consume el texto la activa; quien lo genera la
 * consulta entre trozo y trozo.
 */
final class AbortSignal
{
    private bool $aborted = false;

    public function abort(): void
    {
        $this->aborted = true;
    }

    public function isAborted(): bool
    {
        return $this->aborted;
    }
}
