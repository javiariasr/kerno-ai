<?php

declare(strict_types=1);

namespace App\Tests\Integration\DocumentIngestion\Persistence;

use App\DocumentIngestion\Domain\Chunking\Chunk;
use App\DocumentIngestion\Domain\Document\ContentHash;
use App\DocumentIngestion\Domain\Document\Document;
use App\DocumentIngestion\Domain\Document\DocumentFormat;
use App\DocumentIngestion\Domain\Document\DocumentId;
use App\DocumentIngestion\Domain\Document\FileName;
use App\DocumentIngestion\Domain\Document\OwningDepartmentId;
use App\DocumentIngestion\Domain\Document\UploaderId;
use App\DocumentIngestion\Domain\Embedding\Embedding;
use App\DocumentIngestion\Domain\Index\IndexedChunk;
use App\DocumentIngestion\Domain\Storage\StorageKey;
use App\IdentityAccess\Application\Security\SecurityContext;
use App\IdentityAccess\Domain\User\Role;
use App\Tests\Integration\IdentityAccess\IdentityAccessKernelTestCase;
use Doctrine\DBAL\Exception\DriverException;

/**
 * Dos departamentos (comercial y técnico) y un usuario que pertenece a los
 * dos y sube los documentos. DAMA deshace todo al terminar cada test.
 */
abstract class DocumentPersistenceTestCase extends IdentityAccessKernelTestCase
{
    protected const string COMMERCIAL = '019b1000-0000-7000-8000-0000000000d1';
    protected const string TECHNICAL = '019b1000-0000-7000-8000-0000000000d2';
    protected const string UPLOADER = '019b1000-0000-7000-8000-0000000000b1';
    protected const int DIMENSIONS = 768;

    protected function setUp(): void
    {
        parent::setUp();

        $commercial = self::department(self::COMMERCIAL, 'COMERCIAL', 'Comercial');
        $technical = self::department(self::TECHNICAL, 'TECNICO', 'Técnico');
        $this->entityManager->persist($commercial);
        $this->entityManager->persist($technical);
        $this->entityManager->persist(self::user(self::UPLOADER, 'ana@empresa.es', [$commercial, $technical]));
        $this->flushAndClear();
    }

    protected static function document(string $id, string $departmentId, string $content, string $fileName = 'Tarifas.pdf', ?\DateTimeImmutable $at = null): Document
    {
        $documentId = new DocumentId($id);
        $department = new OwningDepartmentId($departmentId);

        return Document::upload(
            $documentId,
            $department,
            new UploaderId(self::UPLOADER),
            new FileName($fileName),
            DocumentFormat::Pdf,
            \strlen($content),
            new ContentHash(hash('sha256', $content)),
            StorageKey::forOriginal($department, $documentId, DocumentFormat::Pdf),
            $at ?? self::t0(),
        );
    }

    protected function insertDocument(Document $document): void
    {
        $this->entityManager->persist($document);
        $this->flushAndClear();
    }

    /**
     * @param list<string>|null $sectionPath
     */
    protected static function indexed(int $index, string $content, ?array $sectionPath = null, ?int $page = 1, int $seed = 1): IndexedChunk
    {
        return new IndexedChunk(
            new Chunk($index, $content, $content, 10, $page, $page, $sectionPath ?? []),
            new Embedding(self::vector($seed + $index), self::DIMENSIONS),
        );
    }

    /**
     * Vector determinista y no nulo.
     *
     * @return list<float>
     */
    protected static function vector(int $seed): array
    {
        return array_map(static fn (int $i): float => round(sin($seed * 0.7 + $i), 6), range(0, self::DIMENSIONS - 1));
    }

    /**
     * @param list<string> $departmentIds
     */
    protected static function context(array $departmentIds, Role $role = Role::User): SecurityContext
    {
        return SecurityContext::create(self::UPLOADER, 'ana@empresa.es', $role, $departmentIds);
    }

    /**
     * DBAL no tiene excepción propia para un CHECK (SQLSTATE 23514): se
     * comprueba el código y el nombre de la restricción.
     */
    protected function assertCheckViolation(string $constraint, \Closure $operation): void
    {
        try {
            $operation();
        } catch (DriverException $e) {
            self::assertSame('23514', $e->getSQLState());
            self::assertStringContainsString('"'.$constraint.'"', $e->getMessage());

            return;
        }

        self::fail(\sprintf('Se esperaba la violación de %s.', $constraint));
    }

    protected function fetchInt(string $sql, mixed ...$params): int
    {
        $value = $this->connection->fetchOne($sql, array_values($params));
        \assert(\is_int($value));

        return $value;
    }
}
