<?php

declare(strict_types=1);

namespace Rasuvaeff\JsonLd\Tests;

use Rasuvaeff\JsonLd\Compactor;
use Rasuvaeff\JsonLd\DocumentExpansion;
use Rasuvaeff\JsonLd\Embed;
use Rasuvaeff\JsonLd\Exception\ErrorCode;
use Rasuvaeff\JsonLd\Exception\JsonLdException;
use Rasuvaeff\JsonLd\ExpansionRun;
use Rasuvaeff\JsonLd\FrameOptions;
use Rasuvaeff\JsonLd\Framer;
use Rasuvaeff\JsonLd\Framing\EmbedSet;
use Rasuvaeff\JsonLd\Framing\FrameMatcher;
use Rasuvaeff\JsonLd\Framing\FramingRun;
use Rasuvaeff\JsonLd\Json;
use Rasuvaeff\JsonLd\JsonLd;
use Rasuvaeff\JsonLd\Loader\MapContextLoader;
use Rasuvaeff\JsonLd\ProcessingOptions;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Test;

#[Test]
#[Covers(Framer::class)]
#[Covers(FramingRun::class)]
#[Covers(FrameMatcher::class)]
#[Covers(EmbedSet::class)]
#[Covers(Embed::class)]
#[Covers(FrameOptions::class)]
#[Covers(ExpansionRun::class)]
#[Covers(DocumentExpansion::class)]
#[Covers(Json::class)]
#[Covers(Compactor::class)]
#[Covers(JsonLd::class)]
final class FramingDetailsTest
{
    private const array CONTEXT = ['ex' => 'http://example.org/'];

    private const string LIBRARY = '{
        "@context": {"ex": "http://example.org/"},
        "@graph": [
            {"@id": "ex:lib", "@type": "ex:Library", "ex:contains": [{"@id": "ex:b2"}, {"@id": "ex:b1"}]},
            {"@id": "ex:b1", "@type": "ex:Book", "ex:title": "One"},
            {"@id": "ex:b2", "@type": "ex:Book", "ex:title": "Two", "ex:cites": {"@id": "ex:b1"}}
        ]
    }';

    public function outputFollowsCodePointOrder(): void
    {
        $framed = JsonLd::frame(self::LIBRARY, ['@context' => self::CONTEXT, '@type' => 'ex:Book']);

        Assert::same($framed, [
            '@context' => self::CONTEXT,
            '@graph' => [
                ['@id' => 'ex:b1', '@type' => 'ex:Book', 'ex:title' => 'One'],
                ['@id' => 'ex:b2', '@type' => 'ex:Book', 'ex:cites' => ['@id' => 'ex:b1', '@type' => 'ex:Book', 'ex:title' => 'One'], 'ex:title' => 'Two'],
            ],
        ]);
    }

    public function propertyValuesKeepDocumentOrderAndUnmatchedValuesAreDropped(): void
    {
        $frame = ['@context' => self::CONTEXT, '@type' => 'ex:Library', 'ex:contains' => ['ex:cites' => new \stdClass()]];

        Assert::same(JsonLd::frame(self::LIBRARY, $frame), [
            '@context' => self::CONTEXT,
            '@id' => 'ex:lib',
            '@type' => 'ex:Library',
            'ex:contains' => [
                '@id' => 'ex:b2',
                '@type' => 'ex:Book',
                'ex:cites' => ['@id' => 'ex:b1', '@type' => 'ex:Book', 'ex:title' => 'One'],
                'ex:title' => 'Two',
            ],
        ]);
    }

    #[DataProvider('embedProvider')]
    public function embedFlag(Embed $embed, mixed $cites): void
    {
        $frame = ['@context' => self::CONTEXT, '@type' => 'ex:Library', 'ex:contains' => ['@type' => 'ex:Book']];
        $framed = JsonLd::frame(self::LIBRARY, $frame, frameOptions: new FrameOptions(embed: $embed, omitDefault: true));
        /** @var array{'ex:contains': list<array<string, mixed>>} $framed */

        Assert::same($framed['ex:contains'][1] ?? null, $cites);
    }

    public static function embedProvider(): iterable
    {
        $book = ['@id' => 'ex:b1', '@type' => 'ex:Book', 'ex:title' => 'One'];

        yield 'always embeds again' => [Embed::Always, $book];
        yield 'once leaves a reference' => [Embed::Once, ['@id' => 'ex:b1']];
    }

    public function neverEmbedsAnything(): void
    {
        $frame = ['@context' => self::CONTEXT, '@type' => 'ex:Library'];
        $framed = JsonLd::frame(self::LIBRARY, $frame, frameOptions: new FrameOptions(embed: Embed::Never));

        Assert::same($framed['ex:contains'] ?? null, [['@id' => 'ex:b2'], ['@id' => 'ex:b1']]);
    }

    #[DataProvider('frameEmbedProvider')]
    public function embedKeywordInTheFrame(mixed $embed, mixed $contains): void
    {
        $frame = ['@context' => self::CONTEXT, '@type' => 'ex:Library', 'ex:contains' => ['@explicit' => true, '@embed' => $embed]];
        $framed = JsonLd::frame(self::LIBRARY, $frame);

        Assert::same($framed['ex:contains'] ?? null, $contains);
    }

    public static function frameEmbedProvider(): iterable
    {
        $references = [['@id' => 'ex:b2'], ['@id' => 'ex:b1']];

        yield 'true is @once' => [true, [['@id' => 'ex:b2', '@type' => 'ex:Book'], ['@id' => 'ex:b1', '@type' => 'ex:Book']]];
        yield 'false is @never' => [false, $references];
        yield '@never' => ['@never', $references];
        yield '@always' => ['@always', [['@id' => 'ex:b2', '@type' => 'ex:Book'], ['@id' => 'ex:b1', '@type' => 'ex:Book']]];
    }

    public function explicitOutputsFramedPropertiesOnly(): void
    {
        $frame = ['@context' => self::CONTEXT, '@type' => 'ex:Book', 'ex:title' => new \stdClass()];
        $framed = JsonLd::frame(self::LIBRARY, $frame, frameOptions: new FrameOptions(explicit: true));

        Assert::same($framed['@graph'] ?? null, [
            ['@id' => 'ex:b1', '@type' => 'ex:Book', 'ex:title' => 'One'],
            ['@id' => 'ex:b2', '@type' => 'ex:Book', 'ex:title' => 'Two'],
        ]);
    }

    public function requireAllNeedsEveryProperty(): void
    {
        $frame = ['@context' => self::CONTEXT, '@type' => 'ex:Book', 'ex:cites' => new \stdClass()];

        $any = JsonLd::frame(self::LIBRARY, $frame, frameOptions: new FrameOptions(omitDefault: true));
        $all = JsonLd::frame(self::LIBRARY, $frame + ['@requireAll' => true], frameOptions: new FrameOptions(omitDefault: true));
        $allByOption = JsonLd::frame(self::LIBRARY, $frame, frameOptions: new FrameOptions(requireAll: true, omitDefault: true));

        Assert::same(count((array) ($any['@graph'] ?? [])), 2);
        Assert::same($all['@id'] ?? null, 'ex:b2');
        Assert::same($allByOption['@id'] ?? null, 'ex:b2');
    }

    public function emptyObjectIsWildcardAndEmptyArrayMatchesNone(): void
    {
        $wildcard = JsonLd::frame(self::LIBRARY, ['@context' => self::CONTEXT, 'ex:cites' => new \stdClass()]);
        $none = JsonLd::frame(self::LIBRARY, ['@context' => self::CONTEXT, 'ex:cites' => [], '@explicit' => true], frameOptions: new FrameOptions(embed: Embed::Never));

        Assert::same($wildcard['@id'] ?? null, 'ex:b2');
        Assert::same($none['@graph'] ?? null, [
            ['@id' => 'ex:b1', '@type' => 'ex:Book', 'ex:cites' => null],
            ['@id' => 'ex:lib', '@type' => 'ex:Library', 'ex:cites' => null],
        ]);
    }

    public function inlineJsonKeepsEmptyObjectsApartFromEmptyArrays(): void
    {
        $wildcard = JsonLd::frame(self::LIBRARY, '{"@context": {"ex": "http://example.org/"}, "ex:cites": {}}');
        $none = JsonLd::frame(self::LIBRARY, '{"@context": {"ex": "http://example.org/"}, "@type": [], "ex:title": {}}');

        Assert::same($wildcard['@id'] ?? null, 'ex:b2');
        Assert::same($none, ['@context' => self::CONTEXT]);
    }

    public function defaultsFillMissingProperties(): void
    {
        $frame = [
            '@context' => self::CONTEXT,
            '@type' => 'ex:Book',
            'ex:cites' => ['@default' => 'nothing'],
            'ex:note' => ['@default' => '@null'],
            'ex:skip' => ['@omitDefault' => true],
        ];
        $framed = JsonLd::frame(self::LIBRARY, $frame, frameOptions: new FrameOptions(embed: Embed::Never));
        /** @var array{'@graph': list<array<string, mixed>>} $framed */

        Assert::same($framed['@graph'][0], ['@id' => 'ex:b1', '@type' => 'ex:Book', 'ex:title' => 'One', 'ex:cites' => 'nothing', 'ex:note' => null]);
        Assert::same($framed['@graph'][1]['ex:cites'], ['@id' => 'ex:b1']);
    }

    public function defaultType(): void
    {
        $framed = JsonLd::frame(
            '{"@id": "http://example.org/x", "http://example.org/p": "v"}',
            ['@context' => self::CONTEXT, '@type' => ['@default' => 'ex:Thing']],
        );

        Assert::same($framed, ['@context' => self::CONTEXT, '@id' => 'ex:x', 'ex:p' => 'v', '@type' => 'ex:Thing']);
    }

    public function omitGraphFalseAlwaysWrapsInGraph(): void
    {
        $frame = ['@context' => self::CONTEXT, '@type' => 'ex:Library', '@explicit' => true];

        Assert::same(
            JsonLd::frame(self::LIBRARY, $frame, frameOptions: new FrameOptions(omitGraph: false)),
            ['@context' => self::CONTEXT, '@graph' => [['@id' => 'ex:lib', '@type' => 'ex:Library']]],
        );
        Assert::same(
            JsonLd::frame(self::LIBRARY, ['@context' => self::CONTEXT, '@type' => 'ex:None'], frameOptions: new FrameOptions(omitGraph: false)),
            ['@context' => self::CONTEXT, '@graph' => []],
        );
        Assert::same(JsonLd::frame(self::LIBRARY, ['@context' => self::CONTEXT, '@type' => 'ex:None']), ['@context' => self::CONTEXT]);
    }

    public function blankNodeIdentifiersArePrunedWhenUsedOnce(): void
    {
        $input = '{"@context": {"ex": "http://example.org/"}, "@id": "ex:a", "ex:p": {"ex:q": "v"}, "ex:r": {"@id": "_:shared"}, "ex:s": {"@id": "_:shared"}}';
        $frame = ['@context' => self::CONTEXT, '@id' => 'ex:a'];

        $pruned = JsonLd::frame($input, $frame);
        $kept = JsonLd::frame($input, $frame, frameOptions: new FrameOptions(pruneBlankNodeIdentifiers: false));

        Assert::same($pruned['ex:p'] ?? null, ['ex:q' => 'v']);
        Assert::same($kept['ex:p'] ?? null, ['@id' => '_:b0', 'ex:q' => 'v']);
        Assert::same($pruned['ex:r'] ?? null, ['@id' => '_:b1']);
        Assert::same($pruned['ex:s'] ?? null, ['@id' => '_:b1']);
    }

    public function nodePatternsResolveInsideTheFramedNamedGraph(): void
    {
        $input = '{
            "@context": {"ex": "http://example.org/"},
            "@id": "ex:g",
            "@graph": [
                {"@id": "ex:a", "ex:p": {"@id": "ex:b"}},
                {"@id": "ex:b", "@type": "ex:T"},
                {"@id": "ex:c", "ex:p": {"@id": "ex:d"}}
            ]
        }';
        $frame = ['@context' => self::CONTEXT, '@id' => 'ex:g', '@graph' => ['ex:p' => ['@id' => 'ex:b']]];

        Assert::same(JsonLd::frame($input, $frame), [
            '@context' => self::CONTEXT,
            '@id' => 'ex:g',
            '@graph' => [['@id' => 'ex:a', 'ex:p' => ['@id' => 'ex:b', '@type' => 'ex:T']]],
        ]);
    }

    public function reverseFramesEmbedReferringNodes(): void
    {
        $frame = ['@context' => self::CONTEXT, '@id' => 'ex:b1', '@reverse' => ['ex:contains' => ['@explicit' => true]]];

        Assert::same(JsonLd::frame(self::LIBRARY, $frame), [
            '@context' => self::CONTEXT,
            '@id' => 'ex:b1',
            '@type' => 'ex:Book',
            'ex:title' => 'One',
            '@reverse' => ['ex:contains' => ['@id' => 'ex:lib', '@type' => 'ex:Library']],
        ]);
    }

    public function frameLoadedThroughTheLoader(): void
    {
        $options = new ProcessingOptions(loader: new MapContextLoader([
            'https://example.org/frame' => ['@context' => self::CONTEXT, '@type' => 'ex:Library', '@explicit' => true],
        ]));

        Assert::same(
            JsonLd::frame(self::LIBRARY, 'https://example.org/frame', $options),
            ['@context' => self::CONTEXT, '@id' => 'ex:lib', '@type' => 'ex:Library'],
        );
    }

    public function frameWithoutContextStaysExpanded(): void
    {
        Assert::same(
            JsonLd::frame(self::LIBRARY, ['@type' => 'http://example.org/Library', '@explicit' => true]),
            ['@id' => 'http://example.org/lib', '@type' => 'http://example.org/Library'],
        );
    }

    #[DataProvider('invalidProvider')]
    public function invalidFrames(string|array $frame, ErrorCode $code): void
    {
        $caught = null;

        try {
            JsonLd::frame(self::LIBRARY, $frame);
        } catch (JsonLdException $exception) {
            $caught = $exception->errorCode();
        }

        Assert::same($caught, $code);
    }

    public static function invalidProvider(): iterable
    {
        yield 'list of frames' => ['[{"@type": "http://example.org/A"}, {}]', ErrorCode::InvalidFrame];
        yield 'blank node @id' => [['@id' => '_:x'], ErrorCode::InvalidFrame];
        yield 'relative @id' => [['@id' => 'x'], ErrorCode::InvalidFrame];
        yield 'blank node @type' => [['@type' => '_:T'], ErrorCode::InvalidFrame];
        yield 'unknown @embed' => [['@embed' => '@sometimes'], ErrorCode::InvalidEmbedValue];
        yield '@embed of 1.0' => [['@embed' => '@last'], ErrorCode::InvalidEmbedValue];
        yield 'non-string @id' => [['@id' => 5], ErrorCode::InvalidIdValue];
        yield 'map @type without @default' => [['@type' => ['x' => 'y']], ErrorCode::InvalidTypeValue];
    }

    public function jsonTypeIsAllowedInFrames(): void
    {
        Assert::same(JsonLd::frame(self::LIBRARY, ['@type' => '@json']), []);
    }

    public function markEmptyObjectsTurnsObjectsIntoMaps(): void
    {
        $object = new \stdClass();
        $object->a = new \stdClass();
        $object->b = [new \stdClass(), 1];

        Assert::same(Json::markEmptyObjects($object), [
            'a' => [ExpansionRun::EMPTY => true],
            'b' => [[ExpansionRun::EMPTY => true], 1],
        ]);
        Assert::same(Json::decode('{"a": {}, "b": []}', markEmptyObjects: true), ['a' => [ExpansionRun::EMPTY => true], 'b' => []]);
        Assert::same(Json::decode('{"a": {}}'), ['a' => []]);
    }
}
