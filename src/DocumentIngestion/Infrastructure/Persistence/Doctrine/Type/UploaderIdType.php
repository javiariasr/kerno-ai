<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Infrastructure\Persistence\Doctrine\Type;

use App\DocumentIngestion\Domain\Document\UploaderId;
use App\Shared\Infrastructure\Persistence\Doctrine\Type\AbstractUuidType;

/**
 * @extends AbstractUuidType<UploaderId>
 */
final class UploaderIdType extends AbstractUuidType
{
    protected function uuidClass(): string
    {
        return UploaderId::class;
    }
}
