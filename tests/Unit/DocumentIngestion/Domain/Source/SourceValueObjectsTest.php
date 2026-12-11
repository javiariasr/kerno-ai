<?php

declare(strict_types=1);

namespace App\Tests\Unit\DocumentIngestion\Domain\Source;

use App\DocumentIngestion\Domain\Document\Document;
use App\DocumentIngestion\Domain\Document\DocumentFormat;
use App\DocumentIngestion\Domain\Document\DocumentSource;
use App\DocumentIngestion\Domain\Document\FileName;
use App\DocumentIngestion\Domain\Source\EncryptedCredentials;
use App\DocumentIngestion\Domain\Source\Exception\InvalidEncryptedCredentials;
use App\DocumentIngestion\Domain\Source\Exception\InvalidRemoteReference;
use App\DocumentIngestion\Domain\Source\Exception\InvalidSyncRun;
use App\DocumentIngestion\Domain\Source\ImportPolicy;
use App\DocumentIngestion\Domain\Source\ImportSkip;
use App\DocumentIngestion\Domain\Source\RemoteFile;
use App\DocumentIngestion\Domain\Source\RemoteFingerprint;
use App\DocumentIngestion\Domain\Source\RemoteFolder;
use App\DocumentIngestion\Domain\Source\RemoteId;
use App\DocumentIngestion\Domain\Source\SourceProvider;
use App\DocumentIngestion\Domain\Source\SyncCounters;
use App\DocumentIngestion\Domain\Source\TrackedFileStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SourceValueObjectsTest extends TestCase
{
    use SourceFixtures;

    public function testRemoteIdAcceptsDriveAndGraphIds(): void
    {
        self::assertSame('1AbC-d_E', (new RemoteId('1AbC-d_E'))->value);
        self::assertSame('b!xYz,01ABC!', (string) new RemoteId('b!xYz,01ABC!'));
        self::assertTrue((new RemoteId('abc'))->equals(new RemoteId('abc')));
        self::assertFalse((new RemoteId('abc'))->equals(new RemoteId('ABC')), 'los ids remotos distinguen mayúsculas');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidRemoteIds(): iterable
    {
        yield 'vacío' => [''];
        yield 'con espacio' => ['abc def'];
        yield 'con salto de línea' => ["abc\n"];
        yield 'no ASCII' => ['carpeta-ñ'];
        yield 'demasiado largo' => [str_repeat('a', 256)];
    }

    #[DataProvider('invalidRemoteIds')]
    public function testRemoteIdRejectsInvalidValues(string $value): void
    {
        $this->expectException(InvalidRemoteReference::class);
        new RemoteId($value);
    }

    public function testFingerprintKinds(): void
    {
        $sha = hash('sha256', 'x');
        self::assertSame('sha256:'.$sha, RemoteFingerprint::sha256(strtoupper($sha))->value);
        self::assertSame('md5:'.md5('x'), RemoteFingerprint::md5(md5('x'))->value);
        self::assertSame('revision:42', (string) RemoteFingerprint::revision('42'));
        self::assertTrue(RemoteFingerprint::fromString('revision:42')->equals(RemoteFingerprint::revision('42')));
        self::assertFalse(RemoteFingerprint::revision('42')->equals(RemoteFingerprint::revision('43')));
    }

    /**
     * @return iterable<string, array{\Closure(): RemoteFingerprint}>
     */
    public static function invalidFingerprints(): iterable
    {
        yield 'sha256 corto' => [static fn () => RemoteFingerprint::sha256('abc')];
        yield 'md5 no hexadecimal' => [static fn () => RemoteFingerprint::md5(str_repeat('z', 32))];
        yield 'revisión vacía' => [static fn () => RemoteFingerprint::revision('')];
        yield 'revisión con espacios' => [static fn () => RemoteFingerprint::revision('1 2')];
        yield 'sin prefijo' => [static fn () => RemoteFingerprint::fromString(md5('x'))];
        yield 'prefijo desconocido' => [static fn () => RemoteFingerprint::fromString('crc32:abcd')];
        yield 'salto de línea final' => [static fn () => RemoteFingerprint::fromString("revision:42\n")];
    }

    /**
     * @param \Closure(): RemoteFingerprint $build
     */
    #[DataProvider('invalidFingerprints')]
    public function testFingerprintRejectsInvalidValues(\Closure $build): void
    {
        $this->expectException(InvalidRemoteReference::class);
        $build();
    }

    public function testEncryptedCredentialsKeepTheKeyVersion(): void
    {
        $credentials = new EncryptedCredentials('v1:'.base64_encode(random_bytes(64)));
        self::assertSame(1, $credentials->keyVersion());
        self::assertSame(12, (new EncryptedCredentials('v12:QUJD'))->keyVersion());
        self::assertTrue($credentials->equals(new EncryptedCredentials($credentials->value)));
        self::assertFalse($credentials->equals(new EncryptedCredentials('v1:QUJD')));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function malformedCredentials(): iterable
    {
        yield 'vacío' => [''];
        yield 'sin versión' => ['QUJD'];
        yield 'versión cero' => ['v0:QUJD'];
        yield 'JSON en claro' => ['{"type":"service_account","private_key":"-----BEGIN PRIVATE KEY-----"}'];
        yield 'sin contenido' => ['v1:'];
        yield 'base64 no válido' => ['v1:abc def'];
        yield 'salto de línea final' => ["v1:QUJD\n"];
    }

    #[DataProvider('malformedCredentials')]
    public function testEncryptedCredentialsRejectMalformedValuesWithoutEchoingThem(string $value): void
    {
        try {
            new EncryptedCredentials($value);
            self::fail('Se esperaba InvalidEncryptedCredentials.');
        } catch (InvalidEncryptedCredentials $e) {
            self::assertStringNotContainsString('private_key', $e->getMessage());
            if ('' !== trim($value)) {
                self::assertStringNotContainsString(trim($value), $e->getMessage());
            }
        }
    }

    public function testRemoteFolderNormalizesItsName(): void
    {
        $folder = new RemoteFolder(new RemoteId('folder1'), "  02_Comercial \t Tarifas ", new RemoteId('drive1'));

        self::assertSame('02_Comercial Tarifas', $folder->name);
        self::assertSame('drive1', $folder->driveId?->value);
        self::assertSame(255, mb_strlen(new RemoteFolder(new RemoteId('f'), str_repeat('ñ', 300))->name));
    }

    public function testRemoteFolderRequiresAName(): void
    {
        $this->expectException(InvalidRemoteReference::class);
        new RemoteFolder(new RemoteId('folder1'), '   ');
    }

    public function testRemoteFileNormalizesTheMimeType(): void
    {
        $file = self::remoteFile(mimeType: ' Application/PDF ');

        self::assertSame('application/pdf', $file->mimeType);
        self::assertSame(DocumentFormat::Pdf, $file->expectedFormat());
        self::assertFalse($file->isExport());
    }

    public function testNativeFileIsExportedToItsFormat(): void
    {
        $file = self::remoteFile(name: 'Tarifas', mimeType: self::GOOGLE_SHEET, sizeBytes: null, checksum: '17', exportFormat: DocumentFormat::Xlsx);

        self::assertTrue($file->isExport());
        self::assertSame(DocumentFormat::Xlsx, $file->expectedFormat());
    }

    /**
     * @return iterable<string, array{\Closure(): RemoteFile}>
     */
    public static function invalidRemoteFiles(): iterable
    {
        yield 'sin tipo' => [static fn () => self::remoteFile(mimeType: ' ')];
        yield 'tipo con espacios' => [static fn () => self::remoteFile(mimeType: 'application/ pdf')];
        yield 'tamaño negativo' => [static fn () => self::remoteFile(sizeBytes: -1)];
        yield 'acceso directo exportable' => [static fn () => self::remoteFile(exportFormat: DocumentFormat::Docx, isShortcut: true)];
    }

    /**
     * @param \Closure(): RemoteFile $build
     */
    #[DataProvider('invalidRemoteFiles')]
    public function testRemoteFileRejectsInvalidMetadata(\Closure $build): void
    {
        $this->expectException(InvalidRemoteReference::class);
        $build();
    }

    public function testImportSkipOnlyAcceptsSkipStatuses(): void
    {
        self::assertSame(TrackedFileStatus::SkippedTooLarge, (new ImportSkip(TrackedFileStatus::SkippedTooLarge, 'grande'))->status);

        $this->expectException(InvalidRemoteReference::class);
        new ImportSkip(TrackedFileStatus::Tracked, 'no');
    }

    /**
     * @return iterable<string, array{RemoteFile, TrackedFileStatus|null}>
     */
    public static function importPolicyCases(): iterable
    {
        yield 'PDF' => [self::remoteFile(), null];
        yield 'DOCX' => [self::remoteFile(name: 'a.docx', mimeType: DocumentFormat::Docx->mimeType()), null];
        yield 'XLSX' => [self::remoteFile(name: 'a.xlsx', mimeType: DocumentFormat::Xlsx->mimeType()), null];
        yield 'PPTX' => [self::remoteFile(name: 'a.pptx', mimeType: DocumentFormat::Pptx->mimeType()), null];
        yield 'Google Sheets exportado' => [self::remoteFile(mimeType: self::GOOGLE_SHEET, sizeBytes: null, checksum: '3', exportFormat: DocumentFormat::Xlsx), null];
        yield 'exactamente 50 MB' => [self::remoteFile(sizeBytes: Document::MAX_SIZE_BYTES), null];
        yield 'imagen' => [self::remoteFile(name: 'foto.png', mimeType: 'image/png'), TrackedFileStatus::SkippedUnsupported];
        yield 'Google Form sin exportación' => [self::remoteFile(mimeType: 'application/vnd.google-apps.form', sizeBytes: null), TrackedFileStatus::SkippedUnsupported];
        yield 'acceso directo' => [self::remoteFile(mimeType: 'application/vnd.google-apps.shortcut', sizeBytes: null, isShortcut: true), TrackedFileStatus::SkippedUnsupported];
        yield 'acceso directo a un PDF' => [self::remoteFile(isShortcut: true), TrackedFileStatus::SkippedUnsupported];
        yield 'vacío' => [self::remoteFile(sizeBytes: 0), TrackedFileStatus::SkippedUnsupported];
        yield 'más de 50 MB' => [self::remoteFile(sizeBytes: Document::MAX_SIZE_BYTES + 1), TrackedFileStatus::SkippedTooLarge];
    }

    #[DataProvider('importPolicyCases')]
    public function testImportPolicy(RemoteFile $file, ?TrackedFileStatus $expected): void
    {
        $skip = ImportPolicy::classify($file);

        self::assertSame($expected, $skip?->status);
        if (null !== $skip) {
            self::assertNotSame('', $skip->detail);
        }
    }

    public function testSyncCountersRejectNegativeValues(): void
    {
        self::assertSame(0, SyncCounters::zero()->seen);
        self::assertSame(3, (new SyncCounters(seen: 5, new: 3))->new);

        $this->expectException(InvalidSyncRun::class);
        new SyncCounters(seen: 1, removed: -1);
    }

    public function testProviderMapsToItsDocumentSource(): void
    {
        self::assertSame(DocumentSource::GoogleDrive, SourceProvider::GoogleDrive->documentSource());
    }

    public function testRemoteFileNameIsSanitizedLikeAnUpload(): void
    {
        self::assertSame('Tarifas.pdf', self::remoteFile(name: "Tarifas\u{0007}.pdf")->name->value);
        self::assertInstanceOf(FileName::class, self::remoteFile()->name);
    }
}
