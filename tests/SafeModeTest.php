<?php

declare(strict_types=1);

namespace Rasuvaeff\JsonLd\Tests;

use Rasuvaeff\JsonLd\DocumentExpansion;
use Rasuvaeff\JsonLd\Exception\DataLossException;
use Rasuvaeff\JsonLd\Exception\ErrorCode;
use Rasuvaeff\JsonLd\Exception\JsonLdException;
use Rasuvaeff\JsonLd\ExpansionRun;
use Rasuvaeff\JsonLd\Json;
use Rasuvaeff\JsonLd\JsonLd;
use Rasuvaeff\JsonLd\Loader\MapContextLoader;
use Rasuvaeff\JsonLd\NodeMap;
use Rasuvaeff\JsonLd\ProcessingOptions;
use Rasuvaeff\JsonLd\Rdf\FromRdf;
use Rasuvaeff\JsonLd\Rdf\ToRdf;
use Rasuvaeff\JsonLd\RdfDirection;
use Rasuvaeff\JsonLd\Tests\Support\DatasetGenerators;
use Rasuvaeff\JsonLd\Tests\Support\FixtureContextLoader;
use Rasuvaeff\JsonLd\Tests\Support\W3cManifest;
use Rasuvaeff\PropertyTesting\Property;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Test;

#[Test]
#[Covers(ExpansionRun::class)]
#[Covers(DocumentExpansion::class)]
#[Covers(JsonLd::class)]
#[Covers(Json::class)]
#[Covers(ProcessingOptions::class)]
#[Covers(NodeMap::class)]
#[Covers(DataLossException::class)]
#[Covers(FromRdf::class)]
#[Covers(ToRdf::class)]
final class SafeModeTest
{
    private const string RDF = 'http://www.w3.org/1999/02/22-rdf-syntax-ns#';

    #[DataProvider('expansionLossProvider')]
    public function expansionNamesWhatItWouldDrop(string $document, string $reason, string $pointer): void
    {
        JsonLd::expand($document);

        $loss = self::loss(static fn(): array => JsonLd::expand($document, new ProcessingOptions(safe: true)));

        Assert::same($loss?->getMessage(), sprintf('data loss: %s at "%s"', $reason, $pointer));
        Assert::same($loss?->pointer, $pointer);
        Assert::same($loss?->errorCode(), ErrorCode::DataLoss);
    }

    public static function expansionLossProvider(): iterable
    {
        yield 'undefined term' => ['{"http://e/p": 1, "name": "x"}', '"name" does not expand to an IRI', '/name'];
        yield 'term set to null' => ['{"@context": {"@vocab": "http://e/", "a": null}, "a": 1}', '"a" does not expand to an IRI', '/a'];
        yield 'reserved word' => ['{"@foo": 1}', '"@foo" does not expand to an IRI', '/@foo'];
        yield 'context keyword in a node' => ['{"@vocab": "http://e/"}', '"@vocab" does not expand to an IRI', '/@vocab'];
        yield 'keyword without meaning' => ['{"@none": 1}', '@none has no meaning here', '/@none'];
        yield 'nested node' => ['{"http://e/p": [{"@id": "http://e/a"}, {"b": 1}]}', '"b" does not expand to an IRI', '/http:~1~1e~1p/1/b'];
        yield 'after a deeper element' => ['{"http://e/p": [[{"http://e/q": [1]}], {"b": 1}]}', '"b" does not expand to an IRI', '/http:~1~1e~1p/1/b'];
        yield 'after a list' => ['{"http://e/p": [1, 2], "b": 1}', '"b" does not expand to an IRI', '/b'];
        yield 'escaped key' => ['{"a~b/c": 1}', '"a~b/c" does not expand to an IRI', '/a~0b~1c'];
        yield 'nested properties' => ['{"@nest": {"a": 1}}', '"a" does not expand to an IRI', '/@nest/a'];
        yield 'list of nested properties' => ['{"@nest": [{"http://e/p": 1}, {"a": 1}]}', '"a" does not expand to an IRI', '/@nest/1/a'];
        yield 'first of two nests' => ['{"@context": {"n": "@nest"}, "n": {"a": 1}, "@nest": {"http://e/p": 1}}', '"a" does not expand to an IRI', '/n/a'];
        yield 'id that looks like a keyword' => ['{"@id": "@foo", "http://e/p": 1}', '"@foo" does not expand to an IRI', '/@id'];
        yield 'reference that looks like a keyword' => ['{"@context": {"p": {"@id": "http://e/p", "@type": "@id"}}, "p": "@foo"}', '"@foo" does not expand to an IRI', '/p'];
        yield 'vocabulary reference that looks like a keyword' => ['{"@context": {"p": {"@id": "http://e/p", "@type": "@vocab"}}, "p": "@foo"}', '"@foo" does not expand to an IRI', '/p'];
        yield 'top-level scalar' => ['[{"http://e/p": 1}, "x"]', 'a value that belongs to no node', '/1'];
        yield 'top-level value object' => ['[{"@value": "x"}]', 'a value that belongs to no node', '/0'];
        yield 'top-level list' => ['{"@list": ["x"]}', 'a list that belongs to no node', '/@list'];
        yield 'value in a graph' => ['{"@graph": [{"@value": "x"}]}', 'a value that belongs to no node', '/@graph/0'];
        yield 'scalar in a graph' => ['{"@graph": ["x"]}', 'a value that belongs to no node', '/@graph/0'];
        yield 'node with only an id' => ['{"@graph": [{"@id": "http://e/a"}]}', 'a node with nothing but @id', '/@graph/0'];
        yield 'language without a value' => ['{"http://e/p": {"@language": "en"}}', 'an object with nothing but @language', '/http:~1~1e~1p'];
        yield 'index of a set' => ['{"http://e/p": {"@set": [1], "@index": "a"}}', 'the @index of a set', '/http:~1~1e~1p'];
        yield 'type map key' => ['{"@context": {"p": {"@id": "http://e/p", "@container": "@type"}}, "p": {"@foo": {"@id": "http://e/a"}}}', '"@foo" does not expand to an IRI', '/p/@foo'];
        yield 'id map key' => ['{"@context": {"p": {"@id": "http://e/p", "@container": "@id"}}, "p": {"@foo": {"http://e/q": 1}}}', '"@foo" does not expand to an IRI', '/p/@foo'];
        yield 'id map key beside another id' => ['{"@context": {"p": {"@id": "http://e/p", "@container": "@id"}}, "p": {"http://e/a": {"@id": "http://e/b"}}}', 'the map key "http://e/a", because the item names itself differently', '/p/http:~1~1e~1a'];
        yield 'index map key beside another index' => ['{"@context": {"p": {"@id": "http://e/p", "@container": "@index"}}, "p": {"a": {"@value": 1, "@index": "b"}}}', 'the map key "a", because the item names itself differently', '/p/a'];
        yield 'index property set to null' => ['{"@context": [{"i": "http://e/i", "p": {"@id": "http://e/p", "@container": "@index", "@index": "i"}}, {"i": null}], "p": {"a": {"@id": "http://e/a"}}}', '"i" does not expand to an IRI', '/p/a'];
        yield 'single value of an index map' => ['{"@context": {"p": {"@id": "http://e/p", "@container": "@index"}}, "p": {"a": {"b": 1}}}', '"b" does not expand to an IRI', '/p/a/b'];
        yield 'list in an index map' => ['{"@context": {"p": {"@id": "http://e/p", "@container": "@index"}}, "p": {"a": [1, {"b": 1}]}}', '"b" does not expand to an IRI', '/p/a/1/b'];
        yield 'after an index map' => ['{"@context": {"p": {"@id": "http://e/p", "@container": "@index"}}, "p": {"a": 1}, "b": 1}', '"b" does not expand to an IRI', '/b'];
        yield 'empty object' => ['{"http://e/p": [1, {}]}', 'an object that PHP arrays cannot tell from a list', '/http:~1~1e~1p/1'];
        yield 'object with list keys' => ['{"http://e/p": {"@type": "@json", "@value": {"0": "a", "1": "b"}}}', 'an object that PHP arrays cannot tell from a list', '/http:~1~1e~1p/@value'];
        yield 'empty object beside a key PHP objects refuse' => ['{"http://e/p": {"@type": "@json", "@value": {"\u0000a": 1, "b": {}}}}', 'an object key that starts with U+0000 hides what PHP arrays would lose', ''];
        yield 'document with list keys' => ['{"0": {"http://e/p": 1}}', 'an object that PHP arrays cannot tell from a list', ''];
    }

    #[DataProvider('completeProvider')]
    public function whatLosesNothingPasses(string $document): void
    {
        Assert::same(JsonLd::expand($document, new ProcessingOptions(safe: true)), JsonLd::expand($document));
        Assert::true(JsonLd::toRdf($document, new ProcessingOptions(safe: true))->equals(JsonLd::toRdf($document)));
    }

    public static function completeProvider(): iterable
    {
        yield 'nothing' => [' { } '];
        yield 'empty list' => ['[]'];
        yield 'nulls' => ['{"http://e/p": [null, 1, {"@value": null}], "http://e/q": null}'];
        yield 'empty property of a relative node' => ['{"@id": "a", "http://e/p": []}'];
        yield 'relative index only' => ['{"@id": "a", "@index": "b", "http://e/p": []}'];
        yield 'empty blank property' => ['{"_:p": []}'];
        yield 'index of a node' => ['{"@index": "a", "http://e/p": {"@value": 1, "@index": "b"}}'];
        yield 'index map repeating the index' => ['{"@context": {"p": {"@id": "http://e/p", "@container": "@index"}}, "p": {"a": {"@value": 1, "@index": "a"}, "@none": 2}}'];
        yield 'id map repeating the id' => ['{"@context": {"@base": "http://e/", "p": {"@id": "http://e/p", "@container": "@id"}}, "p": {"a": {"@id": "http://e/a", "http://e/q": 1}, "@none": {"@id": "http://e/b"}}}'];
        yield 'type map' => ['{"@context": {"@vocab": "http://e/", "p": {"@container": "@type"}}, "p": {"T": {"@id": "http://e/a"}}}'];
        yield 'keys that only look like a list' => ['{"http://e/p": {"@type": "@json", "@value": {"1": "a"}}}'];
        yield 'set, list and reverse' => ['{"http://e/p": {"@set": [1]}, "http://e/q": {"@list": [1, [2]]}, "@reverse": {"http://e/r": {"@id": "http://e/a"}}}'];
        yield 'named graph' => ['{"@id": "http://e/g", "@graph": [{"@id": "http://e/a", "@type": "http://e/T"}]}'];
    }

    #[DataProvider('rdfLossProvider')]
    public function rdfConversionNamesWhatItWouldSkip(string $document, string $reason): void
    {
        $options = new ProcessingOptions(safe: true);
        JsonLd::expand($document, $options);
        JsonLd::toRdf($document);

        $loss = self::loss(static fn(): object => JsonLd::toRdf($document, $options));

        Assert::same($loss?->getMessage(), 'data loss: ' . $reason);
        Assert::null($loss?->pointer);
    }

    public static function rdfLossProvider(): iterable
    {
        yield 'relative subject' => ['{"@id": "a", "http://e/p": 1}', 'node "a" is not named by an absolute IRI'];
        yield 'relative graph' => ['{"@id": "a", "@graph": [{"@id": "http://e/a", "http://e/p": 1}]}', 'graph "a" is not named by an absolute IRI'];
        yield 'relative type' => ['{"@id": "http://e/a", "@type": "T"}', 'type "T" of "http://e/a" is not an absolute IRI'];
        yield 'blank property' => ['{"@id": "http://e/a", "_:p": 1}', 'property "_:b0" of "http://e/a" is a blank node, which only generalized RDF allows'];
        yield 'malformed property' => ['{"@id": "http://e/a", "http://e/a b": 1}', 'property "http://e/a b" of "http://e/a" is not an absolute IRI'];
        yield 'relative reference' => ['{"@id": "http://e/a", "http://e/p": {"@id": "b"}}', 'reference "b" is not an absolute IRI'];
        yield 'relative reference in a list' => ['{"@id": "http://e/a", "http://e/p": {"@list": [{"@id": "b"}]}}', 'reference "b" is not an absolute IRI'];
        yield 'language tag' => ['{"@id": "http://e/a", "http://e/p": {"@value": "x", "@language": "a b"}}', 'language tag "a b" is not well-formed'];
        yield 'direction' => ['{"@id": "http://e/a", "http://e/p": {"@value": "x", "@direction": "rtl"}}', 'a base direction needs the rdfDirection option'];
        yield 'language of a node' => ['{"@id": "http://e/a", "@language": "en", "http://e/p": 1}', '@language of "http://e/a" has no RDF form'];
    }

    public function withoutTheOptionOnlyTheLossItselfIsSkipped(): void
    {
        $quads = JsonLd::toRdf('{"@id": "http://e/a", "@language": "en", "http://e/p": 1}')->quads;

        Assert::same(count($quads), 1);
    }

    public function aGraphThatSaysNothingNeedsNoName(): void
    {
        $dataset = JsonLd::toRdf('{"@id": "g", "@graph": [{"@id": "http://e/a", "http://e/p": []}]}', new ProcessingOptions(safe: true));

        Assert::same($dataset->quads, []);
    }

    public function theDeepestAllowedObjectIsChecked(): void
    {
        $document = '{"http://e/p": {"http://e/q": {}}}';
        $loss = self::loss(static fn(): array => JsonLd::expand($document, new ProcessingOptions(maxDepth: 3, safe: true)));

        Assert::same($loss?->pointer, '/http:~1~1e~1p/http:~1~1e~1q');
        Assert::null(self::loss(static fn(): array => JsonLd::expand('{"http://e/p": {"http://e/q": 1}}', new ProcessingOptions(maxDepth: 2, safe: true))));
    }

    public function optionsOfTheRdfConversionLiftALoss(): void
    {
        $options = new ProcessingOptions(safe: true);

        Assert::count(JsonLd::toRdf('{"_:p": 1}', $options, produceGeneralizedRdf: true)->quads, 1);
        Assert::count(JsonLd::toRdf('{"http://e/p": {"@value": "x", "@direction": "rtl"}}', $options, rdfDirection: RdfDirection::I18nDatatype)->quads, 1);
        Assert::count(JsonLd::toRdf('{"http://e/p": {"@value": "x", "@direction": "rtl"}}', $options, rdfDirection: RdfDirection::CompoundLiteral)->quads, 3);
    }

    public function everyOperationObeysTheOption(): void
    {
        $options = new ProcessingOptions(safe: true);

        foreach ([
            static fn(): array => JsonLd::compact('{"a": 1}', '{}', $options),
            static fn(): array => JsonLd::flatten('{"a": 1}', $options),
            static fn(): array => JsonLd::frame('{"a": 1}', '{}', $options),
            static fn(): object => JsonLd::document('{"a": 1}', $options),
        ] as $operation) {
            Assert::same(self::loss($operation)?->pointer, '/a');
        }
    }

    public function contextsAndFramesAreNotData(): void
    {
        $options = new ProcessingOptions(safe: true);
        $document = '{"@id": "http://e/a", "http://e/p": 1}';

        Assert::same(JsonLd::compact($document, '{}', $options), JsonLd::compact($document, '{}'));
        Assert::same(JsonLd::frame($document, '{"http://e/p": {}, "a": 1}', $options), JsonLd::frame($document, '{"http://e/p": {}, "a": 1}'));
    }

    public function aLoadedDocumentIsChecked(): void
    {
        $loader = new MapContextLoader(['http://e/doc' => ['a' => 1]]);

        Assert::same(self::loss(static fn(): array => JsonLd::expand('http://e/doc', new ProcessingOptions(loader: $loader, safe: true)))?->pointer, '/a');
    }

    #[DataProvider('fromRdfLossProvider')]
    public function rdfSerializationNamesWhatItWouldDrop(string $nquads, string $reason): void
    {
        $dataset = JsonLd::parseNQuads(str_replace('rdf:', self::RDF, $nquads));
        $direction = str_contains($nquads, 'i18n') ? RdfDirection::I18nDatatype : RdfDirection::CompoundLiteral;
        JsonLd::fromRdf($dataset, rdfDirection: $direction);

        Assert::same(
            self::loss(static fn(): array => JsonLd::fromRdf($dataset, rdfDirection: $direction, safe: true))?->getMessage(),
            'data loss: ' . $reason,
        );
    }

    public static function fromRdfLossProvider(): iterable
    {
        $list = "<http://e/s> <http://e/p> _:l .\n_:l <rdf:first> \"a\" .\n_:l <rdf:rest> <rdf:nil> .\n";
        $listLoss = 'list node "_:l" says more than a list object can';

        yield 'typed list node' => [$list . "_:l <rdf:type> <rdf:List> .\n", $listLoss];
        yield 'list node naming a graph' => [$list . "<http://e/a> <http://e/p> \"x\" _:l .\n", $listLoss];
        yield 'list node in another graph' => [$list . "_:l <http://e/p> \"x\" <http://e/g> .\n", $listLoss];
        yield 'list node as a type' => [$list . "<http://e/a> <rdf:type> _:l .\n", $listLoss];

        $literal = "<http://e/s> <http://e/p> _:c .\n_:c <rdf:value> \"a\" .\n";
        $direction = "_:c <rdf:direction> \"rtl\" .\n";
        $literalLoss = 'compound literal "_:c" says more than a value object can';

        yield 'compound literal with another property' => [$literal . $direction . "_:c <http://e/p> \"x\" .\n", $literalLoss];
        yield 'typed compound literal' => [$literal . $direction . "_:c <rdf:type> <http://e/T> .\n", $literalLoss];
        yield 'compound literal with two values' => [$literal . $direction . "_:c <rdf:value> \"b\" .\n", $literalLoss];
        yield 'compound literal with a tagged value' => ["<http://e/s> <http://e/p> _:c .\n_:c <rdf:value> \"a\"@en .\n" . $direction, $literalLoss];
        yield 'compound literal without a value' => ["<http://e/s> <http://e/p> _:c .\n" . $direction, $literalLoss];
        yield 'compound literal with an unknown direction' => [$literal . "_:c <rdf:direction> \"up\" .\n", $literalLoss];
        yield 'compound literal in another graph' => [$literal . $direction . "<http://e/a> <http://e/p> _:c <http://e/g> .\n", $literalLoss];

        yield 'i18n datatype without a direction' => ["<http://e/s> <http://e/p> \"a\"^^<https://www.w3.org/ns/i18n#en> .\n", 'datatype "https://www.w3.org/ns/i18n#en" names no base direction'];
        yield 'key PHP objects refuse in a JSON literal' => ["<http://e/s> <http://e/p> \"{\\\"\\\\u0000a\\\":{}}\"^^<rdf:JSON> .\n", 'an object key that starts with U+0000 hides what PHP arrays would lose'];
        yield 'empty object in a JSON literal' => ["<http://e/s> <http://e/p> \"[{}]\"^^<rdf:JSON> .\n", 'an object in a JSON literal that PHP arrays cannot tell from a list'];
    }

    public function plainListsAndCompoundLiteralsPass(): void
    {
        $dataset = JsonLd::parseNQuads(str_replace('rdf:', self::RDF, <<<'NQ'
            <http://e/s> <http://e/p> _:l .
            _:l <rdf:first> _:c .
            _:l <rdf:rest> <rdf:nil> .
            _:c <rdf:value> "a" .
            _:c <rdf:language> "en" .
            _:c <rdf:direction> "ltr" .
            <http://e/s> <http://e/q> "{\"a\":[]}"^^<rdf:JSON> .

            NQ));

        Assert::same(
            JsonLd::fromRdf($dataset, rdfDirection: RdfDirection::CompoundLiteral, safe: true),
            JsonLd::fromRdf($dataset, rdfDirection: RdfDirection::CompoundLiteral),
        );
    }

    /** @param array{kind: string, rows: list<array{string, string, string, string}>} $data */
    #[Property(runs: 300)]
    public function aSerializedDatasetComesBackWhole(array $data): void
    {
        $dataset = JsonLd::parseNQuads(DatasetGenerators::nquads($data['rows']));

        Assert::true(JsonLd::toRdf(JsonLd::fromRdf($dataset, safe: true), new ProcessingOptions(safe: true))->equals($dataset));
    }

    public static function aSerializedDatasetComesBackWholeGenerators(): array
    {
        return ['data' => DatasetGenerators::dataset()];
    }

    #[DataProvider('fromRdfSuiteProvider')]
    public function aSuiteDatasetComesBackWholeOrIsRefused(string $nquads, ?RdfDirection $direction): void
    {
        $dataset = JsonLd::parseNQuads($nquads);

        try {
            $document = JsonLd::fromRdf($dataset, rdfDirection: $direction, safe: true);
        } catch (JsonLdException $exception) {
            Assert::true(in_array($exception->errorCode(), [ErrorCode::DataLoss, ErrorCode::InvalidJsonLiteral], strict: true));

            return;
        }

        Assert::true(JsonLd::toRdf($document, new ProcessingOptions(safe: true), rdfDirection: $direction)->equals($dataset));
    }

    public static function fromRdfSuiteProvider(): iterable
    {
        foreach ((new W3cManifest())->cases('fromRdf') as $name => $case) {
            // a JSON literal comes back in canonical form
            yield $name => [str_replace('{\\"x\\": 1}', '{\\"x\\":1}', (string) $case['input']), RdfDirection::tryFrom($case['option']['rdfDirection'] ?? '')];
        }
    }

    #[DataProvider('suiteProvider')]
    public function aSuiteDocumentIsTheSameOrRefused(string $suite, array $input, ProcessingOptions $plain, ProcessingOptions $safe): void
    {
        $run = static fn(ProcessingOptions $options): string => $suite === 'toRdf'
            ? JsonLd::serializeNQuads(JsonLd::toRdf($input, $options))
            : Json::encode(JsonLd::expand($input, $options));

        try {
            $expected = $run($plain);
        } catch (JsonLdException) {
            Assert::same(self::refused(static fn(): string => $run($safe)), expected: true);

            return;
        }

        try {
            $actual = $run($safe);
        } catch (DataLossException $exception) {
            Assert::same($exception->errorCode(), ErrorCode::DataLoss);

            return;
        }

        Assert::same($actual, $expected);
    }

    public static function suiteProvider(): iterable
    {
        foreach (['expand', 'toRdf'] as $suite) {
            foreach ((new W3cManifest())->cases($suite) as $name => $case) {
                $options = static fn(bool $safe): ProcessingOptions => new ProcessingOptions(
                    base: $case['base'],
                    documentUrl: $case['documentUrl'],
                    expandContext: $case['expandContext'],
                    loader: new FixtureContextLoader(),
                    safe: $safe,
                );

                yield $suite . ': ' . $name => [$suite, (array) $case['input'], $options(false), $options(true)];
            }
        }
    }

    private static function refused(\Closure $operation): bool
    {
        try {
            $operation();
        } catch (JsonLdException) {
            return true;
        }

        return false;
    }

    private static function loss(\Closure $operation): ?DataLossException
    {
        try {
            $operation();
        } catch (DataLossException $exception) {
            return $exception;
        }

        return null;
    }
}
