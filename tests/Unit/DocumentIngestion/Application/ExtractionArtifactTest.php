<?php

declare(strict_types=1);

namespace App\Tests\Unit\DocumentIngestion\Application;

use App\DocumentIngestion\Application\Processing\ExtractionArtifact;
use App\Tests\Support\DocumentIngestion\DoclingFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ExtractionArtifactTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function fixtures(): iterable
    {
        foreach (array_keys(DoclingFixture::FORMATS) as $name) {
            yield $name => [$name];
        }
    }

    #[DataProvider('fixtures')]
    public function testRoundTripKeepsEveryElement(string $fixture): void
    {
        $document = DoclingFixture::extracted($fixture);

        self::assertEquals($document, ExtractionArtifact::decode(ExtractionArtifact::encode($document, 3), 3));
    }

    public function testArtifactOfAnotherGenerationIsIgnored(): void
    {
        $json = ExtractionArtifact::encode(DoclingFixture::extracted('docx'), 1);

        self::assertNull(ExtractionArtifact::decode($json, 2));
    }

    public function testUnreadableArtifactIsIgnored(): void
    {
        self::assertNull(ExtractionArtifact::decode('{no es json', 1));
        self::assertNull(ExtractionArtifact::decode('{"schema":1,"generation":1,"elements":[{"type":"heading","text":"","level":1}]}', 1));
        self::assertNull(ExtractionArtifact::decode('{"schema":1,"generation":1,"elements":[{"type":"desconocido","text":"x"}]}', 1));
        self::assertNull(ExtractionArtifact::decode('{"schema":1,"generation":1,"elements":[{"type":"table","rows":[]}]}', 1));
    }
}
