<?php

declare(strict_types=1);

namespace App\AuditCompliance\Application;

use App\AuditCompliance\Domain\ActionType;
use App\AuditCompliance\Domain\Actor;
use App\AuditCompliance\Domain\AuditEventId;
use App\AuditCompliance\Domain\AuditLog;
use App\AuditCompliance\Domain\AuditLogRepository;
use App\IdentityAccess\Application\Event\DepartmentCreated;
use App\IdentityAccess\Application\Event\DepartmentDeactivated;
use App\IdentityAccess\Application\Event\DepartmentReactivated;
use App\IdentityAccess\Application\Event\DepartmentUpdated;
use App\IdentityAccess\Application\Event\UserDeactivated;
use App\IdentityAccess\Application\Event\UserDepartmentsReassigned;
use App\IdentityAccess\Application\Event\UserLoggedIn;
use App\IdentityAccess\Application\Event\UserLoginFailed;
use App\IdentityAccess\Application\Event\UserPasswordReset;
use App\IdentityAccess\Application\Event\UserReactivated;
use App\IdentityAccess\Application\Event\UserRegistered;
use App\IdentityAccess\Application\Event\UserRoleChanged;
use App\IdentityAccess\Application\Security\SecurityContext;
use App\Shared\Application\Id\IdGenerator;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Traduce los eventos públicos de IdentityAccess a registros de auditoría.
 * Corre de forma síncrona: si falla al escribir, falla también la operación
 * auditada (no se aplica ningún cambio de permisos sin su registro).
 */
final readonly class IdentityAccessAuditor
{
    public function __construct(
        private AuditLogRepository $auditLog,
        private IdGenerator $ids,
    ) {
    }

    #[AsMessageHandler(bus: 'event.bus')]
    public function onUserLoggedIn(UserLoggedIn $event): void
    {
        $this->record($event->occurredAt, self::actor($event->user), ActionType::Login, $event->user->userId, [
            'client_ip' => $event->clientIp,
            'user_agent' => $event->userAgent,
        ]);
    }

    #[AsMessageHandler(bus: 'event.bus')]
    public function onUserLoginFailed(UserLoginFailed $event): void
    {
        $this->record($event->occurredAt, Actor::anonymous(), ActionType::LoginFailed, null, [
            'attempted_identifier' => $event->attemptedIdentifier,
            'reason' => $event->reason,
            'client_ip' => $event->clientIp,
            'user_agent' => $event->userAgent,
        ]);
    }

    #[AsMessageHandler(bus: 'event.bus')]
    public function onUserRegistered(UserRegistered $event): void
    {
        $actor = null === $event->actor ? Actor::anonymous() : self::actor($event->actor);
        $this->record($event->occurredAt, $actor, ActionType::UserRegistered, $event->userId, [
            'email' => $event->email,
            'full_name' => $event->fullName,
            'role' => $event->role,
            'department_ids' => $event->departmentIds,
        ]);
    }

    #[AsMessageHandler(bus: 'event.bus')]
    public function onUserRoleChanged(UserRoleChanged $event): void
    {
        $this->record($event->occurredAt, self::actor($event->actor), ActionType::UserRoleChanged, $event->userId, [
            'previous_role' => $event->previousRole,
            'new_role' => $event->newRole,
        ]);
    }

    #[AsMessageHandler(bus: 'event.bus')]
    public function onUserDepartmentsReassigned(UserDepartmentsReassigned $event): void
    {
        $this->record($event->occurredAt, self::actor($event->actor), ActionType::DepartmentAssigned, $event->userId, [
            'previous_department_ids' => $event->previousDepartmentIds,
            'new_department_ids' => $event->newDepartmentIds,
            'added_department_ids' => $event->addedDepartmentIds(),
            'removed_department_ids' => $event->removedDepartmentIds(),
        ]);
    }

    #[AsMessageHandler(bus: 'event.bus')]
    public function onUserDeactivated(UserDeactivated $event): void
    {
        $this->record($event->occurredAt, self::actor($event->actor), ActionType::UserDeactivated, $event->userId);
    }

    #[AsMessageHandler(bus: 'event.bus')]
    public function onUserReactivated(UserReactivated $event): void
    {
        $this->record($event->occurredAt, self::actor($event->actor), ActionType::UserReactivated, $event->userId);
    }

    #[AsMessageHandler(bus: 'event.bus')]
    public function onUserPasswordReset(UserPasswordReset $event): void
    {
        $this->record($event->occurredAt, self::actor($event->actor), ActionType::UserPasswordReset, $event->userId);
    }

    #[AsMessageHandler(bus: 'event.bus')]
    public function onDepartmentCreated(DepartmentCreated $event): void
    {
        $this->record($event->occurredAt, self::actor($event->actor), ActionType::DepartmentCreated, $event->departmentId, [
            'code' => $event->code,
            'name' => $event->name,
        ]);
    }

    #[AsMessageHandler(bus: 'event.bus')]
    public function onDepartmentUpdated(DepartmentUpdated $event): void
    {
        $this->record($event->occurredAt, self::actor($event->actor), ActionType::DepartmentUpdated, $event->departmentId, [
            'code' => $event->code,
            'previous_name' => $event->previousName,
            'new_name' => $event->newName,
        ]);
    }

    #[AsMessageHandler(bus: 'event.bus')]
    public function onDepartmentDeactivated(DepartmentDeactivated $event): void
    {
        $this->record($event->occurredAt, self::actor($event->actor), ActionType::DepartmentDeactivated, $event->departmentId, [
            'code' => $event->code,
        ]);
    }

    #[AsMessageHandler(bus: 'event.bus')]
    public function onDepartmentReactivated(DepartmentReactivated $event): void
    {
        $this->record($event->occurredAt, self::actor($event->actor), ActionType::DepartmentReactivated, $event->departmentId, [
            'code' => $event->code,
        ]);
    }

    /**
     * @param array<string, mixed> $metadata
     */
    private function record(\DateTimeImmutable $occurredAt, Actor $actor, ActionType $action, ?string $resourceId, array $metadata = []): void
    {
        $this->auditLog->append(AuditLog::record(
            new AuditEventId($this->ids->next()),
            $occurredAt,
            $actor,
            $action,
            $resourceId,
            $metadata,
        ));
    }

    private static function actor(SecurityContext $context): Actor
    {
        return Actor::user($context->userId, $context->email, $context->departmentIds);
    }
}
