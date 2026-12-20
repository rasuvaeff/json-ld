<?php

declare(strict_types=1);

namespace Rasuvaeff\JsonLd\Tests;

use Rasuvaeff\JsonLd\Compactor;
use Rasuvaeff\JsonLd\DocumentExpansion;
use Rasuvaeff\JsonLd\Embed;
use Rasuvaeff\JsonLd\Exception\JsonLdException;
use Rasuvaeff\JsonLd\ExpansionRun;
use Rasuvaeff\JsonLd\FrameOptions;
use Rasuvaeff\JsonLd\Framer;
use Rasuvaeff\JsonLd\Framing\EmbedSet;
use Rasuvaeff\JsonLd\Framing\FrameMatcher;
use Rasuvaeff\JsonLd\Framing\FramingRun;
use Rasuvaeff\JsonLd\Json;
use Rasuvaeff\JsonLd\JsonLd;
use Rasuvaeff\JsonLd\ProcessingOptions;
use Rasuvaeff\JsonLd\Tests\Support\FixtureContextLoader;
use Rasuvaeff\JsonLd\Tests\Support\W3cManifest;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Test;

#[Test]
#[Covers(Framer::class)]
#[Covers(FramingRun::class)]
#[Covers(FrameMatcher::class)]
#[Covers(FrameOptions::class)]
#[Covers(EmbedSet::class)]
#[Covers(Embed::class)]
#[Covers(ExpansionRun::class)]
#[Covers(DocumentExpansion::class)]
#[Covers(Json::class)]
#[Covers(Compactor::class)]
#[Covers(JsonLd::class)]
final class W3cFrameTest
{
    private const string BASE_IRI = 'https://w3c.github.io/json-ld-framing/tests/';

    /**
     * Cases not run, keyed by manifest id, with the reason.
     *
     * @var array<string, string>
     */
    private const array SKIPPED = [
        '#t0045' => 'expected output has the language tag "R" lowercased to "r": JSON-LD 1.1 expansion MAY normalize tags, this processor keeps them as written; lowercasing would change expand/compact/toRdf output (the value pattern itself matches)',
    ];

    /**
     * Cases W3cManifest never yields: they run in JSON-LD 1.0 processing mode
     * (`processingMode`/`specVersion` json-ld-1.0), which the processor does
     * not implement. Pinned here so that the suite total stays explicit.
     *
     * @var array<string, string>
     */
    private const array JSON_LD_10 = [
        '#t0001' => 'processingMode json-ld-1.0: Library framing example',
        '#t0002' => 'processingMode json-ld-1.0: reframe w/extra CURIE value.',
        '#t0003' => 'processingMode json-ld-1.0: reframe (null)',
        '#t0004' => 'processingMode json-ld-1.0: reframe (type)',
        '#t0005' => 'processingMode json-ld-1.0: reframe (explicit)',
        '#t0006' => 'processingMode json-ld-1.0: reframe (non-explicit)',
        '#t0007' => 'processingMode json-ld-1.0: input has multiple types',
        '#t0008' => 'processingMode json-ld-1.0: array framing cases',
        '#t0009' => 'processingMode json-ld-1.0: default value',
        '#t0010' => 'specVersion json-ld-1.0: property CURIE conflict',
        '#t0016' => 'processingMode json-ld-1.0: Use @type in ducktype filter',
        '#t0017' => 'processingMode json-ld-1.0: Non-flat input',
        '#t0018' => 'processingMode json-ld-1.0: no frame @context but @graph output',
        '#t0020' => 'processingMode json-ld-1.0: Blank nodes in an array',
        '#t0021' => 'processingMode json-ld-1.0: Blank nodes in @type',
        '#t0022' => 'processingMode json-ld-1.0: Match on @id',
        '#t0046' => 'processingMode json-ld-1.0: Merge graphs if no outer @graph is used',
        '#t0049' => 'processingMode json-ld-1.0: Merge one graph and deep preserve another',
        '#t0059' => 'processingMode json-ld-1.0: @embed: @last replaces previous embed values with node reference',
    ];

    /**
     * @param array<string, mixed> $option
     */
    #[DataProvider('suiteProvider')]
    public function case(mixed $input, mixed $frame, mixed $expected, ?string $expectedError, string $base, array $option): void
    {
        $options = new ProcessingOptions(base: $base, documentUrl: $base, loader: new FixtureContextLoader());
        $frameOptions = new FrameOptions(omitGraph: ($option['omitGraph'] ?? true) !== false);
        $document = is_string($input) ? $input : (array) $input;
        $frame = is_string($frame) ? $frame : (array) $frame;

        if ($expectedError !== null) {
            $message = null;

            try {
                JsonLd::frame($document, $frame, $options, $frameOptions);
            } catch (JsonLdException $exception) {
                $message = $exception->errorCode()->value;
            }

            Assert::same($message, $expectedError);

            return;
        }

        $result = JsonLd::frame($document, $frame, $options, $frameOptions);

        Assert::same(W3cExpandTest::canonical($result), W3cExpandTest::canonical($expected));
    }

    public function onlyJsonLd10CasesAreLeftOut(): void
    {
        $manifest = Json::decode((string) file_get_contents(__DIR__ . '/fixtures/w3c/frame-manifest.jsonld'));
        $all = array_map(static fn(array $case): string => (string) $case['@id'], $manifest['sequence']);
        $run = array_map(static fn(array $case): string => $case['id'], iterator_to_array((new W3cManifest())->cases('frame'), preserve_keys: false));
        $left = array_values(array_diff($all, $run));

        Assert::same($left, array_keys(self::JSON_LD_10));
        Assert::same(count($all), 92);
        Assert::same(count($run), 73);
        Assert::same(count($run) - count(self::SKIPPED), 72);
        Assert::same(array_values(array_diff(array_keys(self::SKIPPED), $run)), []);
    }

    public static function suiteProvider(): iterable
    {
        foreach ((new W3cManifest())->cases('frame') as $name => $case) {
            if (isset(self::SKIPPED[$case['id']])) {
                continue;
            }

            yield $case['id'] . ' ' . $name => [
                $case['input'],
                $case['frame'],
                $case['expected'],
                $case['expectedError'],
                self::BASE_IRI . substr((string) $case['documentUrl'], strlen(FixtureContextLoader::BASE_IRI)),
                $case['option'],
            ];
        }
    }
}
