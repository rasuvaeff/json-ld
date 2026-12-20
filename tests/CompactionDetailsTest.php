<?php

declare(strict_types=1);

namespace Rasuvaeff\JsonLd\Tests;

use Rasuvaeff\JsonLd\Compaction\InverseContext;
use Rasuvaeff\JsonLd\Compaction\IriCompactor;
use Rasuvaeff\JsonLd\Compaction\RelativeIri;
use Rasuvaeff\JsonLd\Compaction\ValueCompactor;
use Rasuvaeff\JsonLd\Compaction\Values;
use Rasuvaeff\JsonLd\Compactor;
use Rasuvaeff\JsonLd\Context\ActiveContext;
use Rasuvaeff\JsonLd\Context\ContextProcessor;
use Rasuvaeff\JsonLd\Context\TermDefinition;
use Rasuvaeff\JsonLd\Exception\ErrorCode;
use Rasuvaeff\JsonLd\Exception\JsonLdException;
use Rasuvaeff\JsonLd\JsonLd;
use Rasuvaeff\JsonLd\Loader\InlineContextLoader;
use Rasuvaeff\JsonLd\ProcessingOptions;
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
#[Covers(TermDefinition::class)]
final class CompactionDetailsTest
{
    #[DataProvider('relativeProvider')]
    public function relativeIri(string $iri, string $base, string $expected): void
    {
        Assert::same(RelativeIri::of($iri, $base), $expected);
    }

    public static function relativeProvider(): iterable
    {
        $base = 'http://a/b/c/d';

        yield 'same document' => ['http://a/b/c/d', $base, 'd'];
        yield 'query only' => ['http://a/b/c/d?q', $base, '?q'];
        yield 'fragment only' => ['http://a/b/c/d#f', $base, '#f'];
        yield 'query and fragment' => ['http://a/b/c/d?q#f', $base, '?q#f'];
        yield 'sibling' => ['http://a/b/c/x', $base, 'x'];
        yield 'sibling with fragment' => ['http://a/b/c/x#f', $base, 'x#f'];
        yield 'parent' => ['http://a/b/x', $base, '../x'];
        yield 'two levels up' => ['http://a/x', $base, '../../x'];
        yield 'deeper' => ['http://a/b/c/e/f', $base, 'e/f'];
        yield 'directory' => ['http://a/b/c/', $base, './'];
        yield 'root' => ['http://a/', $base, '../../'];
        yield 'other scheme' => ['https://a/b/c/d', $base, 'https://a/b/c/d'];
        yield 'other authority' => ['http://z/b/c/d', $base, 'http://z/b/c/d'];
        yield 'keyword-like' => ['http://a/b/c/@x', $base, './@x'];
        yield 'colon in first segment' => ['http://a/b/c/x:y', $base, './x:y'];
        yield 'sibling with query' => ['http://a/b/c/x?q=1', $base, 'x?q=1'];
        yield 'relative base' => ['http://a/b', 'b/c', 'http://a/b'];
    }

    public function inverseContextPrefersShortestTerm(): void
    {
        $context = $this->context(['long' => 'http://ex/p', 'ab' => 'http://ex/p', 'aa' => 'http://ex/p']);

        Assert::same(InverseContext::of($context)->select('http://ex/p', ['@none'], '@language', ['@none']), 'aa');
        Assert::null(InverseContext::of($context)->select('http://ex/q', ['@none'], '@language', ['@none']));
        Assert::false(InverseContext::of($context)->has('http://ex/q'));
    }

    #[DataProvider('languageKeyProvider')]
    public function inverseContextLanguageKeys(array $definition, string $key): void
    {
        $context = $this->context(['t' => ['@id' => 'http://ex/p'] + $definition]);

        Assert::same(InverseContext::of($context)->select('http://ex/p', ['@none'], '@language', [$key]), 't');
    }

    public static function languageKeyProvider(): iterable
    {
        yield 'language' => [['@language' => 'EN'], 'en'];
        yield 'null language' => [['@language' => null], '@null'];
        yield 'direction only' => [['@direction' => 'rtl'], '_rtl'];
        yield 'null direction' => [['@direction' => null], '@none'];
        yield 'language and direction' => [['@language' => 'En', '@direction' => 'ltr'], 'en_ltr'];
        yield 'language, null direction' => [['@language' => 'de', '@direction' => null], 'de'];
        yield 'null language, direction' => [['@language' => null, '@direction' => 'rtl'], '_rtl'];
        yield 'both null' => [['@language' => null, '@direction' => null], '@null'];
    }

    public function defaultDirectionGoesIntoTheInverseContext(): void
    {
        $context = $this->context(['@language' => 'EN', '@direction' => 'rtl', 't' => 'http://ex/p']);
        $inverse = InverseContext::of($context);

        Assert::same($inverse->select('http://ex/p', ['@none'], '@language', ['en_rtl']), 't');
        Assert::same($inverse->select('http://ex/p', ['@none'], '@type', ['@none']), 't');
    }

    public function compactArraysKeepsValuesInArrays(): void
    {
        $result = JsonLd::compact(
            [['@id' => 'http://ex/a', 'http://ex/p' => [['@value' => 'x']]]],
            ['p' => 'http://ex/p'],
            new ProcessingOptions(compactArrays: false),
        );

        Assert::same($result, [
            '@context' => ['p' => 'http://ex/p'],
            '@graph' => [['@id' => 'http://ex/a', 'p' => ['x']]],
        ]);
    }

    public function inlineJsonContextIsDecodedAndUnwrapped(): void
    {
        $result = JsonLd::compact(
            [['http://ex/p' => [['@value' => 'x']]]],
            '{"@context": {"p": "http://ex/p"}}',
        );

        Assert::same($result, ['@context' => ['p' => 'http://ex/p'], 'p' => 'x']);
    }

    public function nullContextCompactsWithoutTerms(): void
    {
        Assert::same(JsonLd::compact([['http://ex/p' => [['@value' => 1]]]], null), ['http://ex/p' => 1]);
        Assert::same(JsonLd::compact([], []), []);
    }

    public function contextReferenceGoesThroughTheLoader(): void
    {
        $code = null;

        try {
            JsonLd::compact([['http://ex/p' => [['@value' => 1]]]], 'https://example.com/context.jsonld');
        } catch (JsonLdException $exception) {
            $code = $exception->errorCode();
        }

        Assert::same($code, ErrorCode::LoadingRemoteContextFailed);
    }

    public function relativeIdsOnlyWithCompactToRelative(): void
    {
        $input = [['@id' => 'http://ex/dir/a', 'http://ex/p' => [['@id' => 'http://ex/dir/b']]]];
        $context = ['p' => ['@id' => 'http://ex/p', '@type' => '@id']];

        Assert::same(
            JsonLd::compact($input, $context, new ProcessingOptions(base: 'http://ex/dir/')),
            ['@context' => $context, '@id' => 'a', 'p' => 'b'],
        );
        Assert::same(
            JsonLd::compact($input, $context, new ProcessingOptions(base: 'http://ex/dir/', compactToRelative: false)),
            ['@context' => $context, '@id' => 'http://ex/dir/a', 'p' => 'http://ex/dir/b'],
        );
    }

    public function blankNodesStayAsTheyAre(): void
    {
        Assert::same(
            JsonLd::compact([['@id' => '_:x', 'http://ex/p' => [['@value' => 1]]]], ['@vocab' => 'http://ex/'], new ProcessingOptions(base: 'http://ex/')),
            ['@context' => ['@vocab' => 'http://ex/'], '@id' => '_:x', 'p' => 1],
        );
    }

    public function compactIriPicksTheShortestPrefix(): void
    {
        $context = ['ex' => 'http://ex/', 'exlong' => 'http://ex/long/', 'yy' => 'http://ex/long/', 'z' => 'http://ex/lo'];

        Assert::same(
            JsonLd::compact([['http://ex/long/p' => [['@value' => 1]]]], $context),
            ['@context' => $context, 'yy:p' => 1],
        );
    }

    public function emptyArraysStayUnderTheirNest(): void
    {
        $context = ['@vocab' => 'http://ex/', 'meta' => '@nest', 'p' => ['@id' => 'http://ex/p', '@nest' => 'meta'], 'q' => 'http://ex/q'];

        Assert::same(
            JsonLd::compact([['http://ex/p' => [], 'http://ex/q' => []]], $context),
            ['@context' => $context, 'meta' => ['p' => []], 'q' => []],
        );
    }

    public function graphAndSetPropertiesKeepArrays(): void
    {
        $result = JsonLd::compact(
            [['@id' => 'http://ex/g', '@graph' => [['@id' => 'http://ex/a', 'http://ex/p' => [['@value' => 1]]]]]],
            ['p' => 'http://ex/p'],
        );

        Assert::same($result, [
            '@context' => ['p' => 'http://ex/p'],
            '@id' => 'http://ex/g',
            '@graph' => [['@id' => 'http://ex/a', 'p' => 1]],
        ]);
    }

    public function equalLengthCompactIrisPickTheLexicographicallyLeast(): void
    {
        $context = ['aa' => 'http://ex/', 'ab' => 'http://ex/'];

        Assert::same(JsonLd::compact([['http://ex/p' => [['@value' => 1]]]], $context), ['@context' => $context, 'aa:p' => 1]);
    }

    public function propertyEqualToTheVocabularyStaysAbsolute(): void
    {
        $context = ['@vocab' => 'http://ex/'];

        Assert::same(JsonLd::compact([['http://ex/' => [['@value' => 1]]]], $context), ['@context' => $context, 'http://ex/' => 1]);
    }

    public function iriWithAuthorityIsNotConfusedWithPrefix(): void
    {
        $context = ['http' => ['@id' => 'http://ex/', '@prefix' => true]];

        Assert::same(
            JsonLd::compact([['@id' => 'http://other/a', 'http://other/p' => [['@value' => 1]]]], $context),
            ['@context' => $context, '@id' => 'http://other/a', 'http://other/p' => 1],
        );
    }

    public function valueTypeCompactsAgainstTheVocabulary(): void
    {
        $context = ['@vocab' => 'http://ex/'];

        Assert::same(
            JsonLd::compact([['http://ex/p' => [['@value' => '1', '@type' => 'http://ex/T']]]], $context, new ProcessingOptions(base: 'http://ex/')),
            ['@context' => $context, 'p' => ['@value' => '1', '@type' => 'T']],
        );
    }

    public function languageAndDirectionMatchCaseInsensitively(): void
    {
        $context = [
            't' => ['@id' => 'http://ex/p', '@language' => 'en', '@direction' => 'rtl'],
            'l' => ['@id' => 'http://ex/l', '@language' => 'en', '@container' => '@list'],
            'd' => ['@id' => 'http://ex/d', '@language' => 'en', '@direction' => 'rtl', '@container' => '@list'],
        ];

        Assert::same(
            JsonLd::compact([[
                'http://ex/p' => [['@value' => 'x', '@language' => 'EN', '@direction' => 'rtl']],
                'http://ex/l' => [['@list' => [['@value' => 'y', '@language' => 'EN']]]],
                'http://ex/d' => [['@list' => [['@value' => 'z', '@language' => 'EN', '@direction' => 'rtl']]]],
            ]], $context),
            ['@context' => $context, 't' => 'x', 'l' => ['y'], 'd' => ['z']],
        );
    }

    public function documentTooDeepIsRejected(): void
    {
        $code = null;

        try {
            JsonLd::compact(
                [['http://ex/p' => [['http://ex/p' => [['@value' => 1]]]]]],
                ['p' => 'http://ex/p'],
                new ProcessingOptions(maxDepth: 4),
            );
        } catch (JsonLdException $exception) {
            $code = $exception->errorCode();
        }

        Assert::same($code, ErrorCode::DocumentTooDeep);
    }

    public function sameAsComparesEveryMember(): void
    {
        $base = new TermDefinition('http://ex/p');

        Assert::true($base->sameAs(new TermDefinition('http://ex/p', protected: true)));
        Assert::false($base->sameAs(new TermDefinition('http://ex/q')));
        Assert::false($base->sameAs(new TermDefinition('http://ex/p', prefix: true)));
        Assert::false($base->sameAs(new TermDefinition('http://ex/p', reverse: true)));
        Assert::false($base->sameAs(new TermDefinition('http://ex/p', container: ['@set'])));
        Assert::false($base->sameAs(new TermDefinition('http://ex/p', index: 'i')));
        Assert::false($base->sameAs(new TermDefinition('http://ex/p', hasLanguage: true)));
        Assert::false($base->sameAs(new TermDefinition('http://ex/p', language: 'en')));
        Assert::false($base->sameAs(new TermDefinition('http://ex/p', hasDirection: true)));
        Assert::false($base->sameAs(new TermDefinition('http://ex/p', direction: 'rtl')));
        Assert::false($base->sameAs(new TermDefinition('http://ex/p', type: '@id')));
        Assert::false($base->sameAs(new TermDefinition('http://ex/p', nest: '@nest')));
        Assert::false($base->sameAs(new TermDefinition('http://ex/p', hasContext: true)));
        Assert::false($base->sameAs(new TermDefinition('http://ex/p', context: [])));
        Assert::false($base->sameAs(new TermDefinition('http://ex/p', baseUrl: 'http://ex/')));
    }

    /**
     * @param array<string, mixed> $local
     */
    private function context(array $local): ActiveContext
    {
        return (new ContextProcessor(new InlineContextLoader()))->process(new ActiveContext(), $local, null);
    }
}
