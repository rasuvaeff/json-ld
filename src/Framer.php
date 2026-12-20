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

        [$frameDocument] = DocumentExpansion::load($frame, $options, frame: true);

        if (!is_array($frameDocument) || (array_is_list($frameDocument) && $frameDocument !== [])) {
            throw new InvalidInputException(ErrorCode::InvalidFrame);
        }

        if ($frameDocument === []) {
            $frameDocument = [ExpansionRun::EMPTY => true];
        }

        /** @var string|array<mixed>|null $context */
        $context = $frameDocument[Keywords::CONTEXT] ?? null;
        $expandedFrame = DocumentExpansion::run($frameDocument, $options, frameExpansion: true);

        /** @var array<array-key, mixed> $top */
        $top = is_array($expandedFrame[0] ?? null) ? $expandedFrame[0] : [];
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
