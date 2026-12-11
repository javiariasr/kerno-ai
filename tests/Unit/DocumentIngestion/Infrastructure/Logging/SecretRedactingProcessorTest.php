<?php

declare(strict_types=1);

namespace App\Tests\Unit\DocumentIngestion\Infrastructure\Logging;

use App\DocumentIngestion\Infrastructure\Logging\SecretRedactingProcessor;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\TestCase;

final class SecretRedactingProcessorTest extends TestCase
{
    private const string TOKEN = 'ya29.a0AfB_token-filtrado';

    public function testRedactsTheMessageAndStringContext(): void
    {
        $record = (new SecretRedactingProcessor())(self::record('Error: Bearer '.self::TOKEN, [
            'error' => 'Authorization: Bearer '.self::TOKEN,
            'nested' => ['json' => '{"private_key": "-----BEGIN PRIVATE KEY-----\nMIIE\n-----END PRIVATE KEY-----"}'],
            'count' => 3,
        ]));

        $dump = json_encode([$record->message, $record->context], \JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString(self::TOKEN, $dump);
        self::assertStringNotContainsString('MIIE', $dump);
        self::assertStringContainsString('Error: Bearer [oculto]', $record->message);
        self::assertSame(3, $record->context['count']);
    }

    public function testAnExceptionWithASecretBecomesARedactedDescription(): void
    {
        $previous = new \RuntimeException('HTTP 401 con Bearer '.self::TOKEN);
        $record = (new SecretRedactingProcessor())(self::record('Fallo', ['exception' => new \LogicException('Importación fallida', 7, $previous)]));

        $exception = $record->context['exception'];
        self::assertIsString($exception);
        self::assertStringContainsString('LogicException(code: 7): Importación fallida', $exception);
        self::assertStringContainsString('[previous exception] RuntimeException(code: 0): HTTP 401 con Bearer [oculto]', $exception);
        self::assertStringNotContainsString(self::TOKEN, $exception);
    }

    public function testCleanRecordsAreLeftAsTheyAre(): void
    {
        $exception = new \RuntimeException('Connection refused');
        $long = str_repeat('a', 2000);

        $record = (new SecretRedactingProcessor())(self::record($long, ['exception' => $exception, 'sql' => 'SELECT 1']));

        self::assertSame($long, $record->message);
        self::assertSame($exception, $record->context['exception']);
        self::assertSame('SELECT 1', $record->context['sql']);
    }

    /**
     * @param array<mixed> $context
     */
    private static function record(string $message, array $context): LogRecord
    {
        return new LogRecord(new \DateTimeImmutable(), 'messenger', Level::Critical, $message, $context);
    }
}
