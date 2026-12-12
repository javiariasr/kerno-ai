<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Application\Conversation;

use App\IdentityAccess\Application\Security\SecurityContext;
use App\Shared\Application\Bus\Query;

/**
 * search busca en el título, sin distinguir mayúsculas ni tildes; vacío no
 * filtra. La página y el tamaño llegan de la URL: si no son válidos, se ajustan.
 *
 * @implements Query<ConversationPage>
 */
final readonly class ListConversations implements Query
{
    public const int MAX_PER_PAGE = 100;

    public int $page;
    public int $perPage;

    public function __construct(
        public SecurityContext $actor,
        int $page = 1,
        int $perPage = 30,
        public string $search = '',
    ) {
        $this->page = max(1, $page);
        $this->perPage = min(self::MAX_PER_PAGE, max(1, $perPage));
    }
}
