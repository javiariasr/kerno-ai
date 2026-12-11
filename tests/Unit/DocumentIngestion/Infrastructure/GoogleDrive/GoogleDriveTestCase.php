<?php

declare(strict_types=1);

namespace App\Tests\Unit\DocumentIngestion\Infrastructure\GoogleDrive;

use App\DocumentIngestion\Domain\Source\SourceConnection;
use App\DocumentIngestion\Domain\Source\SourceConnectionId;
use App\DocumentIngestion\Domain\Source\SourceProvider;
use App\DocumentIngestion\Domain\Source\SourceUserId;
use App\DocumentIngestion\Infrastructure\GoogleDrive\GoogleDriveClient;
use App\DocumentIngestion\Infrastructure\GoogleDrive\GoogleDriveDocumentSource;
use App\DocumentIngestion\Infrastructure\GoogleDrive\ServiceAccountTokenProvider;
use App\DocumentIngestion\Infrastructure\Security\SodiumCredentialCipher;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Cuenta de servicio con una clave RSA generada para los tests, conexión con
 * las credenciales cifradas y un MockHttpClient que sirve respuestas en
 * orden y registra cada petición.
 */
abstract class GoogleDriveTestCase extends TestCase
{
    protected const string FIXTURES = __DIR__.'/../../../../Fixtures/GoogleDrive';
    protected const string CLIENT_EMAIL = 'kerno-sync@kerno-test.iam.gserviceaccount.com';
    protected const string KEY_ID = 'f1e2d3c4b5a6978877665544332211aabbccddee';
    protected const string TOKEN_URI = 'https://oauth2.googleapis.com/token';
    protected const string ACCESS_TOKEN = 'ya29.c.fixture-access-token';
    protected const string CONNECTION_ID = '019b3000-0000-7000-8000-0000000000c1';

    private static ?string $privateKey = null;

    protected MockClock $clock;
    protected SodiumCredentialCipher $cipher;

    /** @var list<MockResponse|\Closure(string, string, array<string, mixed>): ResponseInterface> */
    private array $responses = [];

    /** @var list<array{method: string, url: string, headers: list<string>, body: string}> */
    protected array $requests = [];

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-11 10:00:00 UTC');
        $this->cipher = new SodiumCredentialCipher(random_bytes(\SODIUM_CRYPTO_SECRETBOX_KEYBYTES));
    }

    /**
     * @param MockResponse|\Closure(string, string, array<string, mixed>): ResponseInterface ...$responses
     */
    protected function respondWith(MockResponse|\Closure ...$responses): void
    {
        array_push($this->responses, ...$responses);
    }

    protected function httpClient(): MockHttpClient
    {
        return new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $headers = $options['headers'] ?? [];
            $body = $options['body'] ?? '';
            $this->requests[] = [
                'method' => $method,
                'url' => $url,
                'headers' => \is_array($headers) ? array_values(array_filter($headers, 'is_string')) : [],
                'body' => \is_string($body) ? $body : '',
            ];

            $next = array_shift($this->responses);
            self::assertNotNull($next, \sprintf('Petición inesperada: %s %s', $method, $url));

            return $next instanceof MockResponse ? $next : $next($method, $url, $options);
        });
    }

    protected function tokenProvider(?MockHttpClient $http = null): ServiceAccountTokenProvider
    {
        return new ServiceAccountTokenProvider($http ?? $this->httpClient(), $this->cipher, $this->clock);
    }

    protected function source(): GoogleDriveDocumentSource
    {
        $http = $this->httpClient();
        $tokens = $this->tokenProvider($http);

        return new GoogleDriveDocumentSource(new GoogleDriveClient($http, $tokens, maxRetries: 2, retryDelayMs: 0), $tokens);
    }

    protected function connection(?string $privateKey = null, string $keyId = self::KEY_ID): SourceConnection
    {
        return SourceConnection::register(
            new SourceConnectionId(self::CONNECTION_ID),
            SourceProvider::GoogleDrive,
            'Drive de la empresa',
            $this->cipher->encrypt(self::serviceAccountJson($privateKey, $keyId)),
            self::CLIENT_EMAIL,
            new SourceUserId('019b3000-0000-7000-8000-0000000000b1'),
            $this->clock->now(),
        );
    }

    protected static function serviceAccountJson(?string $privateKey = null, string $keyId = self::KEY_ID): string
    {
        return json_encode([
            'type' => 'service_account',
            'project_id' => 'kerno-test',
            'private_key_id' => $keyId,
            'private_key' => $privateKey ?? self::privateKey(),
            'client_email' => self::CLIENT_EMAIL,
            'client_id' => '100000000000000000001',
            'auth_uri' => 'https://accounts.google.com/o/oauth2/auth',
            'token_uri' => self::TOKEN_URI,
        ], \JSON_THROW_ON_ERROR);
    }

    protected static function privateKey(): string
    {
        return self::$privateKey ??= self::generateRsaKey();
    }

    protected static function publicKeyOf(string $privateKey): string
    {
        $key = openssl_pkey_get_private($privateKey);
        self::assertNotFalse($key);
        $details = openssl_pkey_get_details($key);
        self::assertIsArray($details);
        self::assertIsString($details['key']);

        return $details['key'];
    }

    protected static function generateRsaKey(): string
    {
        $key = openssl_pkey_new(['private_key_type' => \OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        self::assertNotFalse($key);
        $pem = '';
        self::assertTrue(openssl_pkey_export($key, $pem));
        self::assertIsString($pem);

        return $pem;
    }

    protected static function fixture(string $name): string
    {
        $content = file_get_contents(self::FIXTURES.'/'.$name.'.json');
        self::assertIsString($content);

        return $content;
    }

    /**
     * @param array<string, string|list<string>> $headers
     */
    protected static function json(string $body, int $status = 200, array $headers = []): MockResponse
    {
        return new MockResponse($body, ['http_code' => $status, 'response_headers' => ['content-type' => 'application/json'] + $headers]);
    }

    protected static function tokenResponse(int $expiresIn = 3599, string $token = self::ACCESS_TOKEN): MockResponse
    {
        return self::json(json_encode(['access_token' => $token, 'expires_in' => $expiresIn, 'token_type' => 'Bearer'], \JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<string, string>
     */
    protected static function queryOf(string $url): array
    {
        $query = parse_url($url, \PHP_URL_QUERY);
        parse_str(\is_string($query) ? $query : '', $params);

        /** @var array<string, string> $params */
        return $params;
    }

    protected static function pathOf(string $url): string
    {
        $path = parse_url($url, \PHP_URL_PATH);
        self::assertIsString($path);

        return $path;
    }
}
