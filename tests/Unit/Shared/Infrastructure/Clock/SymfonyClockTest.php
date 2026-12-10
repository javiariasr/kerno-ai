<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Clock;

use App\Shared\Infrastructure\Clock\SymfonyClock;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class SymfonyClockTest extends TestCase
{
    public function testReturnsCurrentInstantInUtc(): void
    {
        $clock = new SymfonyClock(new MockClock('2026-12-10 10:30:00', 'Europe/Madrid'));

        $now = $clock->now();

        self::assertSame('UTC', $now->getTimezone()->getName());
        self::assertSame('2026-12-10T09:30:00+00:00', $now->format(\DATE_ATOM));
    }
}
