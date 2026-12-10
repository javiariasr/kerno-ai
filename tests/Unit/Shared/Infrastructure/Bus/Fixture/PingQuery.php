<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Bus\Fixture;

use App\Shared\Application\Bus\Query;

/**
 * @implements Query<string>
 */
final readonly class PingQuery implements Query
{
}
