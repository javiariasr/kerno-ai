<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Domain\Search;

use App\KnowledgeRetrieval\Domain\Search\Exception\InvalidSearchQuery;

/**
 * Pregunta lista para buscar, con los departamentos autorizados de quien la
 * hace. Son obligatorios en el constructor: no se puede buscar sin decir en
 * qué departamentos. La lista vacía es válida y no devuelve nada.
 */
final readonly class SearchQuery
{
    public const int MAX_LENGTH = 2000;
    public const int DEFAULT_LIMIT = 6;
    public const int MAX_LIMIT = 20;

    public string $text;

    /** @var list<string> */
    public array $exactCodes;

    /** @var list<SourceDepartmentId> */
    public array $authorizedDepartments;

    /**
     * @param list<SourceDepartmentId> $authorizedDepartments
     */
    public function __construct(
        string $text,
        array $authorizedDepartments,
        public int $limit = self::DEFAULT_LIMIT,
    ) {
        if (!mb_check_encoding($text, 'UTF-8')) {
            throw InvalidSearchQuery::notUtf8();
        }

        // Primero los espacios y después el resto de caracteres de control,
        // para no pegar palabras.
        $normalized = preg_replace('/\s+/u', ' ', $text) ?? '';
        $normalized = trim(preg_replace('/\p{C}+/u', '', $normalized) ?? '');
        if ('' === $normalized) {
            throw InvalidSearchQuery::empty();
        }
        if (mb_strlen($normalized) > self::MAX_LENGTH) {
            throw InvalidSearchQuery::tooLong(mb_strlen($normalized), self::MAX_LENGTH);
        }
        if ($limit < 1 || $limit > self::MAX_LIMIT) {
            throw InvalidSearchQuery::limit($limit, self::MAX_LIMIT);
        }

        $this->text = $normalized;
        $this->exactCodes = ExactCodes::in($normalized);
        $this->authorizedDepartments = $authorizedDepartments;
    }

    public function hasAuthorizedDepartments(): bool
    {
        return [] !== $this->authorizedDepartments;
    }
}
