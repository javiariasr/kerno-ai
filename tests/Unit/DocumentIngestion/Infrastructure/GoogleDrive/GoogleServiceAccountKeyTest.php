<?php

declare(strict_types=1);

namespace App\Tests\Unit\DocumentIngestion\Infrastructure\GoogleDrive;

use App\DocumentIngestion\Infrastructure\GoogleDrive\GoogleServiceAccountKey;
use App\DocumentIngestion\Infrastructure\GoogleDrive\InvalidServiceAccountKey;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Las claves RSA se generan en memoria: el repositorio no contiene ninguna
 * clave privada, ni siquiera de prueba.
 */
final class GoogleServiceAccountKeyTest extends TestCase
{
    private const string CLIENT_EMAIL = 'kerno-sync@kerno-ai-pruebas.iam.gserviceaccount.com';

    private static ?string $rsaKey = null;

    public function testParsesAValidServiceAccountKey(): void
    {
        $json = self::json();

        $key = GoogleServiceAccountKey::fromJson($json);

        self::assertSame('kerno-ai-pruebas', $key->projectId());
        self::assertSame('0123456789abcdef0123456789abcdef01234567', $key->privateKeyId());
        self::assertSame(self::CLIENT_EMAIL, $key->clientEmail());
        self::assertSame('https://oauth2.googleapis.com/token', $key->tokenUri());
        self::assertSame(trim(self::rsaKey()), $key->privateKey());
        self::assertSame($json, $key->json());

        // La clave sirve para firmar, que es para lo que se usará en el paso 4.
        self::assertTrue(openssl_sign('aserción', $signature, $key->privateKey(), \OPENSSL_ALGO_SHA256));
    }

    public function testClientEmailIsNormalized(): void
    {
        $key = GoogleServiceAccountKey::fromJson(self::json(['client_email' => ' Kerno-Sync@Kerno-AI-Pruebas.iam.gserviceaccount.com ']));

        self::assertSame(self::CLIENT_EMAIL, $key->clientEmail());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function corruptJson(): iterable
    {
        yield 'vacío' => [''];
        yield 'truncado' => ['{"type": "service_account", "private_key": "-----BEGIN'];
        yield 'no es un objeto' => ['"service_account"'];
        yield 'número' => ['42'];
        yield 'XML' => ['<key/>'];
    }

    #[DataProvider('corruptJson')]
    public function testRejectsCorruptJson(string $json): void
    {
        $this->expectException(InvalidServiceAccountKey::class);
        $this->expectExceptionMessage('no es un JSON válido');
        GoogleServiceAccountKey::fromJson($json);
    }

    /**
     * Credenciales OAuth de usuario (gcloud auth application-default login):
     * no son una cuenta de servicio.
     */
    public function testRejectsAuthorizedUserCredentials(): void
    {
        $json = json_encode([
            'type' => 'authorized_user',
            'client_id' => '123.apps.googleusercontent.com',
            'client_secret' => 'secreto-de-cliente',
            'refresh_token' => '1//refresco-secreto',
        ], \JSON_THROW_ON_ERROR);

        try {
            GoogleServiceAccountKey::fromJson($json);
            self::fail('Se esperaba InvalidServiceAccountKey.');
        } catch (InvalidServiceAccountKey $e) {
            self::assertStringContainsString('"authorized_user"', $e->getMessage());
            self::assertStringNotContainsString('secreto', $e->getMessage());
            self::assertStringNotContainsString('refresco', $e->getMessage());
        }
    }

    public function testRejectsAMissingType(): void
    {
        $this->expectException(InvalidServiceAccountKey::class);
        GoogleServiceAccountKey::fromJson(self::json(['type' => null]));
    }

    /**
     * @return iterable<string, array{string, mixed}>
     */
    public static function missingFields(): iterable
    {
        foreach (['project_id', 'private_key_id', 'private_key', 'client_email', 'token_uri'] as $field) {
            yield $field.' ausente' => [$field, null];
            yield $field.' vacío' => [$field, '  '];
        }
        yield 'project_id no es texto' => ['project_id', 42];
    }

    #[DataProvider('missingFields')]
    public function testRequiresEveryField(string $field, mixed $value): void
    {
        $this->expectException(InvalidServiceAccountKey::class);
        $this->expectExceptionMessage(\sprintf('"%s"', $field));
        GoogleServiceAccountKey::fromJson(self::json([$field => $value]));
    }

    public function testRejectsAnInvalidClientEmail(): void
    {
        $this->expectException(InvalidServiceAccountKey::class);
        $this->expectExceptionMessage('client_email');
        GoogleServiceAccountKey::fromJson(self::json(['client_email' => 'no-es-un-email']));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function untrustedTokenUris(): iterable
    {
        yield 'HTTP' => ['http://oauth2.googleapis.com/token'];
        yield 'otro dominio' => ['https://evil.example.com/token'];
        yield 'subdominio engañoso' => ['https://oauth2.googleapis.com.evil.example/token'];
        yield 'con credenciales' => ['https://user@oauth2.googleapis.com/token'];
        yield 'con puerto' => ['https://oauth2.googleapis.com:8443/token'];
        yield 'no es una URL' => ['token'];
    }

    /**
     * La aserción JWT firmada solo se envía a Google.
     */
    #[DataProvider('untrustedTokenUris')]
    public function testRejectsAnUntrustedTokenUri(string $uri): void
    {
        $this->expectException(InvalidServiceAccountKey::class);
        $this->expectExceptionMessage('token_uri');
        GoogleServiceAccountKey::fromJson(self::json(['token_uri' => $uri]));
    }

    public function testAcceptsTheLegacyTokenUri(): void
    {
        $key = GoogleServiceAccountKey::fromJson(self::json(['token_uri' => 'https://accounts.google.com/o/oauth2/token']));

        self::assertSame('https://accounts.google.com/o/oauth2/token', $key->tokenUri());
    }

    /**
     * @return iterable<string, array{\Closure(): string}>
     */
    public static function invalidPrivateKeys(): iterable
    {
        yield 'texto' => [static fn (): string => 'no es una clave'];
        yield 'PEM corrupto' => [static fn (): string => "-----BEGIN PRIVATE KEY-----\nAAAA\n-----END PRIVATE KEY-----\n"];
        yield 'clave pública' => [static function (): string {
            $details = openssl_pkey_get_details(openssl_pkey_get_private(self::rsaKey()) ?: throw new \RuntimeException());
            \assert(\is_array($details) && \is_string($details['key']));

            return $details['key'];
        }];
        yield 'clave EC' => [static fn (): string => self::generateKey(['private_key_type' => \OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'])];
    }

    /**
     * @param \Closure(): string $privateKey
     */
    #[DataProvider('invalidPrivateKeys')]
    public function testRejectsAnInvalidPrivateKey(\Closure $privateKey): void
    {
        $this->expectException(InvalidServiceAccountKey::class);
        $this->expectExceptionMessage('no contiene una clave privada RSA PEM válida');
        GoogleServiceAccountKey::fromJson(self::json(['private_key' => $privateKey()]));
    }

    public function testRejectsAWeakRsaKey(): void
    {
        $pem = self::generateKey(['private_key_type' => \OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 1024]);

        $this->expectException(InvalidServiceAccountKey::class);
        $this->expectExceptionMessage('1024 bits');
        GoogleServiceAccountKey::fromJson(self::json(['private_key' => $pem]));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function failingKeys(): iterable
    {
        yield 'tipo incorrecto' => [['type' => 'external_account']];
        yield 'sin client_email' => [['client_email' => null]];
        yield 'email no válido' => [['client_email' => 'x']];
        yield 'token_uri ajeno' => [['token_uri' => 'https://evil.example.com/token']];
        yield 'sin project_id' => [['project_id' => '']];
    }

    /**
     * Ningún error, cualquiera que sea el campo que falla, contiene la clave
     * privada, ni en el mensaje ni en la traza.
     *
     * @param array<string, mixed> $overrides
     */
    #[DataProvider('failingKeys')]
    public function testErrorsNeverLeakThePrivateKey(array $overrides): void
    {
        try {
            GoogleServiceAccountKey::fromJson(self::json($overrides));
            self::fail('Se esperaba InvalidServiceAccountKey.');
        } catch (InvalidServiceAccountKey $e) {
            foreach ([$e->getMessage(), $e->getTraceAsString(), (string) $e] as $text) {
                self::assertStringNotContainsString(self::privateKeyFragment(), $text);
                self::assertStringNotContainsString('BEGIN PRIVATE KEY', $text);
            }
        }
    }

    public function testRepresentationsNeverShowThePrivateKey(): void
    {
        $key = GoogleServiceAccountKey::fromJson(self::json());

        self::assertFalse((new \ReflectionClass($key))->hasMethod('__toString'));
        self::assertStringNotContainsString(self::privateKeyFragment(), print_r($key, true));
        ob_start();
        var_dump($key);
        $dump = (string) ob_get_clean();
        self::assertStringNotContainsString(self::privateKeyFragment(), $dump);
        self::assertStringContainsString(self::CLIENT_EMAIL, $dump);
        self::assertStringContainsString('[oculta]', $dump);
        self::assertStringNotContainsString(self::privateKeyFragment(), json_encode($key, \JSON_THROW_ON_ERROR));

        $this->expectException(\LogicException::class);
        serialize($key);
    }

    public function testWipeForgetsTheSecrets(): void
    {
        $key = GoogleServiceAccountKey::fromJson(self::json());
        $key->wipe();

        self::assertSame(self::CLIENT_EMAIL, $key->clientEmail());
        try {
            $key->privateKey();
            self::fail('Se esperaba LogicException.');
        } catch (\LogicException) {
        }

        $this->expectException(\LogicException::class);
        $key->json();
    }

    /**
     * JSON con la forma del que descarga la consola de Google Cloud.
     *
     * @param array<string, mixed> $overrides null elimina el campo
     */
    private static function json(array $overrides = []): string
    {
        $data = [
            'type' => 'service_account',
            'project_id' => 'kerno-ai-pruebas',
            'private_key_id' => '0123456789abcdef0123456789abcdef01234567',
            'private_key' => self::rsaKey(),
            'client_email' => self::CLIENT_EMAIL,
            'client_id' => '123456789012345678901',
            'auth_uri' => 'https://accounts.google.com/o/oauth2/auth',
            'token_uri' => 'https://oauth2.googleapis.com/token',
            'auth_provider_x509_cert_url' => 'https://www.googleapis.com/oauth2/v1/certs',
            'client_x509_cert_url' => 'https://www.googleapis.com/robot/v1/metadata/x509/kerno-sync%40kerno-ai-pruebas.iam.gserviceaccount.com',
            'universe_domain' => 'googleapis.com',
        ];
        foreach ($overrides as $field => $value) {
            if (null === $value) {
                unset($data[$field]);
            } else {
                $data[$field] = $value;
            }
        }

        return json_encode($data, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES);
    }

    /**
     * Una única clave RSA de 2048 bits por ejecución: generarla cuesta.
     */
    private static function rsaKey(): string
    {
        return self::$rsaKey ??= self::generateKey(['private_key_type' => \OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
    }

    /**
     * @param array<string, int|string> $options
     */
    private static function generateKey(array $options): string
    {
        $key = openssl_pkey_new($options);
        $pem = null;
        if (false === $key || !openssl_pkey_export($key, $pem) || !\is_string($pem)) {
            throw new \RuntimeException('No se pudo generar la clave de prueba.');
        }

        return $pem;
    }

    /**
     * Una línea del cuerpo base64 de la clave: identifica la clave sin
     * depender de las cabeceras PEM.
     */
    private static function privateKeyFragment(): string
    {
        return explode("\n", self::rsaKey())[3];
    }
}
