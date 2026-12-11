<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Infrastructure\GoogleDrive;

use App\DocumentIngestion\Domain\Source\Exception\InvalidRemoteReference;

/**
 * Lo que un responsable pega al vincular una carpeta (D27): el id o la URL
 * que muestra Drive en el navegador. Solo se aceptan URL de
 * drive.google.com; el id se valida con el alfabeto de Drive.
 */
final class GoogleDriveFolderReference
{
    private const string ID = '[A-Za-z0-9_-]{10,200}';
    private const string HOST = 'drive.google.com';

    /**
     * @throws InvalidRemoteReference
     */
    public static function folderId(string $input): string
    {
        $input = trim($input);
        if (1 === preg_match('/^'.self::ID.'$/D', $input)) {
            return $input;
        }

        $url = parse_url($input);
        if (!\is_array($url)
            || 'https' !== strtolower($url['scheme'] ?? '')
            || self::HOST !== strtolower($url['host'] ?? '')
            || isset($url['user']) || isset($url['pass']) || isset($url['port'])) {
            throw InvalidRemoteReference::invalidId($input);
        }

        // /drive/folders/ID, /drive/u/0/folders/ID, /drive/mobile/folders/ID…
        $path = $url['path'] ?? '';
        if (1 === preg_match('~^/drive(?:/u/\d+|/mobile)?/folders/('.self::ID.')/?$~D', $path, $match)) {
            return $match[1];
        }

        // Enlaces antiguos: /open?id=ID
        parse_str($url['query'] ?? '', $query);
        $id = $query['id'] ?? null;
        if ('/open' === $path && \is_string($id) && 1 === preg_match('/^'.self::ID.'$/D', $id)) {
            return $id;
        }

        throw InvalidRemoteReference::invalidId($input);
    }
}
