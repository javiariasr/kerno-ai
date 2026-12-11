<?php

declare(strict_types=1);

namespace App\Tests\Functional\DocumentIngestion;

use App\DocumentIngestion\Application\Command\MarkDocumentFailed;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;

final class DocumentTableComponentTest extends DocumentWebTestCase
{
    private const string PENDING = '019b0a3c-0000-7000-8000-0000000000f3';

    public function testPollsOnlyWhileAVisibleDocumentIsInProgress(): void
    {
        $this->logInAs('carlos@empresa.es');

        $root = $this->root($this->liveComponent('DocumentTable')->render()->crawler());
        self::assertNull($root->attr('data-poll'));
        self::assertStringStartsWith('/documents/_components/DocumentTable', (string) $root->attr('data-live-url-value'));

        $this->seedDocument(self::CARLOS, self::COM, self::PENDING, 'Contrato marco.pdf', '%PDF-1.7 contrato');
        $component = $this->liveComponent('DocumentTable');
        self::assertSame('delay(3000)|$render', $this->root($component->render()->crawler())->attr('data-poll'));

        // Filtrado a los indexados, el pendiente no se ve y no hace falta sondear.
        $component->set('status', 'indexed');
        self::assertNull($this->root($component->render()->crawler())->attr('data-poll'));
        $component->set('status', '');

        $this->index(self::PENDING);
        $crawler = $component->refresh()->render()->crawler();
        self::assertNull($this->root($crawler)->attr('data-poll'));
        self::assertSame(['indexed', 'indexed'], $crawler->filter('[data-test=document-row]')->each(static fn (Crawler $r): ?string => $r->attr('data-status')));
    }

    public function testFailedDocumentsDoNotPoll(): void
    {
        $this->seedDocument(self::CARLOS, self::COM, self::PENDING, 'Contrato marco.pdf', '%PDF-1.7 contrato');
        $bus = self::getContainer()->get('ingestion.bus');
        \assert($bus instanceof MessageBusInterface);
        $bus->dispatch(new MarkDocumentFailed(self::PENDING, self::CARLOS, 1, 'timeout', 'Prueba.'));
        $this->logInAs('carlos@empresa.es');

        $crawler = $this->liveComponent('DocumentTable')->render()->crawler();

        self::assertNull($this->root($crawler)->attr('data-poll'));
        self::assertCount(1, $crawler->filter('[data-test=document-row][data-status=failed]'));
    }

    public function testForeignDepartmentFilterIsIgnored(): void
    {
        $this->logInAs('carlos@empresa.es');

        $crawler = $this->liveComponent('DocumentTable', ['departmentId' => self::DIR])->render()->crawler();

        self::assertCount(1, $crawler->filter('[data-test=document-row]'));
        self::assertStringContainsString('Tarifas 2027.pdf', $crawler->filter('[data-test=document-row]')->text());
        self::assertStringNotContainsString('Plan estratégico', $crawler->text());
    }

    public function testStatusFilterWithoutMatchesShowsEmptyState(): void
    {
        $this->logInAs('carlos@empresa.es');

        $crawler = $this->liveComponent('DocumentTable', ['status' => 'failed'])->render()->crawler();

        self::assertCount(1, $crawler->filter('[data-test=empty]'));
    }

    public function testComponentRouteRequiresLogin(): void
    {
        $this->client->request('GET', '/documents/_components/DocumentTable');

        self::assertRedirectsToLogin($this->client);
    }

    private function root(Crawler $crawler): Crawler
    {
        return $crawler->filter('[data-controller~=live]')->first();
    }
}
