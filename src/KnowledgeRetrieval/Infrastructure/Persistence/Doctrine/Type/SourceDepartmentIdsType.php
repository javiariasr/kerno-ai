<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Infrastructure\Persistence\Doctrine\Type;

use App\KnowledgeRetrieval\Domain\Search\SourceDepartmentId;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Exception\InvalidType;
use Doctrine\DBAL\Types\Exception\ValueNotConvertible;
use Doctrine\DBAL\Types\JsonType;

/**
 * Lista de departamentos en una columna jsonb. Un valor que no se entiende es
 * un error, nunca una lista vacía: sin departamentos, una respuesta es
 * visible para cualquiera (Message::isVisibleWith).
 */
final class SourceDepartmentIdsType extends JsonType
{
    /**
     * @return list<SourceDepartmentId>
     */
    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): array
    {
        $decoded = parent::convertToPHPValue($value, $platform);
        if (!\is_array($decoded) || !array_is_list($decoded)) {
            throw ValueNotConvertible::new($value, self::class);
        }

        return array_map(
            static fn (mixed $id): SourceDepartmentId => \is_string($id) ? new SourceDepartmentId($id) : throw ValueNotConvertible::new($value, self::class),
            $decoded,
        );
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): string
    {
        if (!\is_array($value)) {
            throw InvalidType::new($value, self::class, ['array']);
        }

        return json_encode(array_map(
            static fn (mixed $id): string => $id instanceof SourceDepartmentId ? $id->value : throw InvalidType::new($id, self::class, [SourceDepartmentId::class]),
            array_values($value),
        ), \JSON_THROW_ON_ERROR);
    }
}
