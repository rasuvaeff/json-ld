<?php

declare(strict_types=1);

namespace Rasuvaeff\JsonLd;

use JsonException;
use Rasuvaeff\JsonLd\Exception\ErrorCode;
use Rasuvaeff\JsonLd\Exception\InvalidInputException;
use Rasuvaeff\JsonLd\Exception\InvalidJsonException;

/**
 * JSON encoding and decoding for JSON-LD documents. Every decoded document
 * is represented as associative arrays (never {@see \stdClass}) so that the
 * whole processor stays psalm-friendly.
 *
 * @psalm-type JsonValue = null|bool|int|float|string|array<array-key, mixed>
 *
 * @internal
 */
final class Json
{
    /** `associative: false` refuses such a key, so {@see self::objectReadAsList()} has nothing to look at. */
    public const string UNREADABLE_KEY = 'an object key that starts with U+0000 hides what PHP arrays would lose';

    /**
     * Decodes a JSON document that must be an object or an array at the top
     * level, as required for JSON-LD documents and contexts.
     *
     * @param int<1, 2147483646> $maxDepth deepest nesting of arrays and objects accepted
     * @param int<1, max>|null $maxBytes longest accepted input, null for no limit
     * @param bool $markEmptyObjects `{}` decodes to {@see ExpansionRun::EMPTY} marker maps instead of `[]`,
     *                               so that frames keep empty objects apart from empty arrays
     *
     * @return array<string|int, mixed> decoded document as an associative array or a list
     *
     * @throws InvalidJsonException when the string is not valid JSON or is not an object/array
     * @throws InvalidInputException when the input exceeds one of the limits
     */
    public static function decode(string $json, int $maxDepth = ProcessingOptions::DEFAULT_MAX_DEPTH, ?int $maxBytes = null, bool $markEmptyObjects = false): array
    {
        if ($maxBytes !== null && strlen($json) > $maxBytes) {
            throw new InvalidInputException(
                ErrorCode::DocumentTooLarge,
                sprintf('JSON document of %d bytes exceeds the limit of %d bytes', strlen($json), $maxBytes),
            );
        }

        try {
            // json_decode counts the scalar level too: depth N admits N - 1 levels of arrays
            $decoded = json_decode(json: $json, associative: !$markEmptyObjects, depth: $maxDepth + 1, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            if ($exception->getCode() === JSON_ERROR_DEPTH) {
                throw new InvalidInputException(ErrorCode::DocumentTooDeep, previous: $exception);
            }

            throw new InvalidJsonException(ErrorCode::LoadingDocumentFailed, $exception->getMessage(), $exception);
        }

        if ($markEmptyObjects) {
            /** @var JsonValue $decoded */
            $decoded = self::markEmptyObjects($decoded);
        }

        if (!is_array($decoded)) {
            throw new InvalidJsonException(ErrorCode::LoadingDocumentFailed, 'JSON document must be an object or an array');
        }

        return $decoded;
    }

    /**
     * Turns decoded objects into maps; an empty object (also inside a frame
     * given as PHP arrays) becomes the {@see ExpansionRun::EMPTY} marker,
     * except inside a `@context`, where `{}` has no framing meaning.
     */
    public static function markEmptyObjects(mixed $value, bool $mark = true): mixed
    {
        if ($value instanceof \stdClass) {
            $value = get_object_vars($value);

            if ($value === []) {
                return $mark ? [ExpansionRun::EMPTY => true] : [];
            }
        }

        if (!is_array($value)) {
            return $value;
        }

        $result = [];

        /** @var JsonValue $item */
        foreach ($value as $key => $item) {
            /** @var JsonValue $marked */
            $marked = self::markEmptyObjects($item, $mark && $key !== Keywords::CONTEXT);
            $result[$key] = $marked;
        }

        return $result;
    }

    /**
     * Encodes a value as JSON, keeping unicode characters and slashes intact.
     *
     * @throws JsonException when the value cannot be encoded
     */
    public static function encode(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /**
     * The JSON Pointer to the first object of an `associative: false` tree
     * that `associative: true` turns into a list: an empty one, or one with
     * the keys "0", "1", … in order.
     */
    public static function objectReadAsList(mixed $value, string $pointer = ''): ?string
    {
        if ($value instanceof \stdClass) {
            $value = get_object_vars($value);

            if (array_is_list($value)) {
                return $pointer;
            }
        }

        if (!is_array($value)) {
            return null;
        }

        /** @var JsonValue $item */
        foreach ($value as $key => $item) {
            $found = self::objectReadAsList($item, $pointer . '/' . self::escapePointer(strval($key)));

            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /** One reference token of a JSON Pointer, RFC 6901 section 3. */
    public static function escapePointer(string $token): string
    {
        return str_replace(['~', '/'], ['~0', '~1'], $token);
    }
}
