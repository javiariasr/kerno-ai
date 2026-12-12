<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Infrastructure\Ui\Controller;

use App\KnowledgeRetrieval\Domain\Search\SearchQuery;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class ChatStreamRequest
{
    /**
     * @param string|null $conversationId null empieza una conversación nueva
     * @param string|null $departmentId   null busca en todos los departamentos del usuario
     */
    public function __construct(
        #[\SensitiveParameter]
        #[Assert\NotBlank(message: 'Escribe una pregunta.', normalizer: 'trim')]
        #[Assert\Length(max: SearchQuery::MAX_LENGTH, maxMessage: 'La pregunta no puede superar los {{ limit }} caracteres.')]
        public string $question,
        #[Assert\Uuid]
        public ?string $conversationId = null,
        #[Assert\Uuid]
        public ?string $departmentId = null,
    ) {
    }
}
