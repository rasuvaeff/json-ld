<?php

declare(strict_types=1);

namespace Rasuvaeff\JsonLd\Tests;

use Rasuvaeff\JsonLd\Embed;
use Rasuvaeff\JsonLd\FrameOptions;
use Rasuvaeff\JsonLd\Framer;
use Rasuvaeff\JsonLd\Framing\EmbedSet;
use Rasuvaeff\JsonLd\Framing\FrameMatcher;
use Rasuvaeff\JsonLd\Framing\FramingRun;
use Rasuvaeff\JsonLd\JsonLd;
use Rasuvaeff\JsonLd\Rdf\Dataset;
use Rasuvaeff\JsonLd\Tests\Support\JsonLdDocuments;
use Rasuvaeff\PropertyTesting\ArbitraryInterface;
use Rasuvaeff\PropertyTesting\Classify;
use Rasuvaeff\PropertyTesting\Gen;
use Rasuvaeff\PropertyTesting\Property;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

#[Test]
#[Covers(Framer::class)]
#[Covers(FramingRun::class)]
#[Covers(FrameMatcher::class)]
#[Covers(EmbedSet::class)]
#[Covers(FrameOptions::class)]
final class FramingPropertyTest
{
    private const string CYCLE = '{"@context": {"ex": "http://example.com/"}, "@graph": [
        {"@id": "ex:a", "ex:p": {"@id": "ex:b"}},
        {"@id": "ex:b", "ex:p": {"@id": "ex:a"}, "ex:q": {"@id": "_:x"}},
        {"@id": "_:x", "ex:p": {"@id": "ex:a"}}
    ]}';

    /**
     * Framing with the wildcard frame `{}` reshapes the graph but neither
     * loses nor invents statements, whatever the embedding mode.
     *
     * @param array<array-key, mixed> $document
     */
    #[Property(runs: 200)]
    public function wildcardFramingPreservesRdf(array $document, Embed $embed): void
    {
        $framed = JsonLd::frame($document, [], frameOptions: new FrameOptions(embed: $embed, omitDefault: true));

        Classify::cover($embed === Embed::Always, 'always', 20);
        Classify::cover($embed === Embed::Once, 'once', 20);
        Classify::cover($embed === Embed::Never, 'never', 20);
        Classify::when(count(JsonLd::toRdf($document)->quads) > 3, 'more than three statements');

        Assert::same(self::statements(JsonLd::toRdf($framed)), self::statements(JsonLd::toRdf($document)));
    }

    /** @return array<string, ArbitraryInterface> */
    public static function wildcardFramingPreservesRdfGenerators(): array
    {
        return ['document' => JsonLdDocuments::document(), 'embed' => Gen::enum(Embed::class)];
    }

    public static function wildcardFramingPreservesRdfExamples(): iterable
    {
        foreach (Embed::cases() as $embed) {
            yield 'cycle through a blank node, ' . $embed->name => [json_decode(self::CYCLE, associative: true), $embed];
        }
    }

    /**
     * An explicit empty frame keeps only the keywords of every node.
     *
     * @param array<array-key, mixed> $document
     */
    #[Property(runs: 200)]
    public function explicitEmptyFrameKeepsOnlyKeywords(array $document): void
    {
        $framed = JsonLd::frame($document, ['@explicit' => true], frameOptions: new FrameOptions(omitGraph: false));
        $nodes = is_array($framed['@graph'] ?? null) ? $framed['@graph'] : [];

        Classify::when(count($nodes) > 1, 'several nodes');

        foreach ($nodes as $node) {
            Assert::same(array_diff(array_keys((array) $node), ['@id', '@type', '@index']), []);
        }
    }

    /** @return array<string, ArbitraryInterface> */
    public static function explicitEmptyFrameKeepsOnlyKeywordsGenerators(): array
    {
        return ['document' => JsonLdDocuments::document()];
    }

    /**
     * Canonical statements without duplicates: an embedded node repeats
     * statements the framed output already carries elsewhere.
     */
    private static function statements(Dataset $dataset): string
    {
        $lines = array_unique(explode("\n", trim(JsonLd::serializeNQuads($dataset))));
        sort($lines);

        return JsonLd::parseNQuads(implode("\n", $lines) . "\n")->canonicalNQuads();
    }
}
