<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Application\Query;

use App\DocumentIngestion\Domain\Document\DocumentStatus;

/**
 * Filtros del listado de documentos. Los valores no válidos se ignoran o se
 * ajustan en lugar de fallar, porque llegan de la URL. El filtro por
 * departamento solo puede estrechar los autorizados, nunca ampliarlos.
 */
final readonly class DocumentListCriteria
{
    public const int MAX_PER_PAGE = 100;

    public string $text;
    public ?DocumentStatus $status;
    public int $page;
    public int $perPage;

    public function __construct(
        string $text = '',
        public ?string $departmentId = null,
        ?string $status = null,
        int $page = 1,
        int $perPage = 25,
        /** Solo documentos sin cambios desde antes de esta fecha (procesamientos atascados). */
        public ?\DateTimeImmutable $updatedBefore = null,
    ) {
        $this->text = trim($text);
        $status = null === $status ? null : DocumentStatus::tryFrom($status);
        $this->status = DocumentStatus::Deleted === $status ? null : $status;
        // El tope evita que offset() se salga de un entero.
        $this->page = min(intdiv(\PHP_INT_MAX, self::MAX_PER_PAGE), max(1, $page));
        $this->perPage = min(self::MAX_PER_PAGE, max(1, $perPage));
    }

    public function offset(): int
    {
        return ($this->page - 1) * $this->perPage;
    }
}
