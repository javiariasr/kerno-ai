<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Chunking;

/**
 * Estimación del número de tokens de un texto para el modelo de embeddings.
 * El chunker suma los tokens de las partes para decidir los cortes, así que
 * la implementación no debe dar menos para un texto que para la suma de sus
 * líneas por separado.
 */
interface TokenCounter
{
    public function count(string $text): int;
}
