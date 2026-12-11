<?php

declare(strict_types=1);

namespace App\Tests\Integration\DocumentIngestion\Application;

use App\DocumentIngestion\Application\Query\DocumentListCriteria;
use App\DocumentIngestion\Application\Query\DocumentView;
use App\DocumentIngestion\Application\Query\ListDocuments;
use App\DocumentIngestion\Domain\Document\Exception\DocumentNotFound;

final class DocumentQueriesTest extends DocumentApplicationTestCase
{
    private const string TECHNICAL_DOCUMENT = '019b2000-0000-7000-8000-0000000000f2';

    protected function setUp(): void
    {
        parent::setUp();

        $this->upload('propuesta comercial');
        $this->upload('manual técnico', actorId: self::TECHNICAL_MANAGER, departmentId: self::TECHNICAL, documentId: self::TECHNICAL_DOCUMENT, fileName: 'Manual.pdf');
    }

    public function testEachUserListsOnlyTheirDepartments(): void
    {
        self::assertSame([self::DOCUMENT], $this->listedIds(self::COMMERCIAL_EMPLOYEE));
        self::assertSame([self::TECHNICAL_DOCUMENT], $this->listedIds(self::TECHNICAL_MANAGER));
    }

    public function testFilteringByAForeignDepartmentReturnsNothing(): void
    {
        self::assertSame([], $this->listedIds(self::COMMERCIAL_EMPLOYEE, new DocumentListCriteria(departmentId: self::TECHNICAL)));
    }

    public function testEmployeeCanReadADocumentOfTheirDepartment(): void
    {
        self::assertSame('Propuesta 2027.pdf', $this->view(self::DOCUMENT, self::COMMERCIAL_EMPLOYEE)->fileName);
    }

    public function testDocumentOfAnotherDepartmentIsNotFound(): void
    {
        $this->expectException(DocumentNotFound::class);

        $this->view(self::TECHNICAL_DOCUMENT, self::COMMERCIAL_MANAGER);
    }

    /**
     * @return list<string>
     */
    private function listedIds(string $actorId, ?DocumentListCriteria $criteria = null): array
    {
        $page = $this->ask(new ListDocuments($this->contextOf($actorId), $criteria ?? new DocumentListCriteria()));

        return array_map(static fn (DocumentView $view): string => $view->id, $page->items);
    }
}
