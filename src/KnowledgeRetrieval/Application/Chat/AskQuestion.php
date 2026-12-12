<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Application\Chat;

use App\IdentityAccess\Application\Security\SecurityContext;

/**
 * Pregunta al chat. No es un Command: la respuesta se entrega poco a poco y
 * no cabe en una transacción (ChatOrchestrator).
 */
final readonly class AskQuestion
{
    /**
     * @param string|null       $conversationId null empieza una conversación nueva
     * @param list<string>|null $departmentIds  departamentos elegidos por el usuario; null busca en todos los suyos
     */
    public function __construct(
        public SecurityContext $actor,
        #[\SensitiveParameter]
        public string $question,
        public ?string $conversationId = null,
        public ?array $departmentIds = null,
    ) {
    }
}
