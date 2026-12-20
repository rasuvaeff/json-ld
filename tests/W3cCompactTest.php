<?php

declare(strict_types=1);

namespace Rasuvaeff\JsonLd\Tests;

use Rasuvaeff\JsonLd\Compaction\InverseContext;
use Rasuvaeff\JsonLd\Compaction\IriCompactor;
use Rasuvaeff\JsonLd\Compaction\RelativeIri;
use Rasuvaeff\JsonLd\Compaction\ValueCompactor;
use Rasuvaeff\JsonLd\Compaction\Values;
use Rasuvaeff\JsonLd\Compactor;
use Rasuvaeff\JsonLd\Exception\JsonLdException;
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
#[Covers(Compactor::class)]
#[Covers(InverseContext::class)]
#[Covers(IriCompactor::class)]
#[Covers(ValueCompactor::class)]
#[Covers(RelativeIri::class)]
#[Covers(Values::class)]
#[Covers(JsonLd::class)]
#[Covers(ProcessingOptions::class)]
final class W3cCompactTest
{
    /**
     * Cases not run, keyed by manifest id, with the reason.
     *
     * @var array<string, string>
     */
    private const array SKIPPED = [];

    /**
     * Cases W3cManifest never yields: they run in JSON-LD 1.0 processing mode
     * (`processingMode`/`specVersion` json-ld-1.0), which the processor does
     * not implement. Pinned here so that the suite total stays explicit.
     *
     * @var array<string, string>
     */
    private const array JSON_LD_10 = [
        '#t0038' => 'specVersion json-ld-1.0: 1.0 index map round-tripping',
        '#t0075' => 'processingMode json-ld-1.0: relative fragment identifier compaction of 1.0',
        '#t0106' => 'processingMode json-ld-1.0: @type with @container @set stays a string in 1.0',
        '#te001' => 'specVersion json-ld-1.0: lists of lists are an error only in 1.0',
        '#tep05' => 'processingMode json-ld-1.0: conflict with @version 1.1',
        '#tep07' => 'processingMode json-ld-1.0: @prefix rejected in 1.0',
        '#tep10' => 'processingMode json-ld-1.0: @nest rejected in 1.0',
        '#tep11' => 'processingMode json-ld-1.0: scoped @context rejected in 1.0',
        '#tep12' => 'processingMode json-ld-1.0: array @container rejected in 1.0',
        '#tep13' => 'processingMode json-ld-1.0: @container @id rejected in 1.0',
        '#tep14' => 'processingMode json-ld-1.0: @container @type rejected in 1.0',
        '#tep15' => 'processingMode json-ld-1.0: @container @graph rejected in 1.0',
        '#tp001' => 'processingMode json-ld-1.0: compact IRIs from expanded term definitions in 1.0',
    ];

    /**
     * @param array<string, mixed> $option
     */
    #[DataProvider('suiteProvider')]
    public function case(mixed $input, mixed $context, mixed $expected, ?string $expectedError, ?string $base, ?string $documentUrl, array $option): void
    {
        $options = new ProcessingOptions(
            base: $base,
            documentUrl: $documentUrl,
            loader: new FixtureContextLoader(),
            compactArrays: ($option['compactArrays'] ?? true) !== false,
            compactToRelative: ($option['compactToRelative'] ?? true) !== false,
        );
        $document = is_string($input) ? $input : (array) $input;
        /** @var string|array<mixed>|null $context */

        if ($expectedError !== null) {
            $message = null;

            try {
                JsonLd::compact($document, $context, $options);
            } catch (JsonLdException $exception) {
                $message = $exception->errorCode()->value;
            }

            Assert::same($message, $expectedError);

            return;
        }

        $result = JsonLd::compact($document, $context, $options);

        Assert::same(W3cExpandTest::canonical($result), W3cExpandTest::canonical($expected));
    }

    public function onlyJsonLd10CasesAreLeftOut(): void
    {
        $manifest = Json::decode((string) file_get_contents(__DIR__ . '/fixtures/w3c/compact-manifest.jsonld'));
        $all = array_map(static fn(array $case): string => (string) $case['@id'], $manifest['sequence']);
        $run = array_map(static fn(array $case): string => $case['id'], iterator_to_array((new W3cManifest())->cases('compact'), preserve_keys: false));
        $left = array_values(array_diff($all, $run));

        Assert::same($left, array_keys(self::JSON_LD_10));
        Assert::same(count($run), 234);
    }

    public static function suiteProvider(): iterable
    {
        foreach ((new W3cManifest())->cases('compact') as $name => $case) {
            if (isset(self::SKIPPED[$case['id']])) {
                continue;
            }

            yield $case['id'] . ' ' . $name => [
                $case['input'],
                $case['context'],
                $case['expected'],
                $case['expectedError'],
                $case['base'],
                $case['documentUrl'],
                $case['option'],
            ];
        }
    }
}
