<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Infrastructure\Chunking;

use App\DocumentIngestion\Domain\Chunking\TokenCounter;

/**
 * Estimación sin tokenizador. Medido con nomic-embed-text sobre los
 * documentos de tests/Fixtures/Docling: unos 3,1 caracteres por token en
 * texto en español y 2,5 en tablas con códigos y cifras. Con 3 por token, un
 * fragmento de 800 tokens estimados no pasa de unos 960 reales, lejos del
 * contexto del modelo (2048).
 *
 * Redondear hacia arriba cada texto hace que la estimación de un texto
 * nunca sea mayor que la suma de las de sus partes, como pide TokenCounter.
 */
final readonly class ApproximateTokenCounter implements TokenCounter
{
    private const float CHARACTERS_PER_TOKEN = 3.0;

    public function count(string $text): int
    {
        return (int) ceil(mb_strlen($text) / self::CHARACTERS_PER_TOKEN);
    }
}
