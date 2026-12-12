<?php

declare(strict_types=1);

namespace App\Tests\Functional\KnowledgeRetrieval;

use Symfony\Component\DomCrawler\Crawler;

final class ConversationSidebarTest extends ChatWebTestCase
{
    public function testSearchesInTheTitlesOfTheUser(): void
    {
        $this->logInAs('carlos@empresa.es');
        $this->ask('Garantía de la bomba (Carlos)');
        $this->client->getCookieJar()->clear();
        $this->logInAs('ana@empresa.es');
        $this->ask('¿Cuál es la garantía?');
        $this->ask('Tarifas al 100%');

        self::assertCount(2, $this->titles(''));
        self::assertSame(['¿Cuál es la garantía?'], $this->titles('GARANTIA'));
        self::assertSame(['Tarifas al 100%'], $this->titles('%'));
        self::assertSame([], $this->titles('Carlos'));
    }

    public function testPaginates(): void
    {
        $this->logInAs('ana@empresa.es');
        $this->connection()->executeStatement(<<<'SQL'
            INSERT INTO chat_conversations (id, user_id, title, created_at, updated_at)
            SELECT gen_random_uuid(), :user, 'Conversación ' || n, now(), now() FROM generate_series(1, 31) n
            SQL, ['user' => self::ANA]);

        $component = $this->liveComponent('ConversationSidebar');
        self::assertCount(30, $component->render()->crawler()->filter('[data-test=conversation]'));
        self::assertCount(1, $component->call('goToPage', ['page' => 2])->render()->crawler()->filter('[data-test=conversation]'));
        self::assertCount(0, $component->set('query', 'nada')->render()->crawler()->filter('[data-test=conversation]'));
    }

    /**
     * @return list<string>
     */
    private function titles(string $query): array
    {
        return $this->liveComponent('ConversationSidebar', ['query' => $query])->render()->crawler()
            ->filter('[data-test=conversation] > a')->each(static fn (Crawler $a): string => $a->text());
    }
}
