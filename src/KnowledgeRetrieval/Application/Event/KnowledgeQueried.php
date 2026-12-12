<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Application\Event;

use App\IdentityAccess\Application\Security\SecurityContext;
use App\Shared\Application\Bus\Event;

/**
 * Un usuario ha consultado la documentación. Se publica antes de entregarle
 * las fuentes: si no se puede auditar, no las recibe.
 *
 * question es el texto literal y puede contener datos personales: quien lo
 * reciba decide qué guarda (D39).
 */
final readonly class KnowledgeQueried implements Event
{
    /**
     * @param list<string> $searchedDepartmentIds departamentos en los que se buscó
     * @param list<string> $documentIds           documentos de las fuentes, sin repetir
     * @param float|null   $topSimilarity         null si no se encontró nada o se buscó solo por palabras
     * @param bool         $lexicalOnly           el servicio de embeddings no respondía
     */
    public function __construct(
        public SecurityContext $actor,
        public string $conversationId,
        public string $messageId,
        #[\SensitiveParameter]
        public string $question,
        public array $searchedDepartmentIds,
        public array $documentIds,
        public int $sourceCount,
        public ?float $topSimilarity,
        public bool $lexicalOnly,
        public int $retrievalMs,
        public \DateTimeImmutable $occurredAt,
    ) {
    }
}
