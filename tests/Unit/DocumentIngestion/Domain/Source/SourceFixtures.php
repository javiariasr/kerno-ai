<?php

declare(strict_types=1);

namespace App\Tests\Unit\DocumentIngestion\Domain\Source;

use App\DocumentIngestion\Domain\Document\DocumentFormat;
use App\DocumentIngestion\Domain\Document\FileName;
use App\DocumentIngestion\Domain\Source\RemoteFile;
use App\DocumentIngestion\Domain\Source\RemoteFingerprint;
use App\DocumentIngestion\Domain\Source\RemoteId;

/**
 * Ids y archivos remotos de ejemplo para los tests del dominio Source.
 */
trait SourceFixtures
{
    protected const string CONNECTION = '019b3000-0000-7000-8000-0000000000c1';
    protected const string MAPPING = '019b3000-0000-7000-8000-0000000000e1';
    protected const string OTHER_MAPPING = '019b3000-0000-7000-8000-0000000000e2';
    protected const string DEPARTMENT = '019b3000-0000-7000-8000-0000000000d1';
    protected const string MANAGER = '019b3000-0000-7000-8000-0000000000b1';
    protected const string OTHER_MANAGER = '019b3000-0000-7000-8000-0000000000b2';
    protected const string RUN_1 = '019b3000-0000-7000-8000-0000000000f1';
    protected const string RUN_2 = '019b3000-0000-7000-8000-0000000000f2';
    protected const string TRACKED = '019b3000-0000-7000-8000-0000000000a1';
    protected const string DOCUMENT = '019b3000-0000-7000-8000-000000000a01';
    protected const string OTHER_DOCUMENT = '019b3000-0000-7000-8000-000000000a02';
    protected const string FILE_ID = '1AbCdEfGhIjKlMnOpQrStUv';
    protected const string PDF = 'application/pdf';
    protected const string GOOGLE_SHEET = 'application/vnd.google-apps.spreadsheet';

    private static function remoteFile(
        string $name = 'Tarifas 2027.pdf',
        string $mimeType = self::PDF,
        ?int $sizeBytes = 2048,
        string $checksum = 'a',
        ?DocumentFormat $exportFormat = null,
        bool $isShortcut = false,
        string $id = self::FILE_ID,
        string $modifiedAt = '09:00',
    ): RemoteFile {
        return new RemoteFile(
            new RemoteId($id),
            new FileName($name),
            $mimeType,
            $sizeBytes,
            null === $exportFormat ? RemoteFingerprint::md5(str_pad($checksum, 32, '0')) : RemoteFingerprint::revision($checksum),
            self::at($modifiedAt),
            $exportFormat,
            $isShortcut,
        );
    }

    private static function at(string $time): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-12-11 '.$time.':00+00:00');
    }
}
