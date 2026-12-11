<?php

declare(strict_types=1);

namespace App\Tests\Integration\DocumentIngestion\Console;

use App\DocumentIngestion\Infrastructure\Scheduler\DocumentSyncSchedule;
use App\DocumentIngestion\Infrastructure\Scheduler\SchedulerHeartbeat;
use App\Tests\Integration\DocumentIngestion\Application\Source\SourceApplicationTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\InvalidArgumentException;
use Symfony\Component\Console\Tester\CommandTester;

final class SyncDocumentsCommandTest extends SourceApplicationTestCase
{
    private CommandTester $tester;

    protected function setUp(): void
    {
        parent::setUp();
        $application = new Application(self::$kernel ?? throw new \LogicException('Kernel no arrancado.'));
        $this->tester = new CommandTester($application->find('kerno:documents:sync'));
    }

    public function testWithoutOptionsQueuesTheDueMappingsAsCli(): void
    {
        $this->tester->execute([]);

        $this->tester->assertCommandIsSuccessful();
        self::assertStringContainsString('En cola: '.self::MAPPING, $this->tester->getDisplay());
        self::assertCount(1, $this->syncQueue->syncs);
        $run = $this->syncRun($this->syncQueue->syncs[0]->syncRunId);
        self::assertSame('cli', $run['trigger_type']);
        self::assertNull($run['requested_by'], 'actúa en nombre del propietario, sin solicitante');
    }

    public function testAllSkipsMappingsThatAreNotDue(): void
    {
        $this->sync();

        $this->tester->execute(['--all' => true]);

        $this->tester->assertCommandIsSuccessful();
        self::assertStringContainsString('No hay vinculaciones vencidas', $this->tester->getDisplay());
        self::assertSame([], $this->syncQueue->syncs);

        Clock::get()->sleep(450);
        $this->tester->execute(['--all' => true]);
        self::assertCount(1, $this->syncQueue->syncs, 'vencida a medio intervalo (DRIVE_SYNC_INTERVAL=900)');
    }

    public function testBindingQueuesThatMappingEvenIfItIsNotDue(): void
    {
        $this->sync();

        $this->tester->execute(['--binding' => self::MAPPING]);

        $this->tester->assertCommandIsSuccessful();
        self::assertCount(1, $this->syncQueue->syncs);
    }

    public function testBindingReportsAMappingThatCannotBeSynced(): void
    {
        $this->tester->execute(['--binding' => '019b2000-0000-7000-8000-00000000ffff']);

        self::assertSame(Command::FAILURE, $this->tester->getStatusCode());
        self::assertStringContainsString('No existe la vinculación', $this->tester->getDisplay());
    }

    public function testRejectsAMalformedBindingId(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->tester->execute(['--binding' => "x' OR 1=1"]);
    }

    public function testRejectsBindingAndAllTogether(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->tester->execute(['--binding' => self::MAPPING, '--all' => true]);
    }

    public function testNowScansAndImportsInTheSameProcess(): void
    {
        $this->put('1Oferta', 'Oferta.pdf', self::pdf('oferta'));
        $this->put('1Tarifas', 'Tarifas.pdf', self::pdf('tarifas'), self::FOLDER.'/2027');

        $this->tester->execute(['--binding' => self::MAPPING, '--now' => true]);

        $this->tester->assertCommandIsSuccessful();
        self::assertSame([], $this->syncQueue->syncs, 'nada pasa por la cola');
        self::assertSame([], $this->syncQueue->imports);
        self::assertNotNull($this->documentOf('1Oferta'));
        self::assertNotNull($this->documentOf('1Tarifas'));
        $display = $this->tester->getDisplay();
        self::assertStringContainsString('Escaneos: 1. Importaciones: 2. Con error: 0.', $display);
        self::assertStringContainsString('succeeded', $display);
        self::assertStringContainsString('2/2/0/0', $display);
        self::assertCount(2, $this->queue->messages, 'el procesamiento sigue en el worker');
    }

    public function testNowReportsFailedImportsAndLeavesThemPending(): void
    {
        $this->put('1Oferta', 'Oferta.pdf', self::pdf('oferta'));
        $this->remote->failDownload('1Oferta', \App\DocumentIngestion\Domain\Source\Exception\RemoteSourceUnavailable::because('HTTP 503 con token ya29.secreto'));

        $this->tester->execute(['--now' => true]);

        self::assertSame(Command::FAILURE, $this->tester->getStatusCode());
        $display = $this->tester->getDisplay();
        self::assertStringContainsString('HTTP 503', $display);
        self::assertStringNotContainsString('ya29.secreto', $display);
        self::assertSame('pending', $this->trackedStatus('1Oferta'));
    }

    public function testStatusShowsTheHeartbeatConnectionsAndLatestRuns(): void
    {
        $this->sync();
        $heartbeat = self::getContainer()->get(SchedulerHeartbeat::class);
        \assert($heartbeat instanceof SchedulerHeartbeat);
        $heartbeat->record(DocumentSyncSchedule::NAME, Clock::get()->now(), 900);

        $this->tester->execute(['--status' => true]);

        $this->tester->assertCommandIsSuccessful();
        $display = $this->tester->getDisplay();
        self::assertStringContainsString('document_sync', $display);
        self::assertStringContainsString('activo', $display);
        self::assertStringContainsString('Drive de la empresa', $display);
        self::assertStringContainsString('kerno-sync@kerno.iam.gserviceaccount.com', $display);
        self::assertStringContainsString('Comercial - Ofertas', $display);
        self::assertStringContainsString('COMERCIAL', $display);
        self::assertStringContainsString('succeeded', $display);
        self::assertStringNotContainsString(self::ENCRYPTED, $display);
    }

    public function testStatusWithoutHeartbeatSaysSo(): void
    {
        $this->tester->execute(['--status' => true]);

        self::assertStringContainsString('sin latido', $this->tester->getDisplay());
    }

    public function testStatusDoesNotCombineWithOtherOptions(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->tester->execute(['--status' => true, '--now' => true]);
    }
}
