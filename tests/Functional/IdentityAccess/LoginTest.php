<?php

declare(strict_types=1);

namespace App\Tests\Functional\IdentityAccess;

use App\IdentityAccess\Application\Event\UserLoggedIn;
use App\IdentityAccess\Application\Event\UserLoginFailed;
use App\IdentityAccess\Application\User\Command\DeactivateUser;

final class LoginTest extends SecurityWebTestCase
{
    public function testLoginPageHasCsrfProtectedForm(): void
    {
        $crawler = $this->client->request('GET', '/login');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('form input[name="_csrf_token"]'));
        self::assertCount(1, $crawler->filter('input[name="email"]'));
    }

    public function testAnonymousUserIsSentToLogin(): void
    {
        $this->client->request('GET', '/cuenta');

        self::assertRedirectsToLogin($this->client);
    }

    public function testSuccessfulLoginOpensTheAccountAndPublishesUserLoggedIn(): void
    {
        $this->logIn('ANA@empresa.es', self::PASSWORD);

        self::assertResponseRedirects('/cuenta');
        $event = $this->events()->single(UserLoggedIn::class);
        self::assertSame(self::ANA, $event->user->userId);
        self::assertSame([self::COM], $event->user->departmentIds, 'Snapshot de departamentos en el momento del login.');
        self::assertSame('127.0.0.1', $event->clientIp);
        self::assertNotNull($event->userAgent);

        $crawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSame('ana@empresa.es', $crawler->filter('[data-test="email"]')->text());
        self::assertSame([self::COM], $crawler->filter('[data-test="department"]')->each(static fn ($n): string => $n->text()));
    }

    public function testWrongPasswordIsRejectedAndPublishesUserLoginFailed(): void
    {
        $this->logIn('ana@empresa.es', 'contraseña-incorrecta');

        self::assertRedirectsToLogin($this->client);
        $event = $this->events()->single(UserLoginFailed::class);
        self::assertSame('ana@empresa.es', $event->attemptedIdentifier);
        self::assertSame('invalid_credentials', $event->reason);
        self::assertSame('127.0.0.1', $event->clientIp);
        self::assertSame([], $this->events()->ofType(UserLoggedIn::class));

        $this->client->followRedirect();
        self::assertSelectorExists('[role="alert"]');
        self::assertInputValueSame('email', 'ana@empresa.es');
    }

    public function testUnknownUserFailureReason(): void
    {
        $this->logIn('nadie@empresa.es', self::PASSWORD);

        self::assertRedirectsToLogin($this->client);
        $event = $this->events()->single(UserLoginFailed::class);
        self::assertSame(['nadie@empresa.es', 'unknown_user'], [$event->attemptedIdentifier, $event->reason]);
    }

    public function testDeactivatedUserCannotLogIn(): void
    {
        $this->dispatch(new DeactivateUser(self::admin(), self::ANA));

        $this->logIn('ana@empresa.es', self::PASSWORD);

        self::assertRedirectsToLogin($this->client);
        self::assertSame('account_disabled', $this->events()->single(UserLoginFailed::class)->reason);
    }

    public function testLoginIsThrottledAfterFiveFailedAttempts(): void
    {
        for ($i = 0; $i < 5; ++$i) {
            $this->logIn('ana@empresa.es', 'contraseña-incorrecta');
            self::assertSame('invalid_credentials', $this->events()->single(UserLoginFailed::class)->reason, 'Intento '.($i + 1));
        }

        // El sexto intento se rechaza aunque la contraseña sea la correcta.
        $this->logIn('ana@empresa.es', self::PASSWORD);

        self::assertRedirectsToLogin($this->client);
        self::assertSame('too_many_attempts', $this->events()->single(UserLoginFailed::class)->reason);
        self::assertSame([], $this->events()->ofType(UserLoggedIn::class));

        $this->client->request('GET', '/cuenta');
        self::assertRedirectsToLogin($this->client);
    }

    public function testLoginWithoutValidCsrfTokenIsRejected(): void
    {
        // Petición forjada desde otro origen, como haría una web maliciosa.
        $this->client->request('POST', '/login', [
            'email' => 'ana@empresa.es',
            'password' => self::PASSWORD,
            '_csrf_token' => 'csrf-token',
        ], server: ['HTTP_ORIGIN' => 'https://atacante.example']);

        self::assertRedirectsToLogin($this->client);
        self::assertSame('invalid_csrf_token', $this->events()->single(UserLoginFailed::class)->reason);
        self::assertSame([], $this->events()->ofType(UserLoggedIn::class));
    }

    public function testLogout(): void
    {
        $this->logIn('ana@empresa.es', self::PASSWORD);
        $this->client->followRedirect();

        $this->client->clickLink('Cerrar sesión');
        self::assertRedirectsToLogin($this->client);

        $this->client->request('GET', '/cuenta');
        self::assertRedirectsToLogin($this->client);
    }
}
