<?php

declare(strict_types=1);

namespace App\Tests\Functional\KnowledgeRetrieval;

use App\DocumentIngestion\Application\Command\DeleteDocument;
use App\IdentityAccess\Application\Security\SecurityContextProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Crawler;

final class ChatControllerTest extends ChatWebTestCase
{
    #[DataProvider('pages')]
    public function testAnonymousIsRedirectedToLogin(string $method, string $path): void
    {
        $this->client->request($method, $path);

        self::assertRedirectsToLogin($this->client);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function pages(): iterable
    {
        yield 'chat' => ['GET', '/chat'];
        yield 'conversación' => ['GET', '/chat/019b1000-0000-7000-8000-00000000ffff'];
        yield 'borrado' => ['POST', '/chat/019b1000-0000-7000-8000-00000000ffff/delete'];
        yield 'historial' => ['GET', '/chat/_components/ConversationSidebar'];
    }

    public function testNewConversationPage(): void
    {
        $this->logInAs('ana@empresa.es');

        $crawler = $this->client->request('GET', '/chat');

        self::assertResponseIsSuccessful();
        self::assertSame('page', $crawler->filter('[data-test=nav-chat]')->attr('aria-current'));
        self::assertSame('Comercial', $crawler->filter('[data-test=department]')->text());
        self::assertCount(1, $crawler->filter('[data-test=send]'));
        self::assertCount(1, $crawler->filter('[data-test=stop][hidden]'));
        self::assertCount(1, $crawler->filter('.chat-sidebar [data-test=empty]'));
    }

    public function testDepartmentSelectorOffersOnlyOwnDepartments(): void
    {
        $this->addAnaToDir();
        $this->logInAs('ana@empresa.es');

        $options = $this->client->request('GET', '/chat')->filter('select[data-test=department] option');

        self::assertSame(
            ['Todos mis departamentos' => '', 'Comercial' => self::COM, 'Dirección' => self::DIR],
            array_combine($options->each(static fn (Crawler $o): string => $o->text()), $options->each(static fn (Crawler $o): ?string => $o->attr('value'))),
        );
    }

    public function testUserWithoutDepartmentsCannotAsk(): void
    {
        $this->connection()->executeStatement('DELETE FROM user_departments WHERE user_id = ?', [self::ANA]);
        $this->logInAs('ana@empresa.es');

        $crawler = $this->client->request('GET', '/chat');

        self::assertCount(1, $crawler->filter('[data-test=no-departments]'));
        self::assertCount(0, $crawler->filter('[data-test=send]'));
    }

    public function testShowsTheStoredConversation(): void
    {
        $this->logInAs('ana@empresa.es');
        $this->ask("Primera línea\n<b>segunda</b>");
        $id = $this->conversationId();

        $crawler = $this->client->request('GET', '/chat/'.$id);

        self::assertSame("Primera línea\n<b>segunda</b>", $crawler->filter('.chat-thread [data-test=question] p')->text(null, false));
        self::assertCount(1, $crawler->filter('.chat-thread [data-test=answer] button.citation'));
        self::assertSame('1', $crawler->filter('.chat-thread [data-test=source]')->attr('data-citation-source'));
        self::assertSame($id, $crawler->filter('[data-controller=chat-stream]')->attr('data-chat-stream-conversation-id-value'));
        self::assertSame('/chat/'.$id, $crawler->filter('.chat-sidebar a[aria-current=page]')->attr('href'));
    }

    public function testForeignConversationIsNotFoundEvenForAnAdmin(): void
    {
        $this->logInAs('ana@empresa.es');
        $this->ask();
        $id = $this->conversationId();
        $this->client->getCookieJar()->clear();

        foreach (['carlos@empresa.es', 'admin@empresa.es'] as $email) {
            $this->logInAs($email);
            $token = $this->chatToken();
            $this->client->request('GET', '/chat/'.$id);
            self::assertResponseStatusCodeSame(404);
            $this->client->request('POST', '/chat/'.$id.'/delete', ['_token' => $token]);
            self::assertResponseStatusCodeSame(404);
            self::assertSame(0, $this->client->request('GET', '/chat')->filter('[data-test=conversation]')->count());
            $this->client->getCookieJar()->clear();
        }

        self::assertSame(2, $this->messageCount());
    }

    // Estado de las fuentes

    public function testDriveDocumentLinksToDriveAndWarnsIfStale(): void
    {
        $this->logInAs('ana@empresa.es');
        $this->ask();
        $id = $this->conversationId();
        self::assertCount(0, $this->client->request('GET', '/chat/'.$id)->filter('[data-test=source-stale]'));

        $this->connection()->executeStatement("UPDATE documents SET status = 'failed', failure_reason = 'timeout', failure_detail = 'Prueba.' WHERE id = ?", [self::COM_DOCUMENT]);
        self::assertCount(1, $this->client->request('GET', '/chat/'.$id)->filter('[data-test=source-stale]'));

        $this->connection()->executeStatement("UPDATE documents SET source = 'google_drive', external_id = ? WHERE id = ?", ['1aB"/../x', self::COM_DOCUMENT]);
        $this->ask();
        $source = (new Crawler($this->html('done')))->filter('[data-test=source]');
        self::assertSame('Google Drive', $source->filter('[data-test=source-type]')->text());
        self::assertSame('https://drive.google.com/file/d/1aB%22%2F..%2Fx/view', $source->filter('[data-test=source-drive]')->attr('href'));
        self::assertSame('noopener noreferrer', $source->filter('[data-test=source-drive]')->attr('rel'));
        self::assertCount(0, $source->filter('[data-test=source-download]'));
        self::assertCount(1, $source->filter('[data-test=source-stale]'));
    }

    public function testDeletedDocumentHidesTheExcerptAndTheLink(): void
    {
        $this->logInAs('ana@empresa.es');
        $this->ask();
        $contexts = self::getContainer()->get(SecurityContextProvider::class);
        \assert($contexts instanceof SecurityContextProvider);
        $this->dispatch(new DeleteDocument($contexts->forUser(self::CARLOS), self::COM_DOCUMENT));

        $source = $this->client->request('GET', '/chat/'.$this->conversationId())->filter('[data-test=source]');

        self::assertSame('Documento eliminado', $source->filter('[data-test=source-deleted]')->text());
        self::assertCount(0, $source->filter('[data-test=source-excerpt], a'));
        self::assertStringNotContainsString(self::COM_TEXT, (string) $this->client->getResponse()->getContent());
    }

    public function testAnswerFromARevokedDepartmentIsHidden(): void
    {
        $this->logInAs('ana@empresa.es');
        $this->ask();
        $id = $this->conversationId();
        $this->connection()->executeStatement('UPDATE user_departments SET department_id = ? WHERE user_id = ?', [self::DIR, self::ANA]);

        $crawler = $this->client->request('GET', '/chat/'.$id);

        self::assertCount(1, $crawler->filter('[data-test=hidden]'));
        self::assertStringNotContainsString('520 euros', (string) $this->client->getResponse()->getContent());
        self::assertStringNotContainsString('Tarifas 2027', (string) $this->client->getResponse()->getContent());
    }

    // Borrado

    public function testDeleteRequiresAValidToken(): void
    {
        $this->logInAs('ana@empresa.es');
        $this->ask();

        $this->client->request('POST', '/chat/'.$this->conversationId().'/delete', ['_token' => 'falso']);

        self::assertResponseStatusCodeSame(403);
        self::assertSame(2, $this->messageCount());
    }

    public function testDeletesTheConversationAndItsMessages(): void
    {
        $this->logInAs('ana@empresa.es');
        $this->ask();
        $id = $this->conversationId();
        $form = $this->client->request('GET', '/chat/'.$id)->filter('form[action$="/delete"]')->form();

        $this->client->submit($form);

        self::assertResponseRedirects('/chat', 303);
        self::assertSame(0, $this->messageCount());
        self::assertSame(0, $this->connection()->fetchOne('SELECT count(*) FROM chat_citations'));
        $this->client->request('GET', '/chat/'.$id);
        self::assertResponseStatusCodeSame(404);
    }

    public function testDeletingAnotherConversationKeepsTheCurrentOneOpen(): void
    {
        $this->logInAs('ana@empresa.es');
        $this->ask();
        $other = $this->conversationId();
        $this->ask();
        $current = $this->conversationId();
        $form = $this->client->request('GET', '/chat/'.$current)->filter(\sprintf('form[action="/chat/%s/delete"]', $other))->form();

        $this->client->submit($form);

        self::assertResponseRedirects('/chat/'.$current, 303);
    }
}
