<?php

declare(strict_types=1);

namespace App\Tests\Unit\KnowledgeRetrieval\Domain\Completion;

use App\KnowledgeRetrieval\Domain\Completion\AbortSignal;
use PHPUnit\Framework\TestCase;

final class AbortSignalTest extends TestCase
{
    public function testStaysAbortedOnceActivated(): void
    {
        $signal = new AbortSignal();
        self::assertFalse($signal->isAborted());

        $signal->abort();
        $signal->abort();

        self::assertTrue($signal->isAborted());
    }
}
