<?php

declare(strict_types=1);

namespace App\Tests\Integration\DocumentIngestion\Storage;

use App\DocumentIngestion\Domain\Document\DocumentFormat;
use App\DocumentIngestion\Domain\Document\DocumentId;
use App\DocumentIngestion\Domain\Document\OwningDepartmentId;
use App\DocumentIngestion\Domain\Storage\Exception\InvalidStorageKey;
use App\DocumentIngestion\Domain\Storage\Exception\StoredFileNotFound;
use App\DocumentIngestion\Domain\Storage\StorageKey;
use App\DocumentIngestion\Infrastructure\Storage\LocalDocumentStorage;
use App\DocumentIngestion\Infrastructure\Storage\LocalStorageFailure;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Sobre el disco real, en un directorio temporal propio de cada test.
 */
final class LocalDocumentStorageTest extends TestCase
{
    private const string DEPARTMENT = '0193a5b0-0000-7000-8000-000000000001';
    private const string OTHER_DEPARTMENT = '0193a5b0-0000-7000-8000-000000000002';
    private const string DOCUMENT = '0193a5b0-0000-7000-8000-0000000000d1';

    private string $workDir;
    private string $root;
    private LocalDocumentStorage $storage;

    protected function setUp(): void
    {
        $this->workDir = sys_get_temp_dir().'/kerno-storage-'.bin2hex(random_bytes(6));
        mkdir($this->workDir);
        $this->root = $this->workDir.'/documents';
        $this->storage = new LocalDocumentStorage('documents', $this->workDir);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->workDir);
    }

    public function testStoresTheOriginalWithRestrictedPermissions(): void
    {
        $key = self::original();

        $this->storage->store($key, $this->sourceFile('%PDF-1.7 contenido'));

        $path = $this->root.'/'.$key->value;
        self::assertSame('%PDF-1.7 contenido', file_get_contents($path));
        self::assertSame(0640, fileperms($path) & 0777);
        self::assertSame(0750, fileperms($this->root.'/'.self::DEPARTMENT) & 0777);
        self::assertSame(0750, fileperms($this->root.'/'.self::DEPARTMENT.'/'.self::DOCUMENT) & 0777);
        self::assertTrue($this->storage->exists($key));
        // Sin temporales olvidados junto al original.
        self::assertSame(['original.pdf'], array_values(array_diff((array) scandir(\dirname($path)), ['.', '..'])));
    }

    /**
     * Entorno limpio: ni la raíz ni sus padres existen todavía (como
     * var/storage/documents antes de la primera subida).
     */
    public function testCreatesTheMissingRootAndItsParents(): void
    {
        $storage = new LocalDocumentStorage('var/storage/documents', $this->workDir);
        $root = $this->workDir.'/var/storage/documents';
        self::assertDirectoryDoesNotExist($this->workDir.'/var');
        $key = self::original();

        $storage->store($key, $this->sourceFile('%PDF-1.7 primera subida'));

        self::assertSame('%PDF-1.7 primera subida', file_get_contents($root.'/'.$key->value));
        self::assertSame(0750, fileperms($root) & 0777);
        self::assertSame(0750, fileperms($root.'/'.self::DEPARTMENT) & 0777);
        self::assertTrue($storage->exists($key));
    }

    public function testOpenReadsTheStoredFile(): void
    {
        $key = self::original();
        $this->storage->store($key, $this->sourceFile('contenido'));

        $handle = $this->storage->open($key);

        self::assertSame('contenido', stream_get_contents($handle));
        fclose($handle);
    }

    public function testOpeningAMissingFileFails(): void
    {
        $this->expectException(StoredFileNotFound::class);

        $this->storage->open(self::original());
    }

    public function testArtifactsAreWrittenAndRead(): void
    {
        $key = self::artifact('extraction.json');

        self::assertNull($this->storage->getArtifact($key));

        $this->storage->putArtifact($key, '{"elements":[]}');
        $this->storage->putArtifact($key, '{"elements":[1]}');

        self::assertSame('{"elements":[1]}', $this->storage->getArtifact($key));
        self::assertSame(0640, fileperms($this->root.'/'.$key->value) & 0777);
    }

    public function testTheOriginalCannotBeOverwrittenAsAnArtifact(): void
    {
        $this->expectException(InvalidStorageKey::class);

        $this->storage->putArtifact(self::original(), 'otro contenido');
    }

    public function testDeleteDocumentRemovesOnlyThatDocument(): void
    {
        $this->storage->store(self::original(), $this->sourceFile('a'));
        $this->storage->putArtifact(self::artifact('extraction.json'), '{}');
        $other = StorageKey::forOriginal(new OwningDepartmentId(self::DEPARTMENT), new DocumentId('0193a5b0-0000-7000-8000-0000000000d2'), DocumentFormat::Pdf);
        $this->storage->store($other, $this->sourceFile('b'));

        $this->storage->deleteDocument(new OwningDepartmentId(self::DEPARTMENT), new DocumentId(self::DOCUMENT));
        $this->storage->deleteDocument(new OwningDepartmentId(self::DEPARTMENT), new DocumentId(self::DOCUMENT));

        self::assertFalse($this->storage->exists(self::original()));
        self::assertDirectoryDoesNotExist($this->root.'/'.self::DEPARTMENT.'/'.self::DOCUMENT);
        self::assertTrue($this->storage->exists($other));
    }

    public function testUnreadableSourceFails(): void
    {
        $this->expectException(LocalStorageFailure::class);

        $this->storage->store(self::original(), $this->workDir.'/no-existe.pdf');
    }

    public function testDocumentDirectoryLinkedToAnotherDepartmentIsRejected(): void
    {
        // Un documento del otro departamento, y un enlace plantado en el
        // nuestro con el id del documento apuntando a su carpeta.
        $foreign = StorageKey::forArtifact(new OwningDepartmentId(self::OTHER_DEPARTMENT), new DocumentId(self::DOCUMENT), 'extraction.json');
        $this->storage->putArtifact($foreign, 'secreto');
        mkdir($this->root.'/'.self::DEPARTMENT, 0750);
        symlink($this->root.'/'.self::OTHER_DEPARTMENT.'/'.self::DOCUMENT, $this->root.'/'.self::DEPARTMENT.'/'.self::DOCUMENT);

        foreach ([
            fn () => $this->storage->getArtifact(self::artifact('extraction.json')),
            fn () => $this->storage->exists(self::artifact('extraction.json')),
            fn () => $this->storage->putArtifact(self::artifact('extraction.json'), 'sobrescrito'),
        ] as $operation) {
            try {
                $operation();
                self::fail('Se esperaba LocalStorageFailure.');
            } catch (LocalStorageFailure) {
            }
        }

        self::assertSame('secreto', $this->storage->getArtifact($foreign));
    }

    public function testDepartmentDirectoryLinkedElsewhereIsRejected(): void
    {
        mkdir($this->root, 0750);
        mkdir($this->workDir.'/fuera/'.self::DOCUMENT, 0750, true);
        file_put_contents($this->workDir.'/fuera/'.self::DOCUMENT.'/extraction.json', 'fuera');
        symlink($this->workDir.'/fuera', $this->root.'/'.self::DEPARTMENT);

        $this->expectException(LocalStorageFailure::class);

        $this->storage->getArtifact(self::artifact('extraction.json'));
    }

    public function testFileLinkedOutsideIsRejected(): void
    {
        $this->storage->putArtifact(self::artifact('extraction.json'), '{}');
        file_put_contents($this->workDir.'/secreto.txt', 'secreto');
        symlink($this->workDir.'/secreto.txt', $this->root.'/'.self::DEPARTMENT.'/'.self::DOCUMENT.'/chunks.json');

        try {
            $this->storage->getArtifact(self::artifact('chunks.json'));
            self::fail('Se esperaba LocalStorageFailure al leer.');
        } catch (LocalStorageFailure) {
        }

        $this->expectException(LocalStorageFailure::class);
        $this->storage->putArtifact(self::artifact('chunks.json'), 'sobrescrito');
    }

    public function testDeletingALinkedDocumentDirectoryKeepsTheTarget(): void
    {
        $foreign = StorageKey::forArtifact(new OwningDepartmentId(self::OTHER_DEPARTMENT), new DocumentId(self::DOCUMENT), 'extraction.json');
        $this->storage->putArtifact($foreign, 'secreto');
        mkdir($this->root.'/'.self::DEPARTMENT, 0750);
        symlink($this->root.'/'.self::OTHER_DEPARTMENT.'/'.self::DOCUMENT, $this->root.'/'.self::DEPARTMENT.'/'.self::DOCUMENT);

        try {
            $this->storage->deleteDocument(new OwningDepartmentId(self::DEPARTMENT), new DocumentId(self::DOCUMENT));
        } catch (LocalStorageFailure) {
        }

        self::assertSame('secreto', $this->storage->getArtifact($foreign));
    }

    private static function original(): StorageKey
    {
        return StorageKey::forOriginal(new OwningDepartmentId(self::DEPARTMENT), new DocumentId(self::DOCUMENT), DocumentFormat::Pdf);
    }

    private static function artifact(string $name): StorageKey
    {
        return StorageKey::forArtifact(new OwningDepartmentId(self::DEPARTMENT), new DocumentId(self::DOCUMENT), $name);
    }

    private function sourceFile(string $contents): string
    {
        $path = $this->workDir.'/subida-'.bin2hex(random_bytes(4));
        file_put_contents($path, $contents);

        return $path;
    }
}
