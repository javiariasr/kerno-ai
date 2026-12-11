<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Health;

use App\Shared\Infrastructure\Health\DoclingHealthCheck;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class DoclingHealthCheckTest extends TestCase
{
    private const string VERSION = '{"docling-serve":"1.42.0","docling-jobkit":"3.10.1","docling":"2.158.0","docling-core":"2.110.0"}';

    public function testUpWithVersions(): void
    {
        $client = new MockHttpClient([
            new MockResponse('{"status":"ok"}'),
            new MockResponse(self::VERSION),
        ]);

        $result = (new DoclingHealthCheck($client, 'http://docling:5001/'))->check();

        self::assertTrue($result->healthy);
        self::assertSame(['version' => '1.42.0', 'docling' => '2.158.0'], $result->details);
        self::assertSame('docling', (new DoclingHealthCheck($client, 'http://docling:5001'))->name());
    }

    public function testRequestsHealthAndVersionWithAShortTimeout(): void
    {
        $requests = [];
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests): MockResponse {
            $requests[] = [$method, $url, $options['timeout']];

            return new MockResponse(str_ends_with($url, '/health') ? '{"status":"ok"}' : self::VERSION);
        });

        (new DoclingHealthCheck($client, 'http://docling:5001/'))->check();

        self::assertSame([['GET', 'http://docling:5001/health', 3.0], ['GET', 'http://docling:5001/version', 3.0]], $requests);
    }

    public function testDownWhenStatusIsNotOk(): void
    {
        $client = new MockHttpClient([new MockResponse('{"status":"starting"}')]);

        $result = (new DoclingHealthCheck($client, 'http://docling:5001'))->check();

        self::assertFalse($result->healthy);
        self::assertNotNull($result->error);
    }

    public function testDownOnServerError(): void
    {
        $client = new MockHttpClient([new MockResponse('', ['http_code' => 503])]);

        $result = (new DoclingHealthCheck($client, 'http://docling:5001'))->check();

        self::assertFalse($result->healthy);
        self::assertStringContainsString('503', (string) $result->error);
    }

    public function testDownWhenUnreachable(): void
    {
        $client = new MockHttpClient([new MockResponse('', ['error' => 'Connection refused'])]);

        $result = (new DoclingHealthCheck($client, 'http://docling:5001'))->check();

        self::assertFalse($result->healthy);
        self::assertStringContainsString('Connection refused', (string) $result->error);
    }
}
