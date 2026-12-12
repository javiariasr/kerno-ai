<?php

declare(strict_types=1);

namespace App\Tests\Unit\KnowledgeRetrieval\Domain\Conversation;

use App\KnowledgeRetrieval\Domain\Conversation\Conversation;
use App\KnowledgeRetrieval\Domain\Conversation\ConversationId;
use App\KnowledgeRetrieval\Domain\Conversation\ConversationOwnerId;
use PHPUnit\Framework\TestCase;

final class ConversationTest extends TestCase
{
    private const string ID = '019b3000-0000-7000-8000-00000000e001';
    private const string OWNER = '019b3000-0000-7000-8000-00000000b001';
    private const string OTHER = '019b3000-0000-7000-8000-00000000b002';

    public function testStartsWithTheFirstQuestionAsTitle(): void
    {
        $conversation = self::conversation("¿Cuál es la\n  cuota mensual?");

        self::assertSame('¿Cuál es la cuota mensual?', $conversation->title());
        self::assertEquals($conversation->createdAt(), $conversation->updatedAt());
        self::assertTrue($conversation->isOwnedBy(new ConversationOwnerId(self::OWNER)));
        self::assertFalse($conversation->isOwnedBy(new ConversationOwnerId(self::OTHER)));
    }

    public function testLongTitleIsCut(): void
    {
        $title = self::conversation(str_repeat('á', 200))->title();

        self::assertSame(Conversation::TITLE_MAX_LENGTH, mb_strlen($title));
        self::assertStringEndsWith('á…', $title);
    }

    public function testActivityMovesTheUpdateDateOnly(): void
    {
        $conversation = self::conversation('Hola');
        $conversation->recordActivity(new \DateTimeImmutable('2026-12-12 11:00:00 UTC'));

        self::assertSame('10:00', $conversation->createdAt()->format('H:i'));
        self::assertSame('11:00', $conversation->updatedAt()->format('H:i'));
    }

    private static function conversation(string $question): Conversation
    {
        return Conversation::start(
            new ConversationId(self::ID),
            new ConversationOwnerId(self::OWNER),
            $question,
            new \DateTimeImmutable('2026-12-12 10:00:00 UTC'),
        );
    }
}
