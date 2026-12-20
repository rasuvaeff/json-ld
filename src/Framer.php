<?php

declare(strict_types=1);

namespace Rasuvaeff\JsonLd;

use Rasuvaeff\JsonLd\Exception\ErrorCode;
use Rasuvaeff\JsonLd\Exception\InvalidInputException;
use Rasuvaeff\JsonLd\Exception\JsonLdException;
use Rasuvaeff\JsonLd\Framing\FramingRun;

/**
 * Framing, JSON-LD 1.1 Framing section 4.1 (`frame()`): expands the input
 * and the frame, builds the node map, shapes the matching nodes after the
 * frame and compacts the result with the frame's context.
 *
 * @internal
 *
 * @psalm-import-type JsonValue from \Rasuvaeff\JsonLd\Json
 */
final readonly class Framer
{
    /**
     * @param string|array<mixed> $input
     * @param string|array<mixed> $frame
     *
     * @return array<string, mixed>
     *
     * @throws JsonLdException
     */
    public static function run(string|array $input, string|array $frame, ?ProcessingOptions $options = null, ?FrameOptions $frameOptions = null): array
    {
        $options ??= new ProcessingOptions();
        $frameOptions ??= new FrameOptions();
        $map = NodeMap::of(DocumentExpansion::run($input, $options));

        [$frameDocument, $frameUrl] = self::frameDocument($frame, $options);

        /** @var string|array<mixed>|null $context */
        $context = $frameDocument[Keywords::CONTEXT] ?? null;
        $expandedFrame = DocumentExpansion::run($frameDocument, $options, frameExpansion: true, location: $frameUrl);
        /** @var JsonValue $first */
        $first = $expandedFrame === [] ? null : $expandedFrame[0];

        /** @var array<array-key, mixed> $top */
        $top = is_array($first) ? $first : [];
        $merged = !array_key_exists(Keywords::GRAPH, $top);

        if (array_keys($top) === [Keywords::GRAPH]) {
            /** @var list<mixed> $expandedFrame */
            $expandedFrame = $top[Keywords::GRAPH] === [] ? [[ExpansionRun::EMPTY => true]] : $top[Keywords::GRAPH];
        }

        // unguessable, so that no value of the document can pass for a null default
        $nullMarker = '@null-' . bin2hex(random_bytes(16));
        $framed = (new FramingRun($map->graphs, $merged, $frameOptions, $nullMarker, $options->maxDepth))->run($expandedFrame);
        $compacted = Compactor::compactExpanded($framed, $context, $options, graph: !$frameOptions->omitGraph, contextUrl: $frameUrl);

        /** @var array<string, mixed> */
        return self::replaceNull($compacted, $nullMarker);
    }

    /**
     * The frame as a map and the URL it was loaded from, if any; a whole frame given as `[]` is the wildcard `{}`.
     *
     * @param string|array<mixed> $frame
     *
     * @return array{0: array<array-key, mixed>, 1: string|null}
     *
     * @throws JsonLdException
     */
    private static function frameDocument(string|array $frame, ProcessingOptions $options): array
    {
        [$document, , $url] = DocumentExpansion::load($frame, $options, frame: true);

        if ($document === []) {
            return [[ExpansionRun::EMPTY => true], $url];
        }

        if (!is_array($document) || array_is_list($document)) {
            throw new InvalidInputException(ErrorCode::InvalidFrame, 'a frame must be a single object');
        }

        return [$document, $url];
    }

    /**
     * `frame()` step 20: `@null` defaults, written as the marker, become `null`; inside arrays
     * they are removed. Nulls of the document itself (`@json` literals) stay.
     *
     * @param JsonValue $value
     *
     * @return JsonValue
     */
    private static function replaceNull(mixed $value, string $marker): mixed
    {
        if ($value === $marker) {
            return null;
        }

        if (!is_array($value)) {
            return $value;
        }

        $list = array_is_list($value);
        $result = [];

        /** @var JsonValue $item */
        foreach ($value as $key => $item) {
            if ($list && $item === $marker) {
                continue;
            }

            /** @var JsonValue $replaced */
            $replaced = $key === Keywords::CONTEXT ? $item : self::replaceNull($item, $marker);

            if ($list) {
                $result[] = $replaced;
            } else {
                $result[$key] = $replaced;
            }
        }

        return $result;
    }
}
