<?php

declare(strict_types=1);

namespace App\Tests\Unit\DocumentIngestion\Infrastructure\GoogleDrive;

use App\DocumentIngestion\Domain\Document\Document;
use App\DocumentIngestion\Domain\Document\DocumentFormat;
use App\DocumentIngestion\Domain\Document\FileName;
use App\DocumentIngestion\Domain\Source\Exception\RemoteAccessDenied;
use App\DocumentIngestion\Domain\Source\Exception\RemoteFileNotFound;
use App\DocumentIngestion\Domain\Source\Exception\RemoteFileTooLarge;
use App\DocumentIngestion\Domain\Source\Exception\RemoteSourceUnavailable;
use App\DocumentIngestion\Domain\Source\RemoteFile;
use App\DocumentIngestion\Domain\Source\RemoteFingerprint;
use App\DocumentIngestion\Domain\Source\RemoteId;
use App\DocumentIngestion\Domain\Source\SourceProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\Response\MockResponse;

final class GoogleDriveDocumentSourceTest extends GoogleDriveTestCase
{
    private const string ROOT = '1FolderRootAbc';
    private const string MB = '1048576';

    private string $target;

    protected function setUp(): void
    {
        parent::setUp();
        $this->target = sys_get_temp_dir().'/kerno-drive-'.bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        if (is_file($this->target)) {
            unlink($this->target);
        }
    }

    public function testSupportsOnlyGoogleDrive(): void
    {
        self::assertTrue($this->source()->supports(SourceProvider::GoogleDrive));
    }

    public function testVerifyConnectionExchangesTheTokenEvenIfOneIsCached(): void
    {
        $this->respondWith(self::tokenResponse(), self::tokenResponse());
        $source = $this->source();
        $connection = $this->connection();

        $source->verifyConnection($connection);
        $source->verifyConnection($connection);

        self::assertCount(2, $this->requests);
        self::assertSame(self::TOKEN_URI, $this->requests[1]['url']);
    }

    public function testVerifyConnectionFailsWithRejectedCredentials(): void
    {
        $this->respondWith(self::json(self::fixture('errors/invalid_grant'), 400));

        $this->expectException(RemoteAccessDenied::class);
        $this->source()->verifyConnection($this->connection());
    }

    public function testDescribesAFolderInMyDrive(): void
    {
        $this->respondWith(self::tokenResponse(), self::json(self::fixture('folder')));

        $folder = $this->source()->describeFolder($this->connection(), new RemoteId(self::ROOT));

        self::assertSame(self::ROOT, $folder->id->value);
        self::assertSame('Comercial - Ofertas', $folder->name);
        self::assertNull($folder->driveId);

        $request = $this->requests[1];
        self::assertSame('/drive/v3/files/'.self::ROOT, self::pathOf($request['url']));
        self::assertSame('true', self::queryOf($request['url'])['supportsAllDrives']);
        self::assertContains('Authorization: Bearer '.self::ACCESS_TOKEN, $request['headers']);
    }

    public function testDescribesAFolderInASharedDrive(): void
    {
        $this->respondWith(self::tokenResponse(), self::json(self::fixture('shared_drive_folder')));

        $folder = $this->source()->describeFolder($this->connection(), new RemoteId('1SharedFolderXyz'));

        self::assertSame('0ASharedDriveId', $folder->driveId?->value);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidFolders(): iterable
    {
        yield 'no es una carpeta' => ['{"id":"1FolderRootAbc","name":"x.pdf","mimeType":"application/pdf","trashed":false}', 'no es una carpeta'];
        yield 'acceso directo a una carpeta' => ['{"id":"1FolderRootAbc","name":"x","mimeType":"application/vnd.google-apps.shortcut","trashed":false}', 'no es una carpeta'];
        yield 'en la papelera' => ['{"id":"1FolderRootAbc","name":"x","mimeType":"application/vnd.google-apps.folder","trashed":true}', 'papelera'];
    }

    #[DataProvider('invalidFolders')]
    public function testRejectsSomethingThatIsNotAnAvailableFolder(string $response, string $message): void
    {
        $this->respondWith(self::tokenResponse(), self::json($response));

        $this->expectException(RemoteAccessDenied::class);
        $this->expectExceptionMessage($message);
        $this->source()->describeFolder($this->connection(), new RemoteId(self::ROOT));
    }

    public function testAMissingOrUnsharedFolderIsAccessDenied(): void
    {
        $this->respondWith(self::tokenResponse(), self::json(self::fixture('errors/not_found'), 404));

        $this->expectException(RemoteAccessDenied::class);
        $this->expectExceptionMessage('no está compartida con la cuenta de servicio');
        $this->source()->describeFolder($this->connection(), new RemoteId(self::ROOT));
    }

    public function testListsEveryPageAndSubfolderOnce(): void
    {
        $this->respondWithFullListing();

        $files = $this->list();

        self::assertSame(
            ['1ShortcutGhi', '1GoogleDocJkl', '1GoogleSheetMno', '1GoogleFormPqr', '1PdfStu', '1DocxVwx', '1XlsxYz0', '1NestedPdf123'],
            array_map(static fn (RemoteFile $file): string => $file->id->value, $files),
        );
        // token, files.get de la raíz, dos páginas de la raíz y la
        // subcarpeta; el bucle de la subcarpeta a la raíz no se repite.
        self::assertCount(5, $this->requests);

        $first = self::queryOf($this->requests[2]['url']);
        self::assertSame('/drive/v3/files', self::pathOf($this->requests[2]['url']));
        self::assertSame("'".self::ROOT."' in parents and trashed = false", $first['q']);
        self::assertSame('1000', $first['pageSize']);
        self::assertSame('true', $first['supportsAllDrives']);
        self::assertSame('true', $first['includeItemsFromAllDrives']);
        self::assertStringContainsString('nextPageToken', $first['fields']);
        self::assertArrayNotHasKey('pageToken', $first);
        self::assertArrayNotHasKey('corpora', $first);

        $second = self::queryOf($this->requests[3]['url']);
        self::assertSame('page-2-token', $second['pageToken']);
        self::assertSame("'".self::ROOT."' in parents and trashed = false", $second['q']);

        self::assertSame("'1SubfolderDef' in parents and trashed = false", self::queryOf($this->requests[4]['url'])['q']);
    }

    public function testMapsTheMetadataOfEachFile(): void
    {
        $this->respondWithFullListing();

        $files = [];
        foreach ($this->list() as $file) {
            $files[$file->id->value] = $file;
        }

        $pdf = $files['1PdfStu'];
        self::assertEquals(new FileName('Condiciones generales.pdf'), $pdf->name);
        self::assertSame('application/pdf', $pdf->mimeType);
        self::assertSame(184320, $pdf->sizeBytes);
        self::assertEquals(RemoteFingerprint::sha256('d7a8fbb307d7809469ca9abcb0082e4f8d5651e46d3cdb762d02d0bf37c9e592'), $pdf->fingerprint, 'sha256 tiene prioridad sobre md5');
        self::assertEquals(new \DateTimeImmutable('2026-11-07 13:30:00 UTC'), $pdf->modifiedAt);
        self::assertFalse($pdf->isExport());

        self::assertEquals(RemoteFingerprint::md5('e4d909c290d0fb1ca068ffaddf22cbd0'), $files['1DocxVwx']->fingerprint);

        $doc = $files['1GoogleDocJkl'];
        self::assertSame(DocumentFormat::Docx, $doc->exportFormat);
        self::assertNull($doc->sizeBytes);
        self::assertEquals(RemoteFingerprint::revision('42'), $doc->fingerprint);
        self::assertSame(DocumentFormat::Xlsx, $files['1GoogleSheetMno']->exportFormat);

        $form = $files['1GoogleFormPqr'];
        self::assertNull($form->exportFormat, 'los formularios no se exportan');
        self::assertNull($form->expectedFormat());
    }

    public function testMarksShortcutsWithoutFollowingThem(): void
    {
        $this->respondWithFullListing();

        $shortcuts = array_values(array_filter($this->list(), static fn (RemoteFile $file): bool => $file->isShortcut));

        self::assertCount(1, $shortcuts);
        self::assertSame('1ShortcutGhi', $shortcuts[0]->id->value);
        self::assertNull($shortcuts[0]->exportFormat);
        foreach ($this->requests as $request) {
            self::assertStringNotContainsString('1ShortcutGhi', urldecode($request['url']));
        }
    }

    public function testListsInsideASharedDrive(): void
    {
        $this->respondWith(
            self::tokenResponse(),
            self::json(self::fixture('shared_drive_folder')),
            self::json('{"files":[{"id":"1SharedPdf","name":"Oferta.pdf","mimeType":"application/pdf","size":"10","md5Checksum":"900150983cd24fb0d6963f7d28e17f72","modifiedTime":"2026-11-10T16:45:00Z","version":"1"}]}'),
        );

        $files = $this->list('1SharedFolderXyz');

        self::assertCount(1, $files);
        $query = self::queryOf($this->requests[2]['url']);
        self::assertSame('drive', $query['corpora']);
        self::assertSame('0ASharedDriveId', $query['driveId']);
        self::assertSame('true', $query['includeItemsFromAllDrives']);
        self::assertSame('true', $query['supportsAllDrives']);
    }

    public function testANetworkCutOnTheSecondPageThrowsInsteadOfEndingTheListing(): void
    {
        $this->respondWith(
            self::tokenResponse(),
            self::json(self::fixture('folder')),
            self::json(self::fixture('files_page1')),
            ...array_fill(0, 3, new MockResponse(info: ['error' => 'Connection reset by peer'])),
        );

        $received = [];
        try {
            foreach ($this->source()->listFilesRecursively($this->connection(), new RemoteId(self::ROOT)) as $file) {
                $received[] = $file->id->value;
            }
            self::fail('El listado no debe terminar como si estuviera completo.');
        } catch (RemoteSourceUnavailable $e) {
            self::assertStringContainsString('Error de red', $e->getMessage());
        }

        self::assertCount(5, $received, 'devolvió la primera página antes del corte');
    }

    public function testAServerErrorOnASubfolderThrows(): void
    {
        $this->respondWith(
            self::tokenResponse(),
            self::json(self::fixture('folder')),
            self::json(self::fixture('files_page1')),
            self::json(self::fixture('files_page2')),
            ...array_fill(0, 3, self::json(self::fixture('errors/backend_error'), 503)),
        );

        $this->expectException(RemoteSourceUnavailable::class);
        $this->list();
    }

    public function testAnIncompleteSearchThrows(): void
    {
        $this->respondWith(
            self::tokenResponse(),
            self::json(self::fixture('folder')),
            self::json('{"incompleteSearch":true,"files":[]}'),
        );

        $this->expectException(RemoteSourceUnavailable::class);
        $this->expectExceptionMessage('no pudo listar por completo');
        $this->list();
    }

    public function testDoesNotListARootFolderThatIsNoLongerShared(): void
    {
        // files.list respondería con una lista vacía: el listado no debe
        // darse por bueno sin comprobar antes la carpeta.
        $this->respondWith(self::tokenResponse(), self::json(self::fixture('errors/not_found'), 404));

        try {
            $this->list();
            self::fail('Se esperaba RemoteAccessDenied.');
        } catch (RemoteAccessDenied) {
        }
        self::assertCount(2, $this->requests);
    }

    public function testAMalformedItemThrows(): void
    {
        $this->respondWith(
            self::tokenResponse(),
            self::json(self::fixture('folder')),
            self::json('{"files":[{"id":"1Bad","name":"x.pdf","mimeType":"application/pdf","size":"10","modifiedTime":"ayer"}]}'),
        );

        $this->expectException(RemoteSourceUnavailable::class);
        $this->list();
    }

    public function testRetriesRateLimitsAndServerErrors(): void
    {
        $this->respondWith(
            self::tokenResponse(),
            self::json(self::fixture('errors/rate_limit'), 429),
            self::json(self::fixture('errors/user_rate_limit'), 403),
            self::json(self::fixture('folder')),
        );

        $folder = $this->source()->describeFolder($this->connection(), new RemoteId(self::ROOT));

        self::assertSame(self::ROOT, $folder->id->value);
        self::assertCount(4, $this->requests);
    }

    public function testHonoursRetryAfter(): void
    {
        $this->respondWith(
            self::tokenResponse(),
            self::json(self::fixture('errors/rate_limit'), 429, ['retry-after' => '1']),
            self::json(self::fixture('folder')),
        );

        $start = microtime(true);
        $this->source()->describeFolder($this->connection(), new RemoteId(self::ROOT));

        self::assertGreaterThanOrEqual(0.9, microtime(true) - $start);
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function exhaustedRetries(): iterable
    {
        yield '429' => ['errors/rate_limit', 429];
        yield '403 userRateLimitExceeded' => ['errors/user_rate_limit', 403];
        yield '503' => ['errors/backend_error', 503];
    }

    #[DataProvider('exhaustedRetries')]
    public function testExhaustedRetriesAreUnavailable(string $fixture, int $status): void
    {
        $this->respondWith(self::tokenResponse(), ...array_fill(0, 3, self::json(self::fixture($fixture), $status)));

        try {
            $this->source()->describeFolder($this->connection(), new RemoteId(self::ROOT));
            self::fail('Se esperaba RemoteSourceUnavailable.');
        } catch (RemoteSourceUnavailable $e) {
            self::assertStringContainsString('HTTP '.$status, $e->getMessage());
            self::assertStringNotContainsString(self::ACCESS_TOKEN, $e->getMessage());
        }
        self::assertCount(4, $this->requests, 'una petición y dos reintentos');
    }

    public function testAPermissionErrorIsNotRetried(): void
    {
        $this->respondWith(self::tokenResponse(), self::json(self::fixture('errors/insufficient_permissions'), 403));

        try {
            $this->source()->describeFolder($this->connection(), new RemoteId(self::ROOT));
            self::fail('Se esperaba RemoteAccessDenied.');
        } catch (RemoteAccessDenied $e) {
            self::assertStringContainsString('insufficientFilePermissions', $e->getMessage());
            self::assertStringNotContainsString(self::ACCESS_TOKEN, $e->getMessage());
            self::assertStringNotContainsString('Authorization', $e->getMessage());
        }
        self::assertCount(2, $this->requests);
    }

    public function testARejectedTokenIsRenewedOnce(): void
    {
        $this->respondWith(
            self::tokenResponse(token: 'revocado'),
            self::json(self::fixture('errors/invalid_credentials'), 401),
            self::tokenResponse(token: 'renovado'),
            self::json(self::fixture('folder')),
        );

        $this->source()->describeFolder($this->connection(), new RemoteId(self::ROOT));

        self::assertContains('Authorization: Bearer renovado', $this->requests[3]['headers']);
    }

    public function testARepeatedlyRejectedTokenIsAccessDenied(): void
    {
        $this->respondWith(
            self::tokenResponse(token: 'revocado'),
            self::json(self::fixture('errors/invalid_credentials'), 401),
            self::tokenResponse(token: 'otra-vez'),
            self::json(self::fixture('errors/invalid_credentials'), 401),
        );

        try {
            $this->source()->describeFolder($this->connection(), new RemoteId(self::ROOT));
            self::fail('Se esperaba RemoteAccessDenied.');
        } catch (RemoteAccessDenied $e) {
            self::assertStringContainsString('HTTP 401', $e->getMessage());
            self::assertStringNotContainsString('otra-vez', $e->getMessage());
        }
    }

    public function testDownloadsABinaryFile(): void
    {
        $this->respondWith(self::tokenResponse(), new MockResponse(['%PDF-1.7 ', 'contenido'], ['http_code' => 200]));

        $this->source()->download($this->connection(), self::pdf(), $this->target, Document::MAX_SIZE_BYTES);

        self::assertSame('%PDF-1.7 contenido', file_get_contents($this->target));
        $request = $this->requests[1];
        self::assertSame('/drive/v3/files/1PdfStu', self::pathOf($request['url']));
        self::assertSame(['alt' => 'media', 'supportsAllDrives' => 'true'], self::queryOf($request['url']));
    }

    public function testAbortsABinaryDownloadAboveFiftyMegabytes(): void
    {
        $this->respondWith(self::tokenResponse(), new MockResponse(self::megabytes(51), ['http_code' => 200]));

        try {
            $this->source()->download($this->connection(), self::pdf(), $this->target, Document::MAX_SIZE_BYTES);
            self::fail('Se esperaba RemoteFileTooLarge.');
        } catch (RemoteFileTooLarge $e) {
            self::assertFalse($e->isExport);
        }
        self::assertFileDoesNotExist($this->target, 'no deja el archivo a medias');
    }

    public function testRejectsADownloadWhoseDeclaredLengthIsTooLarge(): void
    {
        $this->respondWith(self::tokenResponse(), new MockResponse('contenido', ['http_code' => 200, 'response_headers' => ['content-length' => '9']]));

        $this->expectException(RemoteFileTooLarge::class);
        $this->source()->download($this->connection(), self::pdf(), $this->target, 8);
    }

    public function testExportsAGoogleDocToDocx(): void
    {
        $this->respondWith(self::tokenResponse(), new MockResponse('PK-docx', ['http_code' => 200]));

        $this->source()->download($this->connection(), self::googleDoc(), $this->target, Document::MAX_SIZE_BYTES);

        self::assertSame('PK-docx', file_get_contents($this->target));
        $request = $this->requests[1];
        self::assertSame('/drive/v3/files/1GoogleDocJkl/export', self::pathOf($request['url']));
        self::assertSame(['mimeType' => DocumentFormat::Docx->mimeType()], self::queryOf($request['url']));
    }

    public function testAbortsAnExportAboveTenMegabytes(): void
    {
        $this->respondWith(self::tokenResponse(), new MockResponse(self::megabytes(11), ['http_code' => 200]));

        try {
            $this->source()->download($this->connection(), self::googleDoc(), $this->target, Document::MAX_SIZE_BYTES);
            self::fail('Se esperaba RemoteFileTooLarge.');
        } catch (RemoteFileTooLarge $e) {
            self::assertTrue($e->isExport);
        }
        self::assertFileDoesNotExist($this->target);
    }

    public function testAnExportRejectedByGoogleForItsSizeIsTooLarge(): void
    {
        $this->respondWith(self::tokenResponse(), self::json(self::fixture('errors/export_size_limit'), 403));

        try {
            $this->source()->download($this->connection(), self::googleDoc(), $this->target, Document::MAX_SIZE_BYTES);
            self::fail('Se esperaba RemoteFileTooLarge.');
        } catch (RemoteFileTooLarge $e) {
            self::assertTrue($e->isExport);
        }
    }

    public function testADeletedFileIsNotFound(): void
    {
        $this->respondWith(self::tokenResponse(), self::json(self::fixture('errors/not_found'), 404));

        $this->expectException(RemoteFileNotFound::class);
        $this->source()->download($this->connection(), self::pdf(), $this->target, Document::MAX_SIZE_BYTES);
    }

    public function testAFileNoLongerSharedIsAccessDenied(): void
    {
        $this->respondWith(self::tokenResponse(), self::json(self::fixture('errors/insufficient_permissions'), 403));

        $this->expectException(RemoteAccessDenied::class);
        $this->source()->download($this->connection(), self::pdf(), $this->target, Document::MAX_SIZE_BYTES);
    }

    public function testANetworkCutDuringTheDownloadIsUnavailableAndLeavesNoFile(): void
    {
        $this->respondWith(self::tokenResponse(), new MockResponse((static function (): \Generator {
            yield '%PDF-1.7 ';
            throw new TransportException('Connection reset by peer');
        })(), ['http_code' => 200]));

        try {
            $this->source()->download($this->connection(), self::pdf(), $this->target, Document::MAX_SIZE_BYTES);
            self::fail('Se esperaba RemoteSourceUnavailable.');
        } catch (RemoteSourceUnavailable) {
        }
        self::assertFileDoesNotExist($this->target);
    }

    public function testShortcutsAreNeverDownloaded(): void
    {
        $shortcut = new RemoteFile(new RemoteId('1ShortcutGhi'), new FileName('Acceso'), 'application/vnd.google-apps.shortcut', null, RemoteFingerprint::revision('1'), new \DateTimeImmutable(), isShortcut: true);

        $this->expectException(\LogicException::class);
        $this->source()->download($this->connection(), $shortcut, $this->target, Document::MAX_SIZE_BYTES);
    }

    private function respondWithFullListing(): void
    {
        $this->respondWith(
            self::tokenResponse(),
            self::json(self::fixture('folder')),
            self::json(self::fixture('files_page1')),
            self::json(self::fixture('files_page2')),
            self::json(self::fixture('subfolder_page')),
        );
    }

    /**
     * @return list<RemoteFile>
     */
    private function list(string $folder = self::ROOT): array
    {
        $files = [];
        foreach ($this->source()->listFilesRecursively($this->connection(), new RemoteId($folder)) as $file) {
            $files[] = $file;
        }

        return $files;
    }

    private static function pdf(): RemoteFile
    {
        return new RemoteFile(new RemoteId('1PdfStu'), new FileName('Condiciones generales.pdf'), 'application/pdf', 184320, RemoteFingerprint::md5('9e107d9d372bb6826bd81d3542a419d6'), new \DateTimeImmutable());
    }

    private static function googleDoc(): RemoteFile
    {
        return new RemoteFile(new RemoteId('1GoogleDocJkl'), new FileName('Propuesta Acme'), 'application/vnd.google-apps.document', null, RemoteFingerprint::revision('42'), new \DateTimeImmutable(), DocumentFormat::Docx);
    }

    /**
     * Cuerpo de $count MB servido en trozos de 1 MB, como llega por la red.
     */
    private static function megabytes(int $count): \Generator
    {
        $chunk = str_repeat('x', (int) self::MB);
        for ($i = 0; $i < $count; ++$i) {
            yield $chunk;
        }
    }
}
