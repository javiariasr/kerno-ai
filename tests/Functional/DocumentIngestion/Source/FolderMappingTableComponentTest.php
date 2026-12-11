<?php

declare(strict_types=1);

namespace App\Tests\Functional\DocumentIngestion\Source;

use App\DocumentIngestion\Application\Source\RequestSourceSync;
use App\DocumentIngestion\Domain\Source\Exception\RemoteSourceUnavailable;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;

final class FolderMappingTableComponentTest extends SourceWebTestCase
{
    public function testTheDetailPanelListsFilesWithIssuesAndTheirReason(): void
    {
        $this->linkFolder();
        $this->put('1Oferta', 'Oferta.pdf', '%PDF-1.7 oferta');
        $this->put('1Copia', 'Oferta (copia).pdf', '%PDF-1.7 oferta');
        $this->put('1Foto', 'Foto.png', 'png', mimeType: 'image/png');
        $this->put('1Roto', 'Roto.pdf', '%PDF-1.7 roto');
        $this->sync();
        $this->connection()->executeStatement("UPDATE tracked_remote_files SET status = 'import_failed', detail = 'HTTP 500 con Bearer ya29.token-filtrado' WHERE external_id = '1Roto'");
        $this->logInAs('carlos@empresa.es');

        $component = $this->liveComponent('FolderMappingTable');
        $crawler = $component->render()->crawler();
        self::assertSame('3 con incidencias', trim($crawler->filter('[data-test=toggle-files]')->text()));
        self::assertCount(0, $crawler->filter('[data-test=files-panel]'));

        $crawler = $component->call('toggle', ['mappingId' => self::MAPPING])->render()->crawler();
        self::assertSame(
            ['Foto.png' => 'skipped_unsupported', 'Oferta (copia).pdf' => 'duplicate', 'Roto.pdf' => 'import_failed'],
            self::files($crawler),
        );
        $panel = $crawler->filter('[data-test=files-panel]')->text();
        self::assertStringContainsString('HTTP 500 con Bearer [oculto]', $panel);
        self::assertStringNotContainsString('ya29.token-filtrado', $panel);

        $crawler = $component->set('filter', 'import_failed')->render()->crawler();
        self::assertSame(['Roto.pdf' => 'import_failed'], self::files($crawler));

        $crawler = $component->set('filter', 'all')->render()->crawler();
        self::assertSame(['Foto.png', 'Oferta (copia).pdf', 'Oferta.pdf', 'Roto.pdf'], array_keys(self::files($crawler)));

        $crawler = $component->call('toggle', ['mappingId' => self::MAPPING])->render()->crawler();
        self::assertCount(0, $crawler->filter('[data-test=files-panel]'));
    }

    public function testTheFilesArePaged(): void
    {
        $this->linkFolder();
        for ($i = 1; $i <= 25; ++$i) {
            $this->put(\sprintf('1Imagen%02d', $i), \sprintf('Imagen %02d.png', $i), 'png'.$i, mimeType: 'image/png');
        }
        $this->sync();
        $this->logInAs('carlos@empresa.es');

        $component = $this->liveComponent('FolderMappingTable', ['expanded' => self::MAPPING]);
        $crawler = $component->render()->crawler();
        self::assertCount(20, $crawler->filter('[data-test=file-row]'));
        self::assertSame('25 archivos · página 1 de 2', $crawler->filter('[data-test=files-total]')->text());

        $crawler = $component->call('goToFilesPage', ['page' => 2])->render()->crawler();
        self::assertSame(['Imagen 21.png', 'Imagen 22.png', 'Imagen 23.png', 'Imagen 24.png', 'Imagen 25.png'], array_keys(self::files($crawler)));
    }

    public function testPollsWhileASyncOrAnImportIsPending(): void
    {
        $this->linkFolder();
        $this->put('1Oferta', 'Oferta.pdf', '%PDF-1.7 oferta');
        $this->logInAs('carlos@empresa.es');

        self::assertNull($this->poll());

        $this->dispatch(new RequestSourceSync(self::MAPPING, '019b0a3c-0000-7000-8000-0000000000f9', 'manual', $this->contextOf(self::CARLOS)));
        self::assertSame('delay(3000)|$render', $this->poll());

        // Escaneado pero con la importación en cola: sigue sondeando.
        $bus = self::getContainer()->get('ingestion.bus');
        \assert($bus instanceof MessageBusInterface);
        $bus->dispatch(array_shift($this->syncQueue->syncs) ?? self::fail('sin escaneo'), [new ReceivedStamp('async_source_sync')]);
        self::assertSame('delay(3000)|$render', $this->poll());

        $this->runSyncs();
        self::assertNull($this->poll());
    }

    /**
     * Pinta el componente de nuevo en cada llamada.
     *
     * @phpstan-impure
     */
    private function poll(): ?string
    {
        return $this->liveComponent('FolderMappingTable')->render()->crawler()->filter('[data-live-name-value=FolderMappingTable]')->attr('data-poll');
    }

    private function sync(): void
    {
        $this->dispatch(new RequestSourceSync(self::MAPPING, '019b0a3c-0000-7000-8000-0000000000f8', 'cli'));
        $this->runSyncs();
    }

    /**
     * @return array<string, string> nombre => estado
     */
    private static function files(Crawler $crawler): array
    {
        $files = [];
        $crawler->filter('[data-test=file-row]')->each(static function (Crawler $row) use (&$files): void {
            $files[trim(str_replace('↗', '', $row->filter('td')->first()->text()))] = (string) $row->attr('data-status');
        });

        return $files;
    }
}
