<?php

declare(strict_types=1);

namespace App\Tests\Functional\DocumentIngestion;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Carlos ve 203 documentos de COM: los 202 «Lote» de este test y Tarifas
 * 2027.pdf. Del más reciente al más antiguo, el primero es Lote 001.
 */
final class DocumentPaginationTest extends DocumentWebTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Copias en SQL: subir 202 archivos uno a uno tardaría demasiado.
        $this->connection()->executeStatement(<<<'SQL'
            INSERT INTO documents (id, department_id, source, original_filename, format, size_bytes, content_hash_sha256,
                                   storage_key, uploaded_by, uploaded_at, status, failure_reason, attempts, generation, chunk_count, updated_at)
            SELECT gen_random_uuid(), department_id, source, 'Lote ' || lpad(n::text, 3, '0') || '.pdf', format, size_bytes, encode(sha256(n::text::bytea), 'hex'),
                   storage_key || n, uploaded_by, now() + interval '1 day' - n * interval '1 minute',
                   CASE WHEN n % 2 = 0 THEN 'failed' ELSE 'indexed' END, CASE WHEN n % 2 = 0 THEN 'timeout' END, attempts, generation, chunk_count, updated_at
            FROM documents, generate_series(1, 202) n WHERE id = ?
            SQL, [self::COM_DOCUMENT]);
        $this->logInAs('carlos@empresa.es');
    }

    public function testOpensAnyPageFromItsUrl(): void
    {
        $page = $this->open(['page' => 5]);

        self::assertSame('203 documentos · página 5 de 9', $page->filter('[data-test=total]')->text());
        self::assertSame('Lote 101.pdf', self::firstRow($page));
        self::assertSame('5', $page->filter('[data-test=page][aria-current=page]')->text());
        self::assertSame(['1', '2', '3', '4', '5', '6', '7', '8', '9'], $page->filter('[data-test=page]')->each(static fn (Crawler $link): string => $link->text()));
        foreach (['first' => 1, 'previous' => 4, 'next' => 6, 'last' => 9] as $link => $target) {
            self::assertSame($target, self::target($page->filter("[data-test=page-$link]")), $link);
        }
    }

    public function testEveryLinkWorksWithoutJavaScript(): void
    {
        $page = $this->open();
        self::assertCount(0, $page->filter('[data-test=page-first], [data-test=page-previous]'));

        $page = $this->client->click($page->filter('[data-test=page-last]')->link());

        self::assertSame('Tarifas 2027.pdf', self::firstRow($page, 'last'));
        self::assertCount(0, $page->filter('[data-test=page-next], [data-test=page-last]'));
        self::assertSame('Lote 151.pdf', self::firstRow($this->client->click($page->filter('[data-test=page]')->eq(1)->link())));
    }

    public function testFiltersSurviveThePageChange(): void
    {
        $page = $this->open(['q' => 'Lote', 'status' => 'failed', 'department' => self::COM, 'per_page' => 50]);
        self::assertSame('101 documentos · página 1 de 3', $page->filter('[data-test=total]')->text());

        $page = $this->client->click($page->filter('[data-test=page-next]')->link());

        self::assertSame('101 documentos · página 2 de 3', $page->filter('[data-test=total]')->text());
        self::assertSame('Lote 102.pdf', self::firstRow($page));
        self::assertSame(['failed'], array_values(array_unique($page->filter('[data-test=document-row]')->each(static fn (Crawler $row): ?string => $row->attr('data-status')))));
        self::assertSame('Lote', $page->filter('input[type=search]')->attr('value'));
        self::assertSame('failed', $page->filter('select[data-model=status] option[selected]')->attr('value'));
        self::assertSame('50', $page->filter('select[data-model=perPage] option[selected]')->attr('value'));
    }

    public function testChangingAFilterGoesBackToTheFirstPage(): void
    {
        $component = $this->liveComponent('DocumentTable', ['page' => 5]);

        $component->set('status', 'failed');

        self::assertSame('101 documentos · página 1 de 5', $component->render()->crawler()->filter('[data-test=total]')->text());
    }

    public function testJumpsToAPage(): void
    {
        $component = $this->liveComponent('DocumentTable');

        $page = $component->set('page', 7)->render()->crawler();
        self::assertSame('Lote 151.pdf', self::firstRow($page));
        self::assertSame(['7', '1', '9'], $page->filter('[data-test=go-to-page]')->extract(['value', 'min', 'max'])[0]);

        $page = $component->call('goToPage', ['page' => 2])->render()->crawler();
        self::assertSame('Lote 026.pdf', self::firstRow($page));
    }

    /**
     * Al cambiar el tamaño se sigue viendo el primer documento que se veía.
     */
    public function testChangingThePageSizeKeepsThePosition(): void
    {
        $component = $this->liveComponent('DocumentTable', ['page' => 5]);
        self::assertSame('Lote 101.pdf', self::firstRow($component->render()->crawler()));

        $page = $component->set('perPage', 100)->render()->crawler();

        self::assertSame('203 documentos · página 2 de 3', $page->filter('[data-test=total]')->text());
        self::assertSame('Lote 101.pdf', self::firstRow($page));
        self::assertCount(100, $page->filter('[data-test=document-row]'));
    }

    #[DataProvider('outOfRange')]
    public function testOutOfRangeShowsTheNearestPage(string $page, int $shown): void
    {
        $crawler = $this->open(['page' => $page]);

        self::assertSame(\sprintf('203 documentos · página %d de 9', $shown), $crawler->filter('[data-test=total]')->text());
        self::assertGreaterThan(0, $crawler->filter('[data-test=document-row]')->count());
        self::assertSame((string) $shown, $crawler->filter('[data-test=go-to-page]')->attr('value'));
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function outOfRange(): iterable
    {
        yield 'más allá de la última' => ['999', 9];
        yield 'enorme' => ['9223372036854775807', 9];
        yield 'cero' => ['0', 1];
        yield 'negativa' => ['-3', 1];
        yield 'texto' => ['abc', 1];
        yield 'vacía' => ['', 1];
    }

    public function testUnknownPageSizeUsesTheDefault(): void
    {
        foreach (['7', '100000', 'abc'] as $size) {
            self::assertCount(25, $this->open(['per_page' => $size])->filter('[data-test=document-row]'));
        }
    }

    public function testASinglePageHasNoNavigation(): void
    {
        $page = $this->open(['q' => 'Tarifas']);

        self::assertSame('1 documento', $page->filter('[data-test=total]')->text());
        self::assertCount(0, $page->filter('[data-test=page], [data-test=page-next], [data-test=go-to-page]'));
    }

    public function testTheDocumentReturnsToTheSamePlaceInTheList(): void
    {
        $state = ['q' => 'Lote', 'status' => 'failed', 'page' => '3', 'per_page' => '25'];
        $list = $this->open($state);
        $first = self::firstRow($list);

        $document = $this->client->click($list->filter('[data-test=document-row] a')->link());
        self::assertSame($first, $document->filter('[data-test=file-name]')->text());
        $back = $this->client->click($document->filter('[data-test=back]')->link());
        self::assertSame($first, self::firstRow($back));
        self::assertSame('101 documentos · página 3 de 5', $back->filter('[data-test=total]')->text());

        // También después de borrarlo.
        $this->client->click($list->filter('[data-test=document-row] a')->link());
        $this->client->submit($this->client->getCrawler()->filter('form[action*="/delete"]')->form());
        $after = $this->client->followRedirect();
        self::assertSame('100 documentos · página 3 de 4', $after->filter('[data-test=total]')->text());
        self::assertNotSame($first, self::firstRow($after));
    }

    public function testTheDocumentIgnoresOtherParameters(): void
    {
        $page = $this->client->request('GET', '/documents/'.self::COM_DOCUMENT.'?q[]=x&page=2&otro=1');

        self::assertSame('/documents?page=2', $page->filter('[data-test=back]')->attr('href'));
    }

    /**
     * @param array<string, string|int> $query
     */
    private function open(array $query = []): Crawler
    {
        $crawler = $this->client->request('GET', '/documents', $query);
        self::assertResponseIsSuccessful();

        return $crawler;
    }

    private static function firstRow(Crawler $page, string $which = 'first'): string
    {
        $rows = $page->filter('[data-test=document-row] a:not([data-test])');

        return ('last' === $which ? $rows->last() : $rows->first())->text();
    }

    private static function target(Crawler $link): int
    {
        parse_str((string) parse_url((string) $link->attr('href'), \PHP_URL_QUERY), $query);
        $target = (int) $link->attr('data-live-page-param');
        self::assertSame((string) $target, $query['page'] ?? '1');

        return $target;
    }
}
