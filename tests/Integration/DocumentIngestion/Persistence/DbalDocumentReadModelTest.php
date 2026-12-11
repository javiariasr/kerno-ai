<?php

declare(strict_types=1);

namespace App\Tests\Integration\DocumentIngestion\Persistence;

use App\DocumentIngestion\Application\Query\DocumentListCriteria;
use App\DocumentIngestion\Application\Query\DocumentView;
use App\DocumentIngestion\Domain\Document\DocumentStatus;
use App\DocumentIngestion\Domain\Document\FailureReason;
use App\DocumentIngestion\Infrastructure\Persistence\Dbal\DbalDocumentReadModel;
use App\IdentityAccess\Domain\User\Role;

/**
 * Aislamiento departamental (AGENTS.md, secciones 4 y 6.6): un usuario sin
 * el departamento no recibe ningún documento ajeno, tampoco ROLE_ADMIN.
 */
final class DbalDocumentReadModelTest extends DocumentPersistenceTestCase
{
    private const string COMMERCIAL_1 = '019b1000-0000-7000-8000-00000000e001';
    private const string COMMERCIAL_2 = '019b1000-0000-7000-8000-00000000e002';
    private const string COMMERCIAL_DELETED = '019b1000-0000-7000-8000-00000000e003';
    private const string TECHNICAL_1 = '019b1000-0000-7000-8000-00000000e101';

    private DbalDocumentReadModel $readModel;

    protected function setUp(): void
    {
        parent::setUp();
        $this->readModel = new DbalDocumentReadModel($this->connection);

        $this->insertDocument(self::document(self::COMMERCIAL_1, self::COMMERCIAL, 'c1', 'Tarifas 2027.xlsx', self::at('09:00')));

        $failed = self::document(self::COMMERCIAL_2, self::COMMERCIAL, 'c2', 'Propuesta cliente.pdf', self::at('10:00'));
        $failed->startExtraction(self::at('10:01'));
        $failed->fail(FailureReason::ExtractionFailed, 'Archivo dañado.', self::at('10:02'));
        $this->insertDocument($failed);

        $deleted = self::document(self::COMMERCIAL_DELETED, self::COMMERCIAL, 'c3', 'Borrado.pdf', self::at('11:00'));
        $deleted->delete(self::at('11:30'));
        $this->insertDocument($deleted);

        $this->insertDocument(self::document(self::TECHNICAL_1, self::TECHNICAL, 't1', 'Manual técnico.pdf', self::at('12:00')));
    }

    public function testUserOnlySeesDocumentsOfTheirDepartments(): void
    {
        $page = $this->readModel->list(self::context([self::COMMERCIAL]), new DocumentListCriteria());

        self::assertSame([self::COMMERCIAL_2, self::COMMERCIAL_1], self::ids($page->items), 'más recientes primero y sin el borrado');
        self::assertSame(2, $page->total);
        self::assertNull($this->readModel->byId(self::context([self::COMMERCIAL]), self::TECHNICAL_1));
    }

    public function testMemberOfBothDepartmentsSeesBoth(): void
    {
        $page = $this->readModel->list(self::context([self::COMMERCIAL, self::TECHNICAL]), new DocumentListCriteria());

        self::assertSame([self::TECHNICAL_1, self::COMMERCIAL_2, self::COMMERCIAL_1], self::ids($page->items));
    }

    public function testAdminWithoutDepartmentsSeesNothing(): void
    {
        $admin = self::context([], Role::Admin);

        $page = $this->readModel->list($admin, new DocumentListCriteria());

        self::assertSame([], $page->items);
        self::assertSame(0, $page->total);
        self::assertNull($this->readModel->byId($admin, self::COMMERCIAL_1));
    }

    public function testAdminRoleDoesNotWidenItsDepartments(): void
    {
        $admin = self::context([self::TECHNICAL], Role::Admin);

        self::assertSame([self::TECHNICAL_1], self::ids($this->readModel->list($admin, new DocumentListCriteria())->items));
        self::assertNull($this->readModel->byId($admin, self::COMMERCIAL_1));
    }

    public function testDepartmentFilterCannotReachAnUnauthorizedDepartment(): void
    {
        $page = $this->readModel->list(self::context([self::COMMERCIAL]), new DocumentListCriteria(departmentId: self::TECHNICAL));

        self::assertSame([], $page->items);
        self::assertSame(0, $page->total);
    }

    public function testDepartmentFilterNarrowsTheAuthorizedOnes(): void
    {
        $page = $this->readModel->list(self::context([self::COMMERCIAL, self::TECHNICAL]), new DocumentListCriteria(departmentId: strtoupper(self::TECHNICAL)));

        self::assertSame([self::TECHNICAL_1], self::ids($page->items));
    }

    public function testInvalidDepartmentFilterReturnsNothing(): void
    {
        self::assertSame(0, $this->readModel->list(self::context([self::COMMERCIAL]), new DocumentListCriteria(departmentId: 'comercial'))->total);
        self::assertSame(0, $this->readModel->list(self::context([self::COMMERCIAL]), new DocumentListCriteria(departmentId: self::COMMERCIAL."\n"))->total);
    }

    public function testDeletedDocumentsAreNeverReturned(): void
    {
        $context = self::context([self::COMMERCIAL]);

        self::assertNull($this->readModel->byId($context, self::COMMERCIAL_DELETED));
        self::assertSame(0, $this->readModel->list($context, new DocumentListCriteria(status: 'deleted', text: 'Borrado'))->total, 'el filtro por estado no permite pedir borrados');
    }

    public function testStatusAndTextFilters(): void
    {
        $context = self::context([self::COMMERCIAL, self::TECHNICAL]);

        self::assertSame([self::COMMERCIAL_2], self::ids($this->readModel->list($context, new DocumentListCriteria(status: 'failed'))->items));
        self::assertSame([self::COMMERCIAL_1], self::ids($this->readModel->list($context, new DocumentListCriteria(text: 'tarifas'))->items));
        self::assertSame([], $this->readModel->list($context, new DocumentListCriteria(text: '%'))->items, 'los comodines de LIKE se buscan como texto');
        self::assertSame(3, $this->readModel->list($context, new DocumentListCriteria(status: 'inventado'))->total, 'un estado desconocido se ignora');
    }

    public function testPagination(): void
    {
        $page = $this->readModel->list(self::context([self::COMMERCIAL, self::TECHNICAL]), new DocumentListCriteria(page: 2, perPage: 2));

        self::assertSame([self::COMMERCIAL_1], self::ids($page->items));
        self::assertSame(3, $page->total);
        self::assertSame(2, $page->pageCount());
    }

    public function testViewCarriesStatusFailureAndNames(): void
    {
        $view = $this->readModel->byId(self::context([self::COMMERCIAL]), strtoupper(self::COMMERCIAL_2));

        self::assertNotNull($view);
        self::assertSame(self::COMMERCIAL_2, $view->id);
        self::assertSame(self::COMMERCIAL, $view->departmentId);
        self::assertSame('COMERCIAL', $view->departmentCode);
        self::assertSame('Comercial', $view->departmentName);
        self::assertSame('Propuesta cliente.pdf', $view->fileName);
        self::assertSame('pdf', $view->format);
        self::assertSame(2, $view->sizeBytes);
        self::assertSame(DocumentStatus::Failed, $view->status);
        self::assertSame('extraction_failed', $view->failureReason);
        self::assertSame('Archivo dañado.', $view->failureDetail);
        self::assertSame(1, $view->attempts);
        self::assertSame(1, $view->generation);
        self::assertSame(self::UPLOADER, $view->uploadedBy);
        self::assertSame('Usuario de prueba', $view->uploaderName);
        self::assertEquals(self::at('10:00'), $view->uploadedAt);
        self::assertEquals(self::at('10:02'), $view->updatedAt);
        self::assertNull($view->lastIndexedAt);
        self::assertFalse($view->isInProgress());
    }

    public function testPageReportsDocumentsInProgress(): void
    {
        $context = self::context([self::COMMERCIAL]);

        self::assertTrue($this->readModel->list($context, new DocumentListCriteria())->hasInProgress());
        self::assertFalse($this->readModel->list($context, new DocumentListCriteria(status: 'failed'))->hasInProgress());
    }

    public function testMalformedIdReturnsNull(): void
    {
        self::assertNull($this->readModel->byId(self::context([self::COMMERCIAL]), "x' OR '1'='1"));
    }

    /**
     * @param list<DocumentView> $items
     *
     * @return list<string>
     */
    private static function ids(array $items): array
    {
        return array_map(static fn (DocumentView $view): string => $view->id, $items);
    }

    private static function at(string $time): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-12-11 '.$time.':00', new \DateTimeZone('UTC'));
    }
}
