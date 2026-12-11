<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Embedding;

use App\DocumentIngestion\Domain\Embedding\Exception\InvalidEmbedding;

/**
 * Vector de un fragmento. Se comprueba la dimensión esperada (la de la
 * columna vector(N)) y que todos los valores sean finitos. El vector de
 * ceros también se rechaza: su distancia coseno no está definida.
 */
final readonly class Embedding
{
    /** @var non-empty-list<float> */
    public array $values;

    /**
     * @param list<float|int> $values
     */
    public function __construct(array $values, int $expectedDimensions)
    {
        if (\count($values) !== $expectedDimensions) {
            throw InvalidEmbedding::wrongDimensions(\count($values), $expectedDimensions);
        }

        $floats = [];
        $isZero = true;
        foreach ($values as $position => $value) {
            $value = (float) $value;
            if (!is_finite($value)) {
                throw InvalidEmbedding::notFinite($position);
            }
            $isZero = $isZero && 0.0 === $value;
            $floats[] = $value;
        }

        if ([] === $floats || $isZero) {
            throw InvalidEmbedding::zeroVector();
        }

        $this->values = $floats;
    }

    public function dimensions(): int
    {
        return \count($this->values);
    }
}
