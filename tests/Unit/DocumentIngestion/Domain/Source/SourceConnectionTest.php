<?php

declare(strict_types=1);

namespace App\Tests\Unit\DocumentIngestion\Domain\Source;

use App\DocumentIngestion\Domain\Source\ConnectionStatus;
use App\DocumentIngestion\Domain\Source\EncryptedCredentials;
use App\DocumentIngestion\Domain\Source\Exception\InvalidSourceConnection;
use App\DocumentIngestion\Domain\Source\SourceConnection;
use App\DocumentIngestion\Domain\Source\SourceConnectionId;
use App\DocumentIngestion\Domain\Source\SourceProvider;
use App\DocumentIngestion\Domain\Source\SourceUserId;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SourceConnectionTest extends TestCase
{
    use SourceFixtures;

    private const string SERVICE_ACCOUNT = 'kerno-sync@kerno-ai.iam.gserviceaccount.com';

    public function testRegisteredConnectionStartsActive(): void
    {
        $connection = self::connection();

        self::assertSame(self::CONNECTION, $connection->id()->value);
        self::assertSame(SourceProvider::GoogleDrive, $connection->provider());
        self::assertSame('Drive de la empresa', $connection->name());
        self::assertSame(self::SERVICE_ACCOUNT, $connection->principalEmail());
        self::assertSame('v1:QUJD', $connection->credentials()->value);
        self::assertSame(ConnectionStatus::Active, $connection->status());
        self::assertTrue($connection->isActive());
        self::assertNull($connection->lastError());
        self::assertSame(self::MANAGER, $connection->createdBy()->value);
        self::assertEquals(self::at('10:00'), $connection->createdAt());
        self::assertEquals(self::at('10:00'), $connection->lastCheckedAt());
        self::assertEquals(self::at('10:00'), $connection->updatedAt());
    }

    public function testNameAndEmailAreNormalized(): void
    {
        $connection = self::connection(name: "  Drive \t empresa ", email: ' Kerno-Sync@Kerno-AI.iam.gserviceaccount.com ');

        self::assertSame('Drive empresa', $connection->name());
        self::assertSame(self::SERVICE_ACCOUNT, $connection->principalEmail());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidData(): iterable
    {
        yield 'nombre vacío' => ['  ', self::SERVICE_ACCOUNT];
        yield 'nombre largo' => [str_repeat('a', 101), self::SERVICE_ACCOUNT];
        yield 'email no válido' => ['Drive', 'no-es-un-email'];
        yield 'email vacío' => ['Drive', ''];
    }

    #[DataProvider('invalidData')]
    public function testRejectsInvalidData(string $name, string $email): void
    {
        $this->expectException(InvalidSourceConnection::class);
        self::connection(name: $name, email: $email);
    }

    public function testFailedCheckMarksItInvalidAndASuccessfulOneRestoresIt(): void
    {
        $connection = self::connection();

        $connection->markInvalid('  invalid_grant: Invalid JWT Signature.  ', self::at('11:00'));
        self::assertSame(ConnectionStatus::Invalid, $connection->status());
        self::assertFalse($connection->isActive());
        self::assertSame('invalid_grant: Invalid JWT Signature.', $connection->lastError());
        self::assertEquals(self::at('11:00'), $connection->lastCheckedAt());

        $connection->markVerified(self::at('12:00'));
        self::assertTrue($connection->isActive());
        self::assertNull($connection->lastError());
        self::assertEquals(self::at('12:00'), $connection->lastCheckedAt());
    }

    public function testInvalidRequiresTheErrorAndTruncatesIt(): void
    {
        $connection = self::connection();
        $connection->markInvalid(str_repeat('e', 1500), self::at('11:00'));
        self::assertSame(1000, mb_strlen((string) $connection->lastError()));

        $this->expectException(InvalidSourceConnection::class);
        $connection->markInvalid(' ', self::at('11:00'));
    }

    public function testReplacingCredentialsReactivatesTheConnection(): void
    {
        $connection = self::connection();
        $connection->markInvalid('clave revocada', self::at('11:00'));

        $connection->replaceCredentials(new EncryptedCredentials('v2:REVG'), 'otra@kerno-ai.iam.gserviceaccount.com', self::at('12:00'));

        self::assertSame('v2:REVG', $connection->credentials()->value);
        self::assertSame('otra@kerno-ai.iam.gserviceaccount.com', $connection->principalEmail());
        self::assertTrue($connection->isActive());
        self::assertNull($connection->lastError());
        self::assertEquals(self::at('12:00'), $connection->updatedAt());
    }

    public function testRename(): void
    {
        $connection = self::connection();
        $connection->rename('Drive compartido', self::at('11:00'));

        self::assertSame('Drive compartido', $connection->name());
        self::assertEquals(self::at('11:00'), $connection->updatedAt());
    }

    private static function connection(string $name = 'Drive de la empresa', string $email = self::SERVICE_ACCOUNT): SourceConnection
    {
        return SourceConnection::register(
            new SourceConnectionId(self::CONNECTION),
            SourceProvider::GoogleDrive,
            $name,
            new EncryptedCredentials('v1:QUJD'),
            $email,
            new SourceUserId(self::MANAGER),
            self::at('10:00'),
        );
    }
}
