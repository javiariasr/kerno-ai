<?php

declare(strict_types=1);

namespace App\Tests\Unit\DocumentIngestion\Infrastructure\GoogleDrive;

use App\DocumentIngestion\Domain\Source\Exception\InvalidRemoteReference;
use App\DocumentIngestion\Infrastructure\GoogleDrive\GoogleDriveFolderReference;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GoogleDriveFolderReferenceTest extends TestCase
{
    private const string ID = '1AbCdEfGhIjKlMnOpQrStUvWxYz_0-9';

    /**
     * @return iterable<string, array{string}>
     */
    public static function accepted(): iterable
    {
        yield 'id' => [self::ID];
        yield 'id con espacios' => ['  '.self::ID."\n"];
        yield 'url' => ['https://drive.google.com/drive/folders/'.self::ID];
        yield 'url con usuario' => ['https://drive.google.com/drive/u/0/folders/'.self::ID];
        yield 'url con usuario 2 y parámetros' => ['https://drive.google.com/drive/u/2/folders/'.self::ID.'?usp=sharing'];
        yield 'url móvil' => ['https://drive.google.com/drive/mobile/folders/'.self::ID.'/'];
        yield 'url con fragmento' => ['https://drive.google.com/drive/folders/'.self::ID.'#grid'];
        yield 'enlace antiguo' => ['https://drive.google.com/open?id='.self::ID];
        yield 'mayúsculas en el host' => ['HTTPS://Drive.Google.com/drive/folders/'.self::ID];
    }

    #[DataProvider('accepted')]
    public function testExtractsTheFolderId(string $input): void
    {
        self::assertSame(self::ID, GoogleDriveFolderReference::folderId($input));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function rejected(): iterable
    {
        yield 'vacío' => [''];
        yield 'id corto' => ['abc'];
        yield 'id con caracteres raros' => ['1AbCdEfGh/../IjKl'];
        yield 'otro host' => ['https://drive.google.com.evil.example/drive/folders/'.self::ID];
        yield 'host parecido' => ['https://docs.google.com/drive/folders/'.self::ID];
        yield 'http' => ['http://drive.google.com/drive/folders/'.self::ID];
        yield 'credenciales en la url' => ['https://user:pass@drive.google.com/drive/folders/'.self::ID];
        yield 'archivo, no carpeta' => ['https://drive.google.com/file/d/'.self::ID.'/view'];
        yield 'ruta con sufijo' => ['https://drive.google.com/drive/folders/'.self::ID.'/otra'];
        yield 'open sin id' => ['https://drive.google.com/open?usp=sharing'];
        yield 'open con id en array' => ['https://drive.google.com/open?id[]='.self::ID];
        yield 'javascript' => ['javascript:alert(1)'];
    }

    #[DataProvider('rejected')]
    public function testRejectsAnythingElse(string $input): void
    {
        $this->expectException(InvalidRemoteReference::class);
        GoogleDriveFolderReference::folderId($input);
    }
}
