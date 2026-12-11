<?php

declare(strict_types=1);

namespace App\Tests\Unit\DocumentIngestion\Domain\Document;

use App\DocumentIngestion\Domain\Document\DocumentStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DocumentStatusTest extends TestCase
{
    /**
     * Matriz completa: cualquier par que no figure aquí es una transición
     * prohibida.
     */
    private const array ALLOWED = [
        'pending' => ['extracting', 'failed', 'deleted'],
        'extracting' => ['extracting', 'embedding', 'failed', 'deleted'],
        'embedding' => ['embedding', 'extracting', 'indexed', 'failed', 'deleted'],
        'indexed' => ['pending', 'deleted'],
        'failed' => ['pending', 'deleted'],
        'deleted' => [],
    ];

    /**
     * @return iterable<string, array{DocumentStatus, DocumentStatus, bool}>
     */
    public static function everyPair(): iterable
    {
        foreach (DocumentStatus::cases() as $from) {
            foreach (DocumentStatus::cases() as $to) {
                yield $from->value.' -> '.$to->value => [$from, $to, \in_array($to->value, self::ALLOWED[$from->value], true)];
            }
        }
    }

    #[DataProvider('everyPair')]
    public function testTransitionMatrix(DocumentStatus $from, DocumentStatus $to, bool $allowed): void
    {
        self::assertSame($allowed, $from->canTransitionTo($to));
    }

    public function testInProgressStates(): void
    {
        $inProgress = array_values(array_filter(DocumentStatus::cases(), static fn (DocumentStatus $s): bool => $s->isInProgress()));

        self::assertSame([DocumentStatus::Pending, DocumentStatus::Extracting, DocumentStatus::Embedding], $inProgress);
    }
}
