<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Application\Query\Source;

final readonly class TrackedFilePage
{
    /**
     * @param list<TrackedFileView> $items
     */
    public function __construct(
        public array $items,
        public int $total,
        public int $page,
        public int $perPage,
    ) {
    }

    public static function empty(int $page, int $perPage): self
    {
        return new self([], 0, $page, $perPage);
    }

    public function pageCount(): int
    {
        return max(1, (int) ceil($this->total / $this->perPage));
    }
}
