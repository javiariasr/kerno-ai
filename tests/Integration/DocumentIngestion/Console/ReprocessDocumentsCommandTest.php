<?php

declare(strict_types=1);

namespace App\Tests\Integration\DocumentIngestion\Console;

use App\DocumentIngestion\Application\Event\DocumentIngestionFailed;
use App\DocumentIngestion\Application\Event\DocumentReprocessRequested;
use App\DocumentIngestion\Domain\Extraction\Exception\ExtractionFailed;
use App\Tests\Integration\DocumentIngestion\Application\DocumentApplicationTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\InvalidArgumentException;
use Symfony\Component\Console\Tester\CommandTester;

final class ReprocessDocumentsCommandTest extends DocumentApplicationTestCase
{
    private const string FAILED = '019b2000-0000-7000-8000-0000000000f2';
    private const string STUCK = '019b2000-0000-7000-8000-0000000000f3';
    private const string RECENT = '019b2000-0000-7000-8000-0000000000f4';
    private const string TECHNICAL_FAILED = '019b2000-0000-7000-8000-0000000000f5';

    private CommandTester $tester;

    protected function setUp(): void
    {
        parent::setUp();
        $application = new Application(self::$kernel ?? throw new \LogicException('Kernel no arrancado.'));
        $this->tester = new CommandTester($application->find('kerno:documents:reprocess'));

        $this->uploadAndIndex();
        $this->failed(self::FAILED, '%PDF-1.7 fallido');
        $this->failed(self::TECHNICAL_FAILED, '%PDF-1.7 técnico', self::TECHNICAL_MANAGER, self::TECHNICAL);
        $this->stuck(self::STUCK, '%PDF-1.7 atascado', '-20 minutes');
        $this->stuck(self::RECENT, '%PDF-1.7 en curso', '-5 minutes');
        $this->events->clear();
    }

    public function testReprocessesFailedDocumentsOfTheActorsDepartments(): void
    {
        $queued = \count($this->queue->messages);

        $status = $this->tester->execute(['--as' => 'jefa.comercial@empresa.es', '--status' => 'failed']);

        self::assertSame(Command::SUCCESS, $status, $this->tester->getDisplay());
        self::assertStringContainsString('1 de 1 documentos en cola', $this->tester->getDisplay());
        self::assertSame('pending', $this->documentStatus(self::FAILED));
        self::assertSame('failed', $this->documentStatus(self::TECHNICAL_FAILED));
        self::assertCount($queued + 1, $this->queue->messages);
        self::assertSame(self::FAILED, $this->queue->last()->documentId);
        self::assertSame(2, $this->queue->last()->generation);

        $event = $this->events->single(DocumentReprocessRequested::class);
        self::assertSame(self::COMMERCIAL_MANAGER, $event->actor->userId);
    }

    public function testClosesStuckDocumentsAsTimeoutAndRequeuesThem(): void
    {
        $status = $this->tester->execute(['--as' => self::COMMERCIAL_MANAGER, '--stuck' => true]);

        self::assertSame(Command::SUCCESS, $status, $this->tester->getDisplay());
        self::assertSame('pending', $this->documentStatus(self::STUCK));
        self::assertSame('extracting', $this->documentStatus(self::RECENT));
        self::assertSame('failed', $this->documentStatus(self::FAILED));

        $failure = $this->events->single(DocumentIngestionFailed::class);
        self::assertSame(self::STUCK, $failure->documentId);
        self::assertSame('timeout', $failure->reason);
        self::assertSame(self::STUCK, $this->events->single(DocumentReprocessRequested::class)->documentId);
    }

    public function testStuckMinutesIsConfigurable(): void
    {
        $this->tester->execute(['--as' => self::COMMERCIAL_MANAGER, '--stuck' => true, '--stuck-minutes' => '3']);

        self::assertSame('pending', $this->documentStatus(self::STUCK));
        self::assertSame('pending', $this->documentStatus(self::RECENT));
    }

    public function testDryRunOnlyLists(): void
    {
        $queued = \count($this->queue->messages);

        $status = $this->tester->execute(['--as' => 'jefa.comercial@empresa.es', '--status' => 'failed', '--dry-run' => true]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertStringContainsString(self::FAILED, $this->tester->getDisplay());
        self::assertStringContainsString('1 documentos se reprocesarían', $this->tester->getDisplay());
        self::assertSame('failed', $this->documentStatus(self::FAILED));
        self::assertCount($queued, $this->queue->messages);
        self::assertSame([], $this->events->all());
    }

    public function testDepartmentFilterAcceptsCodeOrId(): void
    {
        $this->tester->execute(['--as' => 'jefa.comercial@empresa.es', '--status' => 'failed', '--department' => 'comercial', '--dry-run' => true]);
        self::assertStringContainsString(self::FAILED, $this->tester->getDisplay());

        $this->tester->execute(['--as' => 'jefa.comercial@empresa.es', '--status' => 'failed', '--department' => self::COMMERCIAL, '--dry-run' => true]);
        self::assertStringContainsString(self::FAILED, $this->tester->getDisplay());
    }

    public function testNothingToReprocess(): void
    {
        $status = $this->tester->execute(['--as' => 'jefe.tecnico@empresa.es', '--stuck' => true]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertStringContainsString('No hay documentos que reprocesar', $this->tester->getDisplay());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalidInput(): iterable
    {
        yield 'sin --as' => [['--status' => 'failed'], '--as'];
        yield 'sin criterio' => [['--as' => 'jefa.comercial@empresa.es'], '--status=failed o --stuck'];
        yield 'los dos criterios' => [['--as' => 'jefa.comercial@empresa.es', '--status' => 'failed', '--stuck' => true], '--status=failed o --stuck'];
        yield 'estado no admitido' => [['--as' => 'jefa.comercial@empresa.es', '--status' => 'indexed'], 'solo admite "failed"'];
        yield 'minutos no válidos' => [['--as' => 'jefa.comercial@empresa.es', '--stuck' => true, '--stuck-minutes' => '0'], 'al menos 1'];
        yield 'usuario inexistente' => [['--as' => 'nadie@empresa.es', '--status' => 'failed'], 'No existe el usuario'];
        yield 'id mal formado' => [['--as' => 'no-es-un-id', '--status' => 'failed'], 'no es un email ni un id'];
        yield 'sin ROLE_MANAGER' => [['--as' => 'empleado.comercial@empresa.es', '--status' => 'failed'], 'no tiene ROLE_MANAGER'];
        yield 'departamento ajeno' => [['--as' => 'jefa.comercial@empresa.es', '--status' => 'failed', '--department' => 'TECNICO'], 'no pertenece al departamento TECNICO'];
    }

    /**
     * @param array<string, mixed> $input
     */
    #[DataProvider('invalidInput')]
    public function testRejectsInvalidInput(array $input, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        try {
            $this->tester->execute($input);
        } finally {
            self::assertSame('failed', $this->documentStatus(self::FAILED));
            self::assertSame('failed', $this->documentStatus(self::TECHNICAL_FAILED));
        }
    }

    private function failed(string $documentId, string $content, string $actorId = self::COMMERCIAL_MANAGER, string $departmentId = self::COMMERCIAL): void
    {
        $this->upload($content, $actorId, $departmentId, $documentId);
        $this->extractor->failWith(ExtractionFailed::rejected('HTTP 422: archivo cifrado'));
        $this->process($this->queue->last());
        self::assertSame('failed', $this->documentStatus($documentId));
    }

    /**
     * Un worker que murió a mitad de extracción: el documento se queda en
     * extracting sin que nadie lo vuelva a tocar.
     */
    private function stuck(string $documentId, string $content, string $since): void
    {
        $this->upload($content, documentId: $documentId);
        $this->connection->executeStatement(
            "UPDATE documents SET status = 'extracting', processing_started_at = :at, updated_at = :at WHERE id = :id",
            ['at' => (new \DateTimeImmutable(self::NOW.' UTC'))->modify($since)->format('Y-m-d H:i:sP'), 'id' => $documentId],
        );
    }

    private function documentStatus(string $documentId): string
    {
        $status = $this->connection->fetchOne('SELECT status FROM documents WHERE id = ?', [$documentId]);
        \assert(\is_string($status));

        return $status;
    }
}
