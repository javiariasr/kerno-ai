<?php

declare(strict_types=1);

namespace App\Tests\Unit\AuditCompliance\Domain;

use App\AuditCompliance\Domain\ActionType;
use App\AuditCompliance\Domain\Actor;
use App\AuditCompliance\Domain\AuditEventId;
use App\AuditCompliance\Domain\AuditLog;
use App\AuditCompliance\Domain\Exception\InvalidAuditEntry;
use PHPUnit\Framework\TestCase;

final class AuditLogTest extends TestCase
{
    private const string EVENT = '019b0a3c-0000-7000-8000-0000000000e1';
    private const string USER = '019b0a3c-0000-7000-8000-0000000000a1';
    private const string D1 = '019b0a3c-0000-7000-8000-0000000000d1';
    private const string D2 = '019b0a3c-0000-7000-8000-0000000000d2';

    public function testRecordKeepsActorSnapshotAndStoresUtc(): void
    {
        $entry = AuditLog::record(
            new AuditEventId(self::EVENT),
            new \DateTimeImmutable('2026-12-10 10:00:00', new \DateTimeZone('Europe/Madrid')),
            Actor::user(strtoupper(self::USER), 'ana@empresa.es', [self::D2, self::D1, self::D2]),
            ActionType::DepartmentAssigned,
            'recurso',
            ['ip' => '127.0.0.1'],
        );

        self::assertSame('2026-12-10T09:00:00+00:00', $entry->timestampUtc()->format(\DATE_ATOM));
        self::assertSame('UTC', $entry->timestampUtc()->getTimezone()->getName());
        self::assertSame(self::USER, $entry->userId());
        self::assertSame('ana@empresa.es', $entry->userEmail());
        self::assertSame([self::D1, self::D2], $entry->departmentIdsSnapshot());
        self::assertSame(ActionType::DepartmentAssigned, $entry->actionType());
        self::assertSame('recurso', $entry->resourceId());
        self::assertSame(['ip' => '127.0.0.1'], $entry->metadata());
        self::assertEquals(Actor::user(self::USER, 'ana@empresa.es', [self::D1, self::D2]), $entry->actor());
    }

    public function testAnonymousActor(): void
    {
        $entry = AuditLog::record(new AuditEventId(self::EVENT), new \DateTimeImmutable(), Actor::anonymous(), ActionType::LoginFailed, null);

        self::assertNull($entry->userId());
        self::assertNull($entry->userEmail());
        self::assertSame([], $entry->departmentIdsSnapshot());
        self::assertTrue($entry->actor()->isAnonymous());
        self::assertSame([], $entry->metadata());
    }

    public function testRejectsMetadataThatIsNotJson(): void
    {
        $this->expectException(InvalidAuditEntry::class);

        AuditLog::record(new AuditEventId(self::EVENT), new \DateTimeImmutable(), Actor::anonymous(), ActionType::Login, null, ['bad' => "\xB1\x31"]);
    }

    public function testRejectsInvalidActorId(): void
    {
        $this->expectException(InvalidAuditEntry::class);

        Actor::user('no-es-uuid', 'ana@empresa.es', []);
    }

    public function testRejectsAnActorIdWithATrailingNewline(): void
    {
        $this->expectException(InvalidAuditEntry::class);

        Actor::user(self::USER."\n", 'ana@empresa.es', []);
    }

    public function testHasNoMutators(): void
    {
        $public = array_map(
            static fn (\ReflectionMethod $m): string => $m->getName(),
            (new \ReflectionClass(AuditLog::class))->getMethods(\ReflectionMethod::IS_PUBLIC),
        );

        self::assertSame([], array_values(array_filter($public, static fn (string $name): bool => 1 === preg_match('/^(set|update|change|remove|delete)/i', $name))));
        foreach ((new \ReflectionClass(AuditLog::class))->getProperties() as $property) {
            self::assertTrue($property->isReadOnly(), $property->getName().' debe ser readonly.');
        }
    }

    public function testActionTypeValuesAreStable(): void
    {
        self::assertSame([
            'LOGIN', 'LOGIN_FAILED', 'USER_REGISTERED', 'USER_ROLE_CHANGED', 'DEPARTMENT_ASSIGNED',
            'USER_DEACTIVATED', 'USER_REACTIVATED', 'USER_PASSWORD_RESET', 'DEPARTMENT_CREATED',
            'DEPARTMENT_UPDATED', 'DEPARTMENT_DEACTIVATED', 'DEPARTMENT_REACTIVATED', 'DOCUMENT_UPLOADED',
            'DOCUMENT_INDEXED', 'DOCUMENT_INGESTION_FAILED', 'DOCUMENT_REPROCESS_REQUESTED', 'DOCUMENT_DELETED', 'DOCUMENT_ACCESSED',
            'SOURCE_CONNECTION_REGISTERED', 'SOURCE_CONNECTION_VERIFIED', 'SOURCE_FOLDER_LINKED', 'SOURCE_FOLDER_UNLINKED',
            'SOURCE_MAPPING_CHANGED', 'SOURCE_MAPPING_SUSPENDED', 'SOURCE_SYNC_COMPLETED', 'SOURCE_SYNC_FAILED',
            'DOCUMENT_CONTENT_REPLACED', 'DOCUMENT_REMOVED_AT_SOURCE',
            'KNOWLEDGE_QUERIED', 'KNOWLEDGE_ANSWERED', 'CONVERSATION_DELETED',
        ], array_map(static fn (ActionType $t): string => $t->value, ActionType::cases()));
    }

    /**
     * audit_logs.action_type es VARCHAR(64): uno más largo haría fallar, en
     * producción, la operación que se audita.
     */
    public function testActionTypesFitInTheirColumn(): void
    {
        foreach (ActionType::cases() as $type) {
            self::assertLessThanOrEqual(64, \strlen($type->value), $type->value);
        }
    }
}
