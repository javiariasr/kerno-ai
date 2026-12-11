<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Extraction;

use App\DocumentIngestion\Domain\Extraction\Exception\InvalidDocumentElement;

/**
 * Celdas de una tabla por filas. Las primeras headerRowCount filas son la
 * cabecera: el chunker las repite en cada trozo cuando parte la tabla.
 */
final readonly class TableContent
{
    /**
     * @param list<list<string>> $rows
     */
    public function __construct(
        public array $rows,
        public int $headerRowCount,
    ) {
        if ([] === $rows) {
            throw InvalidDocumentElement::emptyTable();
        }
        if ($headerRowCount < 0 || $headerRowCount > \count($rows)) {
            throw InvalidDocumentElement::invalidHeaderRowCount($headerRowCount, \count($rows));
        }
    }

    /**
     * @return list<list<string>>
     */
    public function headerRows(): array
    {
        return \array_slice($this->rows, 0, $this->headerRowCount);
    }

    /**
     * @return list<list<string>>
     */
    public function bodyRows(): array
    {
        return \array_slice($this->rows, $this->headerRowCount);
    }

    public function columnCount(): int
    {
        return max([0, ...array_map(\count(...), $this->rows)]);
    }
}
