<?php

declare(strict_types=1);

namespace App\Tests\Integration\KnowledgeRetrieval;

use App\DocumentIngestion\Domain\Document\Document;
use App\DocumentIngestion\Domain\Document\DocumentId;
use App\IdentityAccess\Application\Security\SecurityContext;
use App\IdentityAccess\Domain\User\Role;
use App\KnowledgeRetrieval\Application\Conversation\DeleteConversation;
use App\KnowledgeRetrieval\Application\Conversation\ListConversations;
use App\KnowledgeRetrieval\Application\Event\ConversationDeleted;
use App\KnowledgeRetrieval\Domain\Completion\Exception\ChatModelUnavailable;
use App\KnowledgeRetrieval\Domain\Conversation\Exception\ConversationNotFound;
use App\KnowledgeRetrieval\Domain\Conversation\MessageStatus;
use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\Attributes\DataProvider;

final class ConversationUseCasesTest extends ChatTestCase
{
    private const string SECRET = 'La clave del servidor es ROJO-99.';

    // Aislamiento por usuario

    public function testOnlyTheOwnerCanReadOrDelete(): void
    {
        $id = self::conversationOf($this->exchange());

        foreach ([self::admin(), SecurityContext::create(self::ADMIN, 'admin@empresa.es', Role::User, [self::COMMERCIAL])] as $other) {
            $this->assertNotFound(fn () => $this->conversation($id, $other));
            $this->assertNotFound(fn () => $this->dispatch(new DeleteConversation($other, $id)));
            self::assertSame([], $this->ask(new ListConversations($other))->items);
        }

        self::assertCount(2, $this->conversation($id)->messages);
        self::assertSame([], $this->events->ofType(ConversationDeleted::class));
    }

    public function testUnknownConversationIsNotFound(): void
    {
        $this->assertNotFound(fn () => $this->conversation('019b1000-0000-7000-8000-00000000ffff'));
        $this->assertNotFound(fn () => $this->conversation('../etc'));
        $this->assertNotFound(fn () => $this->dispatch(new DeleteConversation(self::ana(), 'x')));
    }

    // Listado

    public function testListsFromMostToLeastRecent(): void
    {
        $first = self::conversationOf($this->exchange('Primera'));
        self::mockTime('+1 minute');
        $this->exchange('Segunda');
        self::mockTime('+1 minute');
        $this->exchange('Tercera');
        self::mockTime('+1 minute');
        $this->exchange('Sigo con la primera', $first);

        $page = $this->ask(new ListConversations(self::ana(), perPage: 2));
        self::assertSame(['Primera', 'Tercera'], array_column($page->items, 'title'));
        self::assertSame([3, 2], [$page->total, $page->pageCount()]);
        self::assertSame(['Segunda'], array_column($this->ask(new ListConversations(self::ana(), 2, 2))->items, 'title'));
        self::assertSame([], $this->ask(new ListConversations(self::ana(), 9))->items);
    }

    // Departamento revocado (D38)

    public function testAnswersOfARevokedDepartmentAreHidden(): void
    {
        $id = $this->askAboutTheSecret();

        $answer = $this->conversation($id, self::ana([self::COMMERCIAL]))->messages[1];

        self::assertTrue($answer->isHidden);
        self::assertSame(MessageStatus::Completed, $answer->status);
        self::assertSame(['', '', [], null], [$answer->text, $answer->html, $answer->sources, $answer->model]);
        self::assertStringNotContainsString('ROJO-99', serialize($answer));
        self::assertStringNotContainsString('Claves.pdf', serialize($answer));

        // Al recuperar el acceso vuelve a verla: no se ha perdido nada.
        self::assertFalse($this->conversation($id)->messages[1]->isHidden);
    }

    public function testSourcesOfAFailedAnswerAreHiddenToo(): void
    {
        $this->indexSecret();
        $this->model->willAnswer(ChatModelUnavailable::unreachable('caído'));
        $id = self::conversationOf($this->exchange());

        self::assertCount(1, $this->conversation($id)->messages[1]->sources);
        self::assertSame([], $this->conversation($id, self::ana([self::COMMERCIAL]))->messages[1]->sources);
    }

    // Documento borrado (D36)

    public function testExcerptOfADeletedDocumentIsHidden(): void
    {
        $id = $this->askAboutTheSecret();
        $this->delete(self::OTHER_DOC);

        $answer = $this->conversation($id)->messages[1];

        self::assertFalse($answer->isHidden);
        self::assertCount(1, $answer->sources);
        $source = $answer->sources[0];
        self::assertTrue($source->isDeleted());
        self::assertSame(['Claves.pdf', null, null, 'documento eliminado'], [$source->title, $source->excerpt, $source->documentId, $source->notice()]);
        self::assertStringNotContainsString(self::SECRET, serialize($answer));
    }

    public function testCitationDoesNotChangeWhenTheDocumentIsReprocessed(): void
    {
        $id = $this->askAboutTheSecret();
        $document = $this->entityManager->find(Document::class, new DocumentId(self::OTHER_DOC));
        self::assertInstanceOf(Document::class, $document);
        $document->requestReprocess(self::t1());
        $this->process($document, [['content' => 'La clave del servidor es AZUL-11.']]);
        $this->entityManager->clear();

        $source = $this->conversation($id)->messages[1]->sources[0];

        self::assertSame([self::SECRET, null], [$source->excerpt, $source->notice()]);
    }

    #[DataProvider('immutableColumns')]
    public function testDatabaseRejectsChangingACitation(string $column, string $value): void
    {
        $this->askAboutTheSecret();
        $before = $this->connection->fetchAllAssociative('SELECT * FROM chat_citations');
        self::assertCount(1, $before);

        // Savepoint: tras el error, PostgreSQL deja la transacción abortada.
        $this->connection->beginTransaction();
        try {
            $this->connection->executeStatement(\sprintf('UPDATE chat_citations SET %s = ?', $column), [$value]);
            self::fail('UPDATE debería estar bloqueado.');
        } catch (DriverException $e) {
            self::assertSame('23001', $e->getSQLState());
            self::assertStringContainsString('chat_citations es inmutable', $e->getMessage());
        } finally {
            $this->connection->rollBack();
        }

        self::assertSame($before, $this->connection->fetchAllAssociative('SELECT * FROM chat_citations'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function immutableColumns(): iterable
    {
        yield 'document_title' => ['document_title', 'Otro.pdf'];
        yield 'location_label' => ['location_label', 'Página 99'];
        yield 'excerpt' => ['excerpt', 'manipulado'];
        yield 'content_hash' => ['content_hash', str_repeat('0', 64)];
        yield 'document_generation' => ['document_generation', '9'];
        yield 'document_id' => ['document_id', self::DOC];
    }

    public function testDatabaseRejectsGeneratedTextWithoutDepartments(): void
    {
        $this->askAboutTheSecret();

        $this->assertCheckViolation('chk_chat_messages_departments', fn () => $this->connection->executeStatement("UPDATE chat_messages SET department_ids = '[]' WHERE role = 'assistant'"));
    }

    // Borrado (D38)

    public function testDeletingRemovesEveryRow(): void
    {
        $id = $this->askAboutTheSecret();
        $kept = self::conversationOf($this->exchange('¿Otra cosa?'));

        $this->dispatch(new DeleteConversation(self::ana(), $id));
        $this->flushAndClear();

        $this->assertNotFound(fn () => $this->conversation($id));
        self::assertSame([$kept], $this->connection->fetchFirstColumn('SELECT id FROM chat_conversations'));
        self::assertSame([$kept], $this->connection->fetchFirstColumn('SELECT DISTINCT conversation_id FROM chat_messages'));
        self::assertSame(0, $this->fetchInt('SELECT count(*) FROM chat_citations c LEFT JOIN chat_messages m ON m.id = c.message_id WHERE m.id IS NULL'));
        $event = $this->events->single(ConversationDeleted::class);
        self::assertSame([$id, 2, self::UPLOADER], [$event->conversationId, $event->messageCount, $event->actor->userId]);
    }

    public function testDeletingTheUserRemovesTheirConversations(): void
    {
        $this->exchange(actor: self::admin());

        $this->connection->executeStatement('DELETE FROM users WHERE id = ?', [self::ADMIN]);

        self::assertSame(0, $this->fetchInt('SELECT (SELECT count(*) FROM chat_conversations) + (SELECT count(*) FROM chat_messages)'));
    }

    public function testDeletionIsUndoneIfItCannotBeAudited(): void
    {
        $id = $this->askAboutTheSecret();
        $this->events->failOn(ConversationDeleted::class);

        try {
            $this->dispatch(new DeleteConversation(self::ana(), $id));
            self::fail('El error debe llegar a quien llama.');
        } catch (\RuntimeException) {
        }

        self::assertSame([1, 2, 1], [
            $this->fetchInt('SELECT count(*) FROM chat_conversations'),
            $this->fetchInt('SELECT count(*) FROM chat_messages'),
            $this->fetchInt('SELECT count(*) FROM chat_citations'),
        ]);
    }

    private function indexSecret(): void
    {
        $this->index([['content' => self::SECRET, 'similarity' => 0.9]], self::OTHER_DOC, self::TECHNICAL, 'Claves.pdf');
    }

    private function askAboutTheSecret(): string
    {
        $this->indexSecret();
        $this->model->willAnswer('Está en el documento [1].');

        return self::conversationOf($this->exchange('¿Cuál es la clave del servidor?'));
    }

    /**
     * Como DeleteDocumentHandler: borrado lógico y sin fragmentos.
     */
    private function delete(string $documentId): void
    {
        $document = $this->entityManager->find(Document::class, new DocumentId($documentId));
        self::assertInstanceOf(Document::class, $document);
        $document->delete(self::t1());
        $this->connection->executeStatement('DELETE FROM document_chunks WHERE document_id = ?', [$documentId]);
        $this->flushAndClear();
    }

    private function assertNotFound(\Closure $operation): void
    {
        try {
            $operation();
            self::fail('Debería responder que no existe.');
        } catch (ConversationNotFound) {
            $this->addToAssertionCount(1);
        }
    }
}
