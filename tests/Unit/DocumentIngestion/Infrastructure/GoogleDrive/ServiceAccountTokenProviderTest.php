<?php

declare(strict_types=1);

namespace App\Tests\Unit\DocumentIngestion\Infrastructure\GoogleDrive;

use App\DocumentIngestion\Domain\Source\EncryptedCredentials;
use App\DocumentIngestion\Domain\Source\Exception\RemoteAccessDenied;
use App\DocumentIngestion\Domain\Source\Exception\RemoteSourceUnavailable;
use App\DocumentIngestion\Infrastructure\GoogleDrive\ServiceAccountTokenProvider;
use App\DocumentIngestion\Infrastructure\Security\SodiumCredentialCipher;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\Response\MockResponse;

final class ServiceAccountTokenProviderTest extends GoogleDriveTestCase
{
    public function testExchangesAnRs256AssertionVerifiableWithThePublicKey(): void
    {
        $this->respondWith(self::json(self::fixture('token')));
        $connection = $this->connection();

        $token = $this->tokenProvider()->accessToken($connection);

        self::assertSame(self::ACCESS_TOKEN, $token);
        self::assertCount(1, $this->requests);
        self::assertSame('POST', $this->requests[0]['method']);
        self::assertSame(self::TOKEN_URI, $this->requests[0]['url']);

        parse_str($this->requests[0]['body'], $form);
        self::assertSame(ServiceAccountTokenProvider::GRANT_TYPE, $form['grant_type'] ?? null);
        $assertion = $form['assertion'] ?? null;
        self::assertIsString($assertion);

        [$encodedHeader, $encodedClaims, $encodedSignature] = explode('.', $assertion);
        self::assertSame(1, openssl_verify(
            $encodedHeader.'.'.$encodedClaims,
            self::base64UrlDecode($encodedSignature),
            self::publicKeyOf(self::privateKey()),
            \OPENSSL_ALGO_SHA256,
        ));

        self::assertSame(['alg' => 'RS256', 'typ' => 'JWT', 'kid' => self::KEY_ID], self::decodeSegment($encodedHeader));
        $now = $this->clock->now()->getTimestamp();
        self::assertSame([
            'iss' => self::CLIENT_EMAIL,
            'scope' => 'https://www.googleapis.com/auth/drive.readonly',
            'aud' => self::TOKEN_URI,
            'iat' => $now,
            'exp' => $now + 3600,
        ], self::decodeSegment($encodedClaims));
    }

    public function testTheSignatureDoesNotVerifyWithAnotherKey(): void
    {
        $this->respondWith(self::tokenResponse());
        $this->tokenProvider()->accessToken($this->connection());

        parse_str($this->requests[0]['body'], $form);
        self::assertIsString($form['assertion']);
        [$header, $claims, $signature] = explode('.', $form['assertion']);

        self::assertSame(0, openssl_verify($header.'.'.$claims, self::base64UrlDecode($signature), self::publicKeyOf(self::generateRsaKey()), \OPENSSL_ALGO_SHA256));
    }

    public function testCachesTheTokenInMemoryAndCallsOauthOnce(): void
    {
        $this->respondWith(self::tokenResponse());
        $provider = $this->tokenProvider();
        $connection = $this->connection();

        $provider->accessToken($connection);
        $this->clock->sleep(54 * 60);
        $provider->accessToken($connection);
        $provider->accessToken($connection);

        self::assertCount(1, $this->requests);
    }

    public function testRenewsTheTokenAfterFiftyFiveMinutes(): void
    {
        $this->respondWith(self::tokenResponse(token: 'primero'), self::tokenResponse(token: 'segundo'));
        $provider = $this->tokenProvider();
        $connection = $this->connection();

        self::assertSame('primero', $provider->accessToken($connection));
        $this->clock->sleep(55 * 60);

        self::assertSame('segundo', $provider->accessToken($connection));
        self::assertCount(2, $this->requests);
    }

    public function testATokenThatExpiresSoonerIsRenewedBeforeItExpires(): void
    {
        $this->respondWith(self::tokenResponse(600, 'corto'), self::tokenResponse(token: 'nuevo'));
        $provider = $this->tokenProvider();
        $connection = $this->connection();

        $provider->accessToken($connection);
        $this->clock->sleep(540);

        self::assertSame('nuevo', $provider->accessToken($connection));
    }

    public function testReplacedCredentialsDoNotReuseTheCachedToken(): void
    {
        $this->respondWith(self::tokenResponse(token: 'clave-antigua'), self::tokenResponse(token: 'clave-nueva'));
        $provider = $this->tokenProvider();
        $connection = $this->connection();
        $provider->accessToken($connection);

        $connection->replaceCredentials($this->cipher->encrypt(self::serviceAccountJson(keyId: 'otra-clave')), self::CLIENT_EMAIL, $this->clock->now());

        self::assertSame('clave-nueva', $provider->accessToken($connection));
    }

    public function testForgetDiscardsTheCachedToken(): void
    {
        $this->respondWith(self::tokenResponse(), self::tokenResponse());
        $provider = $this->tokenProvider();
        $connection = $this->connection();

        $provider->accessToken($connection);
        $provider->forget($connection);
        $provider->accessToken($connection);

        self::assertCount(2, $this->requests);
    }

    public function testARejectedAssertionIsAccessDeniedWithoutLeakingIt(): void
    {
        $this->respondWith(self::json(self::fixture('errors/invalid_grant'), 400));

        try {
            $this->tokenProvider()->accessToken($this->connection());
            self::fail('Se esperaba RemoteAccessDenied.');
        } catch (RemoteAccessDenied $e) {
            self::assertStringContainsString('invalid_grant', $e->getMessage());
            self::assertStringContainsString('Invalid JWT Signature.', $e->getMessage());
            parse_str($this->requests[0]['body'], $form);
            self::assertIsString($form['assertion']);
            self::assertStringNotContainsString($form['assertion'], $e->getMessage());
            self::assertStringNotContainsString('PRIVATE KEY', $e->getMessage());
        }
    }

    public function testAServerErrorIsUnavailable(): void
    {
        $this->respondWith(self::json('{"error":"internal_failure"}', 503));

        $this->expectException(RemoteSourceUnavailable::class);
        $this->tokenProvider()->accessToken($this->connection());
    }

    public function testANetworkErrorIsUnavailable(): void
    {
        $this->respondWith(new MockResponse([new TransportException('Connection refused')]));

        $this->expectException(RemoteSourceUnavailable::class);
        $this->tokenProvider()->accessToken($this->connection());
    }

    public function testAResponseWithoutTokenIsUnavailable(): void
    {
        $this->respondWith(self::json('{"token_type":"Bearer"}'));

        $this->expectException(RemoteSourceUnavailable::class);
        $this->tokenProvider()->accessToken($this->connection());
    }

    public function testCredentialsEncryptedWithAnotherKeyAreAccessDenied(): void
    {
        $connection = $this->connection();
        $this->cipher = new SodiumCredentialCipher(random_bytes(\SODIUM_CRYPTO_SECRETBOX_KEYBYTES));

        $this->expectException(RemoteAccessDenied::class);
        $this->expectExceptionMessage('no se pueden descifrar');
        $this->tokenProvider()->accessToken($connection);
    }

    public function testCredentialsThatAreNotAServiceAccountAreAccessDenied(): void
    {
        $connection = $this->connection();
        $connection->replaceCredentials($this->cipher->encrypt('{"type":"authorized_user"}'), self::CLIENT_EMAIL, $this->clock->now());

        $this->expectException(RemoteAccessDenied::class);
        $this->tokenProvider()->accessToken($connection);
    }

    public function testDebugOutputHidesTheTokens(): void
    {
        $this->respondWith(self::tokenResponse());
        $provider = $this->tokenProvider();
        $provider->accessToken($this->connection());

        self::assertStringNotContainsString(self::ACCESS_TOKEN, print_r($provider, true));
        $this->expectException(\LogicException::class);
        serialize($provider);
    }

    public function testRejectsTheUnusedCredentialsFormatAsInvalid(): void
    {
        // El formato v1: con base64 válida pero contenido ajeno no se descifra.
        $connection = $this->connection();
        $connection->replaceCredentials(new EncryptedCredentials('v1:'.base64_encode(random_bytes(64))), self::CLIENT_EMAIL, $this->clock->now());

        $this->expectException(RemoteAccessDenied::class);
        $this->tokenProvider()->accessToken($connection);
    }

    private static function base64UrlDecode(string $value): string
    {
        $decoded = base64_decode(strtr($value, '-_', '+/'), true);
        self::assertIsString($decoded);

        return $decoded;
    }

    /**
     * @return array<mixed>
     */
    private static function decodeSegment(string $segment): array
    {
        $data = json_decode(self::base64UrlDecode($segment), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        return $data;
    }
}
