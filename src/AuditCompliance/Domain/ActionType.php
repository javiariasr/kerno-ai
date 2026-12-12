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

    // Documento citado en una respuesta del chat (Hito 3): una fila por cada uno.
    case DocumentAccessed = 'DOCUMENT_ACCESSED';

    // Fuentes remotas (Hito 2B). La primera importación de un archivo remoto
    // reutiliza DOCUMENT_UPLOADED con source = google_drive.
    case SourceConnectionRegistered = 'SOURCE_CONNECTION_REGISTERED';
    case SourceConnectionVerified = 'SOURCE_CONNECTION_VERIFIED';
    case SourceFolderLinked = 'SOURCE_FOLDER_LINKED';
    case SourceFolderUnlinked = 'SOURCE_FOLDER_UNLINKED';
    case SourceMappingChanged = 'SOURCE_MAPPING_CHANGED';
    case SourceMappingSuspended = 'SOURCE_MAPPING_SUSPENDED';
    case SourceSyncCompleted = 'SOURCE_SYNC_COMPLETED';
    case SourceSyncFailed = 'SOURCE_SYNC_FAILED';
    case DocumentContentReplaced = 'DOCUMENT_CONTENT_REPLACED';
    case DocumentRemovedAtSource = 'DOCUMENT_REMOVED_AT_SOURCE';

    // Chat sobre la documentación (Hito 3).
    case KnowledgeQueried = 'KNOWLEDGE_QUERIED';
    case KnowledgeAnswered = 'KNOWLEDGE_ANSWERED';
    case ConversationDeleted = 'CONVERSATION_DELETED';
}
