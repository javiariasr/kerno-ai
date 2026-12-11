<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Application\Query;

final readonly class DocumentPage
{
    /**
     * @param list<DocumentView> $items
     */
    public function __construct(
        public array $items,
        public int $total,
        public int $page,
        public int $perPage,
    ) {
    }

    public static function empty(DocumentListCriteria $criteria): self
    {
        return new self([], 0, $criteria->page, $criteria->perPage);
    }

    public function pageCount(): int
    {
        return max(1, (int) ceil($this->total / $this->perPage));
    }

    /**
     * La interfaz sigue consultando el estado mientras haya alguno en curso.
     */
    public function hasInProgress(): bool
    {
        foreach ($this->items as $item) {
            if ($item->isInProgress()) {
                return true;
            }
        }

        return false;
    }
}
