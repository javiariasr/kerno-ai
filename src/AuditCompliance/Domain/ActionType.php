<?php

declare(strict_types=1);

namespace App\AuditCompliance\Domain;

/**
 * Los valores se guardan tal cual en audit_logs.action_type: renombrar un
 * caso rompe la lectura de los registros ya escritos.
 */
enum ActionType: string
{
    case Login = 'LOGIN';
    case LoginFailed = 'LOGIN_FAILED';
    case UserRegistered = 'USER_REGISTERED';
    case UserRoleChanged = 'USER_ROLE_CHANGED';
    case DepartmentAssigned = 'DEPARTMENT_ASSIGNED';
    case UserDeactivated = 'USER_DEACTIVATED';
    case UserReactivated = 'USER_REACTIVATED';
    case UserPasswordReset = 'USER_PASSWORD_RESET';
    case DepartmentCreated = 'DEPARTMENT_CREATED';
    case DepartmentUpdated = 'DEPARTMENT_UPDATED';
    case DepartmentDeactivated = 'DEPARTMENT_DEACTIVATED';
    case DepartmentReactivated = 'DEPARTMENT_REACTIVATED';

    case DocumentUploaded = 'DOCUMENT_UPLOADED';
    case DocumentIndexed = 'DOCUMENT_INDEXED';
    case DocumentIngestionFailed = 'DOCUMENT_INGESTION_FAILED';
    case DocumentReprocessRequested = 'DOCUMENT_REPROCESS_REQUESTED';
    case DocumentDeleted = 'DOCUMENT_DELETED';

    // Reservado para el Hito 3 (consultas RAG sobre documentos).
    case DocumentAccessed = 'DOCUMENT_ACCESSED';
}
