<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Document;

/**
 * Origen del documento. En el Hito 2A solo se crean documentos con Upload;
 * el resto llevan además el id del archivo en el sistema externo.
 */
enum DocumentSource: string
{
    case Upload = 'upload';
    case GoogleDrive = 'google_drive';
    case SharePoint = 'sharepoint';
    case Smb = 'smb';
}
