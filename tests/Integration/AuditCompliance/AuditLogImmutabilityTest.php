<?php

declare(strict_types=1);

namespace App\Tests\Integration\AuditCompliance;

use App\AuditCompliance\Domain\ActionType;
use App\AuditCompliance\Domain\Actor;
use App\AuditCompliance\Domain\AuditEventId;
use App\AuditCompliance\Domain\AuditLog;
use App\AuditCompliance\Infrastructure\Persistence\Doctrine\DoctrineAuditLogRepository;
use App\Tests\Integration\IdentityAccess\IdentityAccessKernelTestCase;
use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Contra PostgreSQL real: la tabla solo admite INSERT.
 */
final class AuditLogImmutabilityTest extends IdentityAccessKernelTestCase
{
    private const string EVENT = '019b0a3c-0000-7000-8000-0000000000e1';

    protected function setUp(): void
    {
        parent::setUp();
        (new DoctrineAuditLogRepository($this->entityManager))->append(AuditLog::record(
            new AuditEventId(self::EVENT),
            self::t0(),
            Actor::user('019b0a3c-0000-7000-8000-0000000000a1', 'ana@empresa.es', []),
            ActionType::Login,
            null,
            ['client_ip' => '10.0.0.1'],
        ));
    }

    #[DataProvider('forbiddenStatements')]
    public function testDatabaseRejectsMutations(string $sql, string $operation): void
    {
        $before = $this->connection->fetchAllAssociative('SELECT * FROM audit_logs');

        // Savepoint: tras el error, PostgreSQL deja la transacción abortada;
        // volver al savepoint permite seguir consultando en el mismo test.
        $this->connection->beginTransaction();
        try {
            $this->connection->executeStatement($sql);
            self::fail($operation.' debería estar bloqueado.');
        } catch (DriverException $e) {
            self::assertStringContainsString('audit_logs es de solo inserción: '.$operation, $e->getMessage());
        } finally {
            $this->connection->rollBack();
        }

        self::assertSame($before, $this->connection->fetchAllAssociative('SELECT * FROM audit_logs'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function forbiddenStatements(): iterable
    {
        yield 'UPDATE' => ["UPDATE audit_logs SET action_type = 'LOGIN_FAILED'", 'UPDATE'];
        yield 'DELETE' => ['DELETE FROM audit_logs', 'DELETE'];
        yield 'TRUNCATE' => ['TRUNCATE audit_logs', 'TRUNCATE'];
    }

    public function testLoadedEntryCannotBeModified(): void
    {
        $entry = $this->entityManager->find(AuditLog::class, new AuditEventId(self::EVENT));
        self::assertInstanceOf(AuditLog::class, $entry);
        self::assertSame(['client_ip' => '10.0.0.1'], $entry->metadata());

        // Primera barrera: propiedades readonly, ni siquiera por reflexión.
        try {
            (new \ReflectionProperty(AuditLog::class, 'metadata'))->setValue($entry, ['client_ip' => 'manipulada']);
            self::fail('Las propiedades de AuditLog deben ser readonly.');
        } catch (\Error $e) {
            self::assertStringContainsString('readonly', $e->getMessage());
        }

        // Segunda: el ORM nunca calcula cambios ni genera UPDATE para ella.
        self::assertTrue($this->entityManager->getClassMetadata(AuditLog::class)->isReadOnly);
        $this->entityManager->flush();
        self::assertSame('{"client_ip": "10.0.0.1"}', $this->connection->fetchOne('SELECT metadata_json FROM audit_logs'));
    }

    public function testPublicHasNoModifyingPrivileges(): void
    {
        $grants = $this->connection->fetchFirstColumn(
            "SELECT privilege_type FROM information_schema.role_table_grants WHERE table_name = 'audit_logs' AND grantee = 'PUBLIC'",
        );

        self::assertSame([], array_intersect(['UPDATE', 'DELETE', 'TRUNCATE'], $grants));
    }

    public function testEmptyMetadataIsStoredAsJsonObject(): void
    {
        (new DoctrineAuditLogRepository($this->entityManager))->append(AuditLog::record(
            new AuditEventId('019b0a3c-0000-7000-8000-0000000000e2'),
            self::t0(),
            Actor::anonymous(),
            ActionType::UserDeactivated,
            null,
        ));

        self::assertSame('{}', $this->connection->fetchOne('SELECT metadata_json FROM audit_logs WHERE event_id = ?', ['019b0a3c-0000-7000-8000-0000000000e2']));
    }
}
