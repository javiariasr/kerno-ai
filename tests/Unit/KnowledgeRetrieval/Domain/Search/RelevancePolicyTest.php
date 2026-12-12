<?php

declare(strict_types=1);

namespace App\Tests\Unit\KnowledgeRetrieval\Domain\Search;

use App\KnowledgeRetrieval\Domain\Search\Exception\InvalidRelevancePolicy;
use App\KnowledgeRetrieval\Domain\Search\RelevancePolicy;
use App\Tests\Support\KnowledgeRetrieval\RetrievedChunks;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Dotenv\Dotenv;

final class RelevancePolicyTest extends TestCase
{
    #[DataProvider('chunks')]
    public function testAcceptsBySimilarityOrExactCode(?float $similarity, bool $exactCode, bool $accepted): void
    {
        $policy = new RelevancePolicy();
        $chunk = RetrievedChunks::chunk(similarity: $similarity, exactCodeMatch: $exactCode);

        self::assertSame($accepted, $policy->accepts($chunk));
        self::assertSame($accepted, $policy->isAnswerable([$chunk]));
    }

    /**
     * @return iterable<string, array{?float, bool, bool}>
     */
    public static function chunks(): iterable
    {
        yield 'por debajo, sin código' => [0.6699, false, false];
        yield 'por debajo, con código' => [0.12, true, true];
        yield 'en el umbral' => [0.67, false, true];
        yield 'por encima' => [0.82, false, true];
        yield 'sin similitud (solo léxica), sin código' => [null, false, false];
        yield 'sin similitud (solo léxica), con código' => [null, true, true];
    }

    public function testTheConfiguredThresholdIsTheCalibratedOne(): void
    {
        $values = (new Dotenv())->parse((string) file_get_contents(\dirname(__DIR__, 5).'/.env'));

        self::assertSame(RelevancePolicy::DEFAULT_THRESHOLD, (float) ($values['CHAT_RELEVANCE_THRESHOLD'] ?? 0));
    }

    public function testOneRelevantChunkIsEnough(): void
    {
        $chunks = [RetrievedChunks::chunk(similarity: 0.5), RetrievedChunks::chunk(similarity: 0.7)];

        self::assertTrue((new RelevancePolicy())->isAnswerable($chunks));
        self::assertFalse((new RelevancePolicy(0.75))->isAnswerable($chunks));
    }

    public function testNothingFoundIsNotAnswerable(): void
    {
        self::assertFalse((new RelevancePolicy())->isAnswerable([]));
    }

    #[DataProvider('invalidThresholds')]
    public function testRejectsInvalidThresholds(float $threshold): void
    {
        $this->expectException(InvalidRelevancePolicy::class);

        new RelevancePolicy($threshold);
    }

    /**
     * @return iterable<string, array{float}>
     */
    public static function invalidThresholds(): iterable
    {
        yield 'cero' => [0.0];
        yield 'mayor que uno' => [1.01];
        yield 'NaN' => [\NAN];
    }

    public function testRefusalIsTheTextOfTheSpecification(): void
    {
        self::assertSame(
            'No dispongo de información autorizada en la documentación accesible para responder a esta consulta',
            RelevancePolicy::REFUSAL,
        );
    }
}
