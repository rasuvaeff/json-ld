<?php

declare(strict_types=1);

namespace Rasuvaeff\JsonLd;

use Rasuvaeff\JsonLd\Context\ActiveContext;
use Rasuvaeff\JsonLd\Context\ContextProcessor;
use Rasuvaeff\JsonLd\Exception\DataLossException;
use Rasuvaeff\JsonLd\Exception\DocumentLoadingException;
use Rasuvaeff\JsonLd\Exception\ErrorCode;
use Rasuvaeff\JsonLd\Exception\JsonLdException;

/**
 * The expansion step every operation starts with: decodes or loads the
 * input, applies the options and runs the Expansion Algorithm. Empty node
 * objects stay marked ({@see ExpansionRun::EMPTY}) so that the node map can
 * still turn them into blank nodes; {@see Expander} strips the marks.
 *
 * @internal
 *
 * @psalm-import-type JsonValue from \Rasuvaeff\JsonLd\Json
 */
final class DocumentExpansion
{
    /**
     * @param string|array<mixed> $input
     * @param bool $frameExpansion expand a frame (JSON-LD 1.1 Framing): framing keywords, wildcards and
     *                             free-floating nodes stay, a lone top-level `@graph` is not unwrapped
     * @param string|null $location where the document was loaded from, when it is not the document that
     *                              {@see ProcessingOptions::$documentUrl} describes (a frame)
     *
     * @return list<mixed>
     *
     * @throws JsonLdException
     */
    public static function run(string|array $input, ?ProcessingOptions $options = null, bool $frameExpansion = false, ?string $location = null): array
    {
        $options ??= new ProcessingOptions();
        [$document, $documentUrl] = self::load($input, $options, $frameExpansion);

        if ($options->safe && !$frameExpansion && is_string($input) && in_array(ltrim($input)[0] ?? '', ['{', '['], strict: true)) {
            self::assertObjectsSurvive($input, $options);
        }

        $base = $options->base ?? $location ?? $documentUrl;
        $baseUrl = $documentUrl ?? $base;

        $processor = new ContextProcessor($options->loader, $frameExpansion ? ExpansionRun::FRAMING_KEYWORDS : []);
        $context = new ActiveContext(base: $base, originalBase: $base);

        if ($options->expandContext !== null) {
            /** @var JsonValue $expandContext */
            $expandContext = $options->expandContext;

            if (is_array($expandContext) && !array_is_list($expandContext) && array_key_exists(Keywords::CONTEXT, $expandContext)) {
                /** @var JsonValue $expandContext */
                $expandContext = $expandContext[Keywords::CONTEXT];
            }

            $context = $processor->process($context, $expandContext, $baseUrl);
        }

        /** @var JsonValue $expanded */
        $expanded = (new ExpansionRun($processor, $location ?? $baseUrl, $options->maxDepth, $frameExpansion, safe: $options->safe && !$frameExpansion))->expand($context, null, $document);
        if (!$frameExpansion && is_array($expanded) && !array_is_list($expanded)
            && count($expanded) === 1
            && array_key_exists(Keywords::GRAPH, $expanded)
        ) {
            /** @var JsonValue $expanded */
            $expanded = $expanded[Keywords::GRAPH];
        }

        if ($expanded === null) {
            return [];
        }

        return is_array($expanded) && array_is_list($expanded) ? $expanded : [$expanded];
    }

    /**
     * Decodes an inline JSON string or loads a reference through the loader.
     * With `$frame`, empty objects stay apart from empty arrays
     * ({@see Json::markEmptyObjects()}).
     *
     * @param string|array<mixed> $input
     *
     * @return array{0: JsonValue, 1: string|null, 2: string|null} the document, its URL (the `documentUrl` option
     *                                                            wins) and the URL the loader reported
     *
     * @throws JsonLdException
     */
    public static function load(string|array $input, ProcessingOptions $options, bool $frame = false): array
    {
        $documentUrl = $options->documentUrl;
        $location = null;

        if (is_string($input)) {
            $trimmed = ltrim($input);

            if ($trimmed !== '' && ($trimmed[0] === '{' || $trimmed[0] === '[')) {
                return [Json::decode($input, $options->maxDepth, $options->maxBytes, markEmptyObjects: $frame), $documentUrl, null];
            }

            try {
                $loaded = $options->loader->load($input);
            } catch (\Throwable $exception) {
                throw new DocumentLoadingException(
                    ErrorCode::LoadingDocumentFailed,
                    sprintf('loading document failed: "%s": %s', $input, $exception->getMessage()),
                    $exception,
                );
            }

            $input = $loaded->document;

            if ($loaded->documentUrl !== '') {
                $location = $loaded->documentUrl;
                $documentUrl ??= $location;
            }
        }

        /** @var JsonValue $document */
        $document = $frame ? Json::markEmptyObjects($input) : $input;

        return [$document, $documentUrl, $location];
    }

    /**
     * PHP arrays do not tell `{}` from `[]` nor `{"0": …}` from `[…]`: a blank
     * node would vanish, the keys of a map would go, a JSON literal would
     * change. A document that is `{}` as a whole says nothing either way.
     *
     * @throws DataLossException
     */
    private static function assertObjectsSurvive(string $json, ProcessingOptions $options): void
    {
        try {
            $pointer = Json::objectReadAsList(json_decode($json, associative: false, depth: $options->maxDepth + 1, flags: JSON_THROW_ON_ERROR));
        } catch (\JsonException) {
            // the string has been decoded into arrays already, so only a key PHP objects refuse is left
            throw new DataLossException(Json::UNREADABLE_KEY, '');
        }

        if ($pointer !== null && ($pointer !== '' || preg_match('~^\s*\{\s*\}\s*\z~', $json) !== 1)) {
            throw new DataLossException('an object that PHP arrays cannot tell from a list', $pointer);
        }
    }
}
