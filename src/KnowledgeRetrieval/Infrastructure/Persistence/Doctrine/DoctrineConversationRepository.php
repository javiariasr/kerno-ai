<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Infrastructure\Persistence\Doctrine;

use App\KnowledgeRetrieval\Domain\Conversation\Citation;
use App\KnowledgeRetrieval\Domain\Conversation\Conversation;
use App\KnowledgeRetrieval\Domain\Conversation\ConversationId;
use App\KnowledgeRetrieval\Domain\Conversation\ConversationOwnerId;
use App\KnowledgeRetrieval\Domain\Conversation\ConversationRepository;
use App\KnowledgeRetrieval\Domain\Conversation\Message;
use App\KnowledgeRetrieval\Domain\Conversation\MessageId;
use App\KnowledgeRetrieval\Domain\Conversation\MessageStatus;
use App\KnowledgeRetrieval\Infrastructure\Persistence\Doctrine\Record\CitationRecord;
use App\Shared\Infrastructure\Persistence\Dbal\DbalRow;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;

final readonly class DoctrineConversationRepository implements ConversationRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function save(Conversation $conversation): void
    {
        $this->entityManager->persist($conversation);
        $this->entityManager->flush();
    }

    public function saveMessage(Message $message): void
    {
        $this->entityManager->persist($message);
        // Antes que las citas: Doctrine no conoce la dependencia entre las
        // dos tablas y podría insertarlas primero.
        $this->entityManager->flush();

        if ([] === $message->citations() || $this->hasCitations($message->id())) {
            return;
        }
        foreach ($message->citations() as $citation) {
            $this->entityManager->persist(CitationRecord::of($message->id(), $citation));
        }
        $this->entityManager->flush();
    }

    public function lockNewAnswers(ConversationOwnerId $owner): void
    {
        // Bloqueo por usuario y no por fila: aún no hay ninguna fila suya que
        // bloquear si es su primera pregunta.
        $this->entityManager->getConnection()->executeStatement(
            'SELECT pg_advisory_xact_lock(hashtextextended(:key, 0))',
            ['key' => 'chat_answer:'.$owner->value],
        );
    }

    public function hasAnswerInProgress(ConversationOwnerId $owner): bool
    {
        return DbalRow::bool($this->entityManager->getConnection()->fetchOne(
            <<<'SQL'
                SELECT EXISTS (
                    SELECT 1 FROM chat_messages m JOIN chat_conversations c ON c.id = m.conversation_id
                    WHERE c.user_id = :owner AND m.status = 'streaming'
                )
                SQL,
            ['owner' => $owner->value],
        ));
    }

    public function failStaleAnswers(ConversationOwnerId $owner, \DateTimeImmutable $before): void
    {
        $this->entityManager->getConnection()->executeStatement(
            <<<'SQL'
                UPDATE chat_messages m SET status = 'failed'
                FROM chat_conversations c
                WHERE c.id = m.conversation_id AND c.user_id = :owner AND m.status = 'streaming'
                  AND COALESCE(m.heartbeat_at, m.created_at) < :before
                SQL,
            ['owner' => $owner->value, 'before' => $before],
            ['before' => Types::DATETIMETZ_IMMUTABLE],
        );
    }

    public function recordHeartbeat(MessageId $id, \DateTimeImmutable $at): void
    {
        $this->entityManager->getConnection()->executeStatement(
            "UPDATE chat_messages SET heartbeat_at = :at WHERE id = :id AND status = 'streaming'",
            ['id' => $id->value, 'at' => $at],
            ['at' => Types::DATETIMETZ_IMMUTABLE],
        );
    }

    public function lockOpenAnswer(MessageId $id): bool
    {
        return MessageStatus::Streaming->value === $this->entityManager->getConnection()->fetchOne(
            'SELECT status FROM chat_messages WHERE id = :id FOR UPDATE',
            ['id' => $id->value],
        );
    }

    public function failOpenAnswer(MessageId $id): void
    {
        $this->entityManager->getConnection()->executeStatement(
            "UPDATE chat_messages SET status = 'failed' WHERE id = :id AND status = 'streaming'",
            ['id' => $id->value],
        );
    }

    public function ofId(ConversationId $id, ConversationOwnerId $owner): ?Conversation
    {
        return $this->entityManager->getRepository(Conversation::class)->findOneBy(['id' => $id, 'userId' => $owner]);
    }

    public function messageOfId(MessageId $id, ConversationOwnerId $owner): ?Message
    {
        /** @var Message|null $message */
        $message = $this->entityManager->createQueryBuilder()
            ->select('m')
            ->from(Message::class, 'm')
            ->join(Conversation::class, 'c', 'WITH', 'c.id = m.conversationId')
            ->where('m.id = :id')
            ->andWhere('c.userId = :owner')
            ->setParameter('id', $id->value)
            ->setParameter('owner', $owner->value)
            ->getQuery()
            ->getOneOrNullResult();

        return null === $message ? null : $this->withCitations([$message])[0];
    }

    public function lastMessages(ConversationId $id, ConversationOwnerId $owner, int $limit): array
    {
        /** @var list<Message> $messages */
        $messages = $this->entityManager->createQueryBuilder()
            ->select('m')
            ->from(Message::class, 'm')
            ->join(Conversation::class, 'c', 'WITH', 'c.id = m.conversationId')
            ->where('c.id = :id')
            ->andWhere('c.userId = :owner')
            // El id (UUIDv7) ordena la pregunta y su respuesta, creadas en el
            // mismo segundo.
            ->orderBy('m.createdAt', 'DESC')
            ->addOrderBy('m.id', 'DESC')
            ->setParameter('id', $id->value)
            ->setParameter('owner', $owner->value)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return $this->withCitations(array_reverse($messages));
    }

    public function delete(Conversation $conversation): void
    {
        // Los mensajes y las citas los borra PostgreSQL en cascada.
        $this->entityManager->remove($conversation);
        $this->entityManager->flush();
    }

    public function countMessages(ConversationId $id): int
    {
        return DbalRow::int($this->entityManager->getConnection()->fetchOne(
            'SELECT count(*) FROM chat_messages WHERE conversation_id = :id',
            ['id' => $id->value],
        ));
    }

    private function hasCitations(MessageId $id): bool
    {
        return DbalRow::bool($this->entityManager->getConnection()->fetchOne(
            'SELECT EXISTS (SELECT 1 FROM chat_citations WHERE message_id = :id)',
            ['id' => $id->value],
        ));
    }

    /**
     * Completa los mensajes con sus citas, en una sola consulta. Se asignan
     * por reflexión, igual que hace el ORM con el resto de propiedades.
     *
     * @param list<Message> $messages
     *
     * @return list<Message>
     */
    private function withCitations(array $messages): array
    {
        if ([] === $messages) {
            return [];
        }

        /** @var list<CitationRecord> $records */
        $records = $this->entityManager->createQueryBuilder()
            ->select('r')
            ->from(CitationRecord::class, 'r')
            ->where('r.messageId IN (:ids)')
            ->orderBy('r.index', 'ASC')
            ->setParameter('ids', array_map(static fn (Message $message): string => $message->id()->value, $messages), ArrayParameterType::STRING)
            ->getQuery()
            ->getResult();

        /** @var array<string, list<Citation>> $citations */
        $citations = [];
        foreach ($records as $record) {
            $citations[$record->messageId()->value][] = $record->toCitation();
        }

        $property = new \ReflectionProperty(Message::class, 'citations');
        foreach ($messages as $message) {
            $property->setValue($message, $citations[$message->id()->value] ?? []);
        }

        return $messages;
    }
}
