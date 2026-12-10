<?php

declare(strict_types=1);

namespace App\Tests\Functional\AuditCompliance;

use App\Tests\Functional\IdentityAccess\SecurityWebTestCase;
use App\Tests\Integration\AuditCompliance\AuditLogRows;
use Doctrine\DBAL\Connection;

/**
 * El login no pasa por el command.bus: la fila se escribe sin transacción
 * propia de la aplicación.
 */
final class LoginAuditTest extends SecurityWebTestCase
{
    public function testSuccessfulLoginIsAuditedWithDepartmentSnapshot(): void
    {
        $this->logIn('ana@empresa.es', self::PASSWORD);
        self::assertResponseRedirects('/cuenta');

        $row = AuditLogRows::single($this->connection(), 'LOGIN');
        self::assertSame(self::ANA, $row['user_id']);
        self::assertSame(self::ANA, $row['resource_id']);
        self::assertSame('ana@empresa.es', $row['user_email']);
        self::assertSame([self::COM], $row['department_ids_snapshot']);
        self::assertSame('127.0.0.1', $row['metadata']['client_ip']);
        self::assertIsString($row['metadata']['user_agent']);
    }

    public function testFailedLoginIsAuditedWithoutActor(): void
    {
        $this->logIn('ana@empresa.es', 'contraseña-incorrecta');

        $row = AuditLogRows::single($this->connection(), 'LOGIN_FAILED');
        self::assertNull($row['user_id']);
        self::assertNull($row['user_email']);
        self::assertSame([], $row['department_ids_snapshot']);
        self::assertSame('ana@empresa.es', $row['metadata']['attempted_identifier']);
        self::assertSame('invalid_credentials', $row['metadata']['reason']);
        self::assertSame('127.0.0.1', $row['metadata']['client_ip']);
        self::assertSame([], AuditLogRows::all($this->connection(), 'LOGIN'));
    }

    public function testThrottledAttemptIsAudited(): void
    {
        for ($i = 0; $i < 6; ++$i) {
            $this->logIn('ana@empresa.es', 'contraseña-incorrecta');
        }

        $reasons = array_map(static fn (array $r): mixed => $r['metadata']['reason'], AuditLogRows::all($this->connection(), 'LOGIN_FAILED'));
        self::assertSame(array_merge(array_fill(0, 5, 'invalid_credentials'), ['too_many_attempts']), $reasons);
    }

    private function connection(): Connection
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        \assert($connection instanceof Connection);

        return $connection;
    }
}
