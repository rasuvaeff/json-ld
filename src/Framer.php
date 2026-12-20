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

        $frameDocument = self::frameDocument($frame, $options);

        /** @var string|array<mixed>|null $context */
        $context = $frameDocument[Keywords::CONTEXT] ?? null;
        $expandedFrame = DocumentExpansion::run($frameDocument, $options, frameExpansion: true);
        /** @var JsonValue $first */
        $first = $expandedFrame === [] ? null : $expandedFrame[0];

        /** @var array<array-key, mixed> $top */
        $top = is_array($first) ? $first : [];
        $merged = !array_key_exists(Keywords::GRAPH, $top);

        if (array_keys($top) === [Keywords::GRAPH]) {
            /** @var list<mixed> $expandedFrame */
            $expandedFrame = $top[Keywords::GRAPH];
        }

        $framed = (new FramingRun($map->graphs, $merged, $frameOptions))->run($expandedFrame);
        $compacted = Compactor::compactExpanded($framed, $context, $options, graph: !$frameOptions->omitGraph);

        /** @var array<string, mixed> */
        return self::replaceNull($compacted);
    }

    /**
     * The frame as a map; a whole frame given as `[]` is the wildcard `{}`.
     *
     * @param string|array<mixed> $frame
     *
     * @return array<array-key, mixed>
     *
     * @throws JsonLdException
     */
    private static function frameDocument(string|array $frame, ProcessingOptions $options): array
    {
        $document = DocumentExpansion::load($frame, $options, frame: true)[0];

        if ($document === []) {
            return [ExpansionRun::EMPTY => true];
        }

        if (!is_array($document) || array_is_list($document)) {
            throw new InvalidInputException(ErrorCode::InvalidFrame, 'a frame must be a single object');
        }

        return $document;
    }

    /**
     * Framing step 21: `@null` defaults become `null`; inside arrays they are removed.
     *
     * @param JsonValue $value
     *
     * @return JsonValue
     */
    private static function replaceNull(mixed $value): mixed
    {
        if ($value === '@null') {
            return null;
        }

        if (!is_array($value)) {
            return $value;
        }

        $result = [];

        /** @var JsonValue $item */
        foreach ($value as $key => $item) {
            /** @var JsonValue $replaced */
            $replaced = $key === Keywords::CONTEXT ? $item : self::replaceNull($item);
            $result[$key] = $replaced;
        }

        return array_is_list($value) ? array_values(array_filter($result, static fn(mixed $item): bool => $item !== null)) : $result;
    }
}
