<?php

declare(strict_types=1);

namespace App\Tests\Unit\KnowledgeRetrieval\Infrastructure\Ui;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * En otro proceso, porque un error fatal termina PHP sin pasar por los bloques
 * finally: es lo que dejaba la respuesta en curso.
 */
final class AbandonedAnswerCloserTest extends TestCase
{
    public function testClosesTheOpenAnswerAfterAFatalError(): void
    {
        $output = self::outputOf('fatal');

        self::assertStringContainsString('Maximum execution time of 1 second exceeded', $output);
        self::assertStringNotContainsString('finally', $output);
        self::assertStringEndsWith("close\nSET []\nUPDATE {\"id\":\"respuesta-2\"}\n", $output);
        self::assertStringNotContainsString('respuesta-1', $output);
    }

    public function testDoesNothingWhenTheAnswerWasClosed(): void
    {
        self::assertSame("finally\n", self::outputOf('normal'));
    }

    private static function outputOf(string $mode): string
    {
        $process = new Process(['php', '-d', 'display_errors=1', '-d', 'html_errors=0', 'tests/Fixtures/KnowledgeRetrieval/fatal_error_during_stream.php', $mode], \dirname(__DIR__, 5));
        $process->run();

        return $process->getOutput();
    }
}
