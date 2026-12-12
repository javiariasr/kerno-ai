<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Infrastructure\Persistence\Dbal;

use App\IdentityAccess\Application\Security\SecurityContext;
use App\KnowledgeRetrieval\Application\Conversation\ConversationPage;
use App\KnowledgeRetrieval\Application\Conversation\ConversationReadModel;
use App\KnowledgeRetrieval\Application\Conversation\ConversationSummary;
use App\Shared\Infrastructure\Persistence\Dbal\DbalRow;
use Doctrine\DBAL\Connection;

final readonly class DbalConversationReadModel implements ConversationReadModel
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    public function list(SecurityContext $actor, int $page, int $perPage): ConversationPage
    {
        $total = DbalRow::int($this->connection->fetchOne('SELECT count(*) FROM chat_conversations WHERE user_id = :user', ['user' => $actor->userId]));
        $rows = $this->connection->fetchAllAssociative(
            \sprintf('SELECT id, title, created_at, updated_at FROM chat_conversations WHERE user_id = :user ORDER BY updated_at DESC, id DESC LIMIT %d OFFSET %d', $perPage, ($page - 1) * $perPage),
            ['user' => $actor->userId],
        );

        return new ConversationPage(
            array_map(static fn (array $row): ConversationSummary => new ConversationSummary(
                DbalRow::string($row['id']),
                DbalRow::string($row['title']),
                DbalRow::utc($row['created_at']),
                DbalRow::utc($row['updated_at']),
            ), $rows),
            $total,
            $page,
            $perPage,
        );
    }
}
