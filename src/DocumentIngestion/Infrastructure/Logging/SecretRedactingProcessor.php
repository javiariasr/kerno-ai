<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Infrastructure\Logging;

use App\DocumentIngestion\Application\Source\SecretRedactor;
use Monolog\Attribute\AsMonologProcessor;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

/**
 * Segunda barrera para los logs: Messenger registra el mensaje de la
 * excepción de un mensaje fallido tal cual (por ejemplo al agotar los
 * reintentos de ImportRemoteFile). Los adaptadores ya no ponen tokens en sus
 * excepciones, pero si un error remoto arrastrara uno, aquí se oculta antes
 * de escribirse.
 *
 * Una excepción del contexto cuyo mensaje (o el de alguna de su cadena)
 * tenga algo que ocultar se sustituye por un texto con la clase, el mensaje
 * saneado y el origen de cada una: ese registro pierde la traza completa.
 * Las demás se dejan como están.
 */
#[AsMonologProcessor]
final class SecretRedactingProcessor implements ProcessorInterface
{
    private const int MAX_DEPTH = 5;

    public function __invoke(LogRecord $record): LogRecord
    {
        return $record->with(
            message: self::redact($record->message),
            context: self::walk($record->context, 0),
        );
    }

    /**
     * @param array<mixed> $values
     *
     * @return array<mixed>
     */
    private static function walk(array $values, int $depth): array
    {
        foreach ($values as $key => $value) {
            $values[$key] = match (true) {
                \is_string($value) => self::redact($value),
                $value instanceof \Throwable && self::leaks($value) => self::describe($value),
                \is_array($value) && $depth < self::MAX_DEPTH => self::walk($value, $depth + 1),
                default => $value,
            };
        }

        return $values;
    }

    private static function leaks(\Throwable $e): bool
    {
        for ($current = $e, $i = 0; null !== $current && $i < self::MAX_DEPTH; $current = $current->getPrevious(), ++$i) {
            if (self::redact($current->getMessage()) !== $current->getMessage()) {
                return true;
            }
        }

        return false;
    }

    private static function describe(\Throwable $e): string
    {
        $parts = [];
        for ($current = $e, $i = 0; null !== $current && $i < self::MAX_DEPTH; $current = $current->getPrevious(), ++$i) {
            $parts[] = \sprintf('%s(code: %s): %s at %s:%d', $current::class, $current->getCode(), self::redact($current->getMessage()), $current->getFile(), $current->getLine());
        }

        return '[object] ('.implode("\n[previous exception] ", $parts).')';
    }

    /**
     * SecretRedactor recorta a 500 caracteres; un log puede ser más largo y
     * se deja entero si no hay nada que ocultar.
     */
    private static function redact(string $text): string
    {
        $redacted = SecretRedactor::redact($text);

        return str_contains($redacted, SecretRedactor::REDACTED) ? $redacted : $text;
    }
}
