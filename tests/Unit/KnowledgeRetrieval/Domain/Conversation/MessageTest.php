<?php

declare(strict_types=1);

namespace App\Tests\Unit\KnowledgeRetrieval\Domain\Conversation;

use App\KnowledgeRetrieval\Domain\Conversation\Citation;
use App\KnowledgeRetrieval\Domain\Conversation\ConversationId;
use App\KnowledgeRetrieval\Domain\Conversation\Exception\InvalidMessage;
use App\KnowledgeRetrieval\Domain\Conversation\Exception\InvalidMessageTransition;
use App\KnowledgeRetrieval\Domain\Conversation\Message;
use App\KnowledgeRetrieval\Domain\Conversation\MessageId;
use App\KnowledgeRetrieval\Domain\Conversation\MessageRole;
use App\KnowledgeRetrieval\Domain\Conversation\MessageStatus;
use App\KnowledgeRetrieval\Domain\Search\RelevancePolicy;
use App\KnowledgeRetrieval\Domain\Search\SourceDepartmentId;
use App\Tests\Support\KnowledgeRetrieval\RetrievedChunks;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MessageTest extends TestCase
{
    private const string ID = '019b3000-0000-7000-8000-00000000f001';
    private const string CONVERSATION = '019b3000-0000-7000-8000-00000000e001';
    private const string SALES = '019b3000-0000-7000-8000-00000000a001';
    private const string TECHNICAL = '019b3000-0000-7000-8000-00000000a002';
    private const string MODEL = 'qwen2.5:7b';

    public function testQuestionIsBornCompleted(): void
    {
        $question = Message::question(new MessageId(self::ID), new ConversationId(self::CONVERSATION), '¿Cuota?', self::now());

        self::assertSame(MessageRole::User, $question->role());
        self::assertSame(MessageStatus::Completed, $question->status());
        self::assertSame('¿Cuota?', $question->content());
        self::assertNull($question->model());
        self::assertTrue($question->isVisibleWith([]));
    }

    public function testEmptyQuestionIsRejected(): void
    {
        $this->expectException(InvalidMessage::class);

        Message::question(new MessageId(self::ID), new ConversationId(self::CONVERSATION), " \n", self::now());
    }

    public function testStreamingToCompleted(): void
    {
        $answer = self::answer();
        self::assertSame(MessageRole::Assistant, $answer->role());
        self::assertSame(MessageStatus::Streaming, $answer->status());

        $answer->recordRetrieval([self::department(self::TECHNICAL), self::department(self::SALES), self::department(self::TECHNICAL)], 180);
        $answer->complete('Son 450 euros [1].', [self::citation(1)], self::MODEL, 2500);

        self::assertSame(MessageStatus::Completed, $answer->status());
        self::assertSame('Son 450 euros [1].', $answer->content());
        self::assertSame([1], array_map(static fn (Citation $citation): int => $citation->index, $answer->citations()));
        self::assertSame([self::SALES, self::TECHNICAL], array_column($answer->departmentIds(), 'value'));
        self::assertSame([self::MODEL, 180, 2500], [$answer->model(), $answer->retrievalMs(), $answer->generationMs()]);
    }

    public function testStreamingToRefusedWithoutCallingTheModel(): void
    {
        $answer = self::retrieved();
        $answer->refuse();

        self::assertSame(MessageStatus::Refused, $answer->status());
        self::assertSame(RelevancePolicy::REFUSAL, $answer->content());
        self::assertSame([], $answer->citations());
        self::assertSame([], $answer->departmentIds());
        self::assertSame([null, 100, null], [$answer->model(), $answer->retrievalMs(), $answer->generationMs()]);
    }

    public function testStreamingToRefusedAfterAnAnswerWithoutCitations(): void
    {
        $answer = self::retrieved();
        $answer->refuse(self::MODEL, 900);

        self::assertSame(MessageStatus::Refused, $answer->status());
        self::assertSame([self::MODEL, 900], [$answer->model(), $answer->generationMs()]);
    }

    public function testStreamingToInterruptedKeepsThePartialTextAndItsDepartments(): void
    {
        $answer = self::retrieved();
        $answer->interrupt('Son 450', [], self::MODEL, 700);

        self::assertSame(MessageStatus::Interrupted, $answer->status());
        self::assertSame('Son 450', $answer->content());
        self::assertSame([self::SALES], array_column($answer->departmentIds(), 'value'));
    }

    public function testStreamingToInterruptedBeforeTheFirstToken(): void
    {
        $answer = self::answer();
        $answer->interrupt('', [], self::MODEL, 0);

        self::assertSame(MessageStatus::Interrupted, $answer->status());
        self::assertSame('', $answer->content());
    }

    public function testStreamingToFailed(): void
    {
        $answer = self::retrieved();
        $answer->fail();

        self::assertSame(MessageStatus::Failed, $answer->status());
        self::assertSame('', $answer->content());
    }

    public function testFailedAnswerKeepsTheSourcesFound(): void
    {
        $answer = self::retrieved();
        $answer->fail([self::citation(1)]);

        self::assertCount(1, $answer->citations());
        self::assertFalse($answer->isVisibleWith([]));
    }

    public function testFailedAnswerCannotKeepSourcesWithoutTheirDepartments(): void
    {
        $this->expectException(InvalidMessage::class);
        self::answer()->fail([self::citation(1)]);
    }

    /**
     * @param \Closure(Message): void $finish
     * @param \Closure(Message): void $again
     */
    #[DataProvider('finalThenAnything')]
    public function testFinalStatesDoNotChange(\Closure $finish, \Closure $again): void
    {
        $answer = self::retrieved();
        $finish($answer);
        $status = $answer->status();
        $content = $answer->content();
        self::assertTrue($status->isFinal());

        try {
            $again($answer);
            self::fail('Se esperaba InvalidMessageTransition.');
        } catch (InvalidMessageTransition $e) {
            self::assertSame($status, $e->from);
        }
        self::assertSame($status, $answer->status());
        self::assertSame($content, $answer->content());
    }

    /**
     * @return iterable<string, array{\Closure(Message): void, \Closure(Message): void}>
     */
    public static function finalThenAnything(): iterable
    {
        $endings = [
            'completed' => static function (Message $m): void { $m->complete('Sí [1].', [self::citation(1)], self::MODEL, 1); },
            'refused' => static function (Message $m): void { $m->refuse(); },
            'interrupted' => static function (Message $m): void { $m->interrupt('A medias', [], self::MODEL, 1); },
            'failed' => static function (Message $m): void { $m->fail(); },
        ];
        $retrieval = static function (Message $m): void { $m->recordRetrieval([], 1); };

        foreach ($endings as $from => $finish) {
            foreach ([...$endings, 'nuevas fuentes' => $retrieval] as $to => $again) {
                yield $from.' → '.$to => [$finish, $again];
            }
        }
    }

    public function testStatusTableAllowsOnlyLeavingStreaming(): void
    {
        foreach (MessageStatus::cases() as $from) {
            foreach (MessageStatus::cases() as $to) {
                self::assertSame(
                    MessageStatus::Streaming === $from && MessageStatus::Streaming !== $to,
                    $from->canTransitionTo($to),
                    $from->value.' → '.$to->value,
                );
            }
        }
    }

    /**
     * @param list<Citation> $citations
     */
    #[DataProvider('invalidAnswers')]
    public function testInvalidAnswerLeavesTheMessageStreaming(string $content, array $citations, int $generationMs): void
    {
        $answer = self::retrieved();

        try {
            $answer->complete($content, $citations, self::MODEL, $generationMs);
            self::fail('Se esperaba InvalidMessage.');
        } catch (InvalidMessage) {
            self::assertSame(MessageStatus::Streaming, $answer->status());
            self::assertSame('', $answer->content());
        }
    }

    /**
     * @return iterable<string, array{string, list<Citation>, int}>
     */
    public static function invalidAnswers(): iterable
    {
        yield 'sin texto' => [' ', [self::citation(1)], 1];
        yield 'sin citas' => ['Son 450 euros.', [], 1];
        yield 'cita repetida' => ['Sí [1].', [self::citation(1), self::citation(1)], 1];
        yield 'duración negativa' => ['Sí [1].', [self::citation(1)], -1];
    }

    /**
     * Sin sus departamentos no se sabría a quién ocultar el texto.
     */
    public function testGeneratedTextNeedsTheDepartmentsOfItsSources(): void
    {
        $this->expectException(InvalidMessage::class);
        $this->expectExceptionMessage('departamentos de sus fuentes');

        self::answer()->complete('Sí [1].', [self::citation(1)], self::MODEL, 1);
    }

    public function testIsVisibleOnlyWithAllItsDepartments(): void
    {
        $answer = self::answer();
        $answer->recordRetrieval([self::department(self::SALES), self::department(self::TECHNICAL)], 10);
        $answer->complete('Sí [1].', [self::citation(1)], self::MODEL, 1);

        self::assertTrue($answer->isVisibleWith([self::department(self::TECHNICAL), self::department(self::SALES)]));
        self::assertFalse($answer->isVisibleWith([self::department(self::SALES)]));
        self::assertFalse($answer->isVisibleWith([]));
    }

    public function testRefusalIsAlwaysVisible(): void
    {
        $answer = self::retrieved();
        $answer->refuse();

        self::assertTrue($answer->isVisibleWith([]));
    }

    private static function answer(): Message
    {
        return Message::startAnswer(new MessageId(self::ID), new ConversationId(self::CONVERSATION), self::now());
    }

    private static function retrieved(): Message
    {
        $answer = self::answer();
        $answer->recordRetrieval([self::department(self::SALES)], 100);

        return $answer;
    }

    private static function citation(int $index): Citation
    {
        return Citation::fromChunk($index, RetrievedChunks::chunk());
    }

    private static function department(string $id): SourceDepartmentId
    {
        return new SourceDepartmentId($id);
    }

    private static function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-12-12 10:00:00 UTC');
    }
}
