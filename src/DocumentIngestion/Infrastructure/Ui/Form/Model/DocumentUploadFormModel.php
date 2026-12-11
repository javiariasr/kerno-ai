<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Infrastructure\Ui\Form\Model;

use App\DocumentIngestion\Domain\Document\Document;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Datos del formulario de subida. Solo valida lo que el navegador puede
 * corregir (departamento elegido, al menos un archivo, tamaño); el formato
 * real lo decide el servidor al detectar el tipo de cada archivo.
 */
final class DocumentUploadFormModel
{
    public const int MAX_FILES = 20;

    #[Assert\NotBlank(message: 'Elige un departamento.')]
    public ?string $departmentId = null;

    /** @var list<UploadedFile> */
    #[Assert\Count(min: 1, max: self::MAX_FILES, minMessage: 'Elige al menos un archivo.', maxMessage: 'Como máximo {{ limit }} archivos por envío.')]
    #[Assert\All([
        new Assert\File(maxSize: Document::MAX_SIZE_BYTES, maxSizeMessage: 'El archivo ocupa {{ size }} {{ suffix }} y el máximo es {{ limit }} {{ suffix }}.'),
    ])]
    public array $files = [];
}
