<?php

declare(strict_types=1);

namespace Rasuvaeff\JsonLd\Framing;

use Rasuvaeff\JsonLd\ExpansionRun;
use Rasuvaeff\JsonLd\Keywords;

/**
 * Frame Matching, JSON-LD 1.1 Framing section 4.1.3: whether a node object
 * matches a frame by `@id`, `@type` (wildcard `{}`, match-none `[]`,
 * default object) or by its properties (value patterns, node patterns,
 * list patterns, `@default`).
 *
 * @internal
 *
 * @psalm-import-type JsonValue from \Rasuvaeff\JsonLd\Json
 */
final readonly class FrameMatcher
{
    /**
     * @param array<string, array<string, mixed>> $nodes nodes of the graph being framed: node patterns
     *                                                   look the referenced node up here
     */
    public function __construct(private array $nodes) {}

    /**
     * @param array<string, mixed> $node
     * @param array<array-key, mixed> $frame
     */
    public function matches(array $node, array $frame, bool $requireAll): bool
    {
        $wildcard = true;
        $matchesSome = false;

        /** @var JsonValue $pattern */
        foreach ($frame as $key => $pattern) {
            $key = strval($key);
            $patterns = is_array($pattern) && array_is_list($pattern) ? $pattern : [$pattern];
            /** @var list<mixed> $values */
            $values = is_array($node[$key] ?? null) ? $node[$key] : (array_key_exists($key, $node) ? [$node[$key]] : []);

            if ($key === Keywords::ID) {
                // `@id` and `@type` decide alone: a mismatch ends the matching (section 4.1.3, step 3)
                if ($patterns === [] || (!self::isWildcard($patterns[0]) && !in_array($node[Keywords::ID] ?? null, $patterns, strict: true))) {
                    return false;
                }

                $match = true;
            } elseif ($key === Keywords::TYPE) {
                $wildcard = false;

                if (!self::typeMatches($patterns, $values)) {
                    return false;
                }

                $match = true;
            } elseif (str_starts_with($key, '@') || $key === ExpansionRun::EMPTY) {
                continue;
            } else {
                $wildcard = false;
                /** @var JsonValue $first */
                $first = $patterns[0] ?? null;

                if ($values === [] && is_array($first) && array_key_exists('@default', $first)) {
                    continue;
                }

                if ($first === null) {
                    if ($values !== []) {
                        return false;
                    }

                    $match = true;
                } else {
                    $match = $this->propertyMatches($first, $values, $requireAll);
                }
            }

            if (!$match && $requireAll) {
                return false;
            }

            $matchesSome = $matchesSome || $match;
        }

        return $wildcard || $matchesSome;
    }

    /**
     * @param list<mixed> $patterns
     * @param list<mixed> $types
     */
    private static function typeMatches(array $patterns, array $types): bool
    {
        if ($patterns === []) {
            return $types === [];
        }

        if (self::isWildcard($patterns[0])) {
            return $types !== [];
        }

        /** @var JsonValue $pattern */
        foreach ($patterns as $pattern) {
            if ((is_array($pattern) && array_key_exists('@default', $pattern)) || in_array($pattern, $types, strict: true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<array-key, mixed> $pattern a value pattern or the frame of a property value
     * @param array<array-key, mixed> $value
     */
    public static function valueMatches(array $pattern, array $value): bool
    {
        $values = self::listOf($pattern[Keywords::VALUE] ?? null);
        $types = self::listOf($pattern[Keywords::TYPE] ?? null);
        $languages = self::listOf($pattern[Keywords::LANGUAGE] ?? null);

        if (!array_key_exists(Keywords::VALUE, $pattern) && $types === [] && $languages === []) {
            return true;
        }

        /** @var JsonValue $language */
        $language = $value[Keywords::LANGUAGE] ?? null;

        return self::accepts($values, $value[Keywords::VALUE] ?? null, required: true)
            && self::accepts($types, $value[Keywords::TYPE] ?? null, required: false)
            && self::accepts($languages, is_string($language) ? strtolower($language) : null, required: false, lowercase: true);
    }

    /**
     * @param list<mixed> $values
     */
    private function propertyMatches(mixed $pattern, array $values, bool $requireAll): bool
    {
        if (!is_array($pattern)) {
            return false;
        }

        if (array_key_exists(Keywords::LIST, $pattern)) {
            $listPattern = is_array($pattern[Keywords::LIST]) ? ($pattern[Keywords::LIST][0] ?? null) : null;

            if (!is_array($listPattern)) {
                return false;
            }

            /** @var JsonValue $value */
            foreach ($values as $value) {
                /** @var JsonValue $list */
                $list = is_array($value) ? ($value[Keywords::LIST] ?? null) : null;

                /** @var JsonValue $item */
                foreach (is_array($list) ? $list : [] as $item) {
                    if (is_array($item) && $this->itemMatches($listPattern, $item, $requireAll)) {
                        return true;
                    }
                }
            }

            return false;
        }

        if (self::isValuePattern($pattern) || self::isNodePattern($pattern)) {
            /** @var JsonValue $value */
            foreach ($values as $value) {
                if (is_array($value) && $this->itemMatches($pattern, $value, $requireAll)) {
                    return true;
                }
            }

            return false;
        }

        return $values !== [];
    }

    /**
     * @param array<array-key, mixed> $pattern
     * @param array<array-key, mixed> $item
     */
    private function itemMatches(array $pattern, array $item, bool $requireAll): bool
    {
        if (self::isWildcard($pattern)) {
            return true;
        }

        if (self::isValuePattern($pattern)) {
            return self::valueMatches($pattern, $item);
        }

        /** @var JsonValue $id */
        $id = $item[Keywords::ID] ?? null;
        $node = is_string($id) ? ($this->nodes[$id] ?? null) : null;

        return $node !== null && $this->matches($node, $pattern, $requireAll);
    }

    /**
     * @param array<array-key, mixed> $pattern
     */
    private static function isValuePattern(array $pattern): bool
    {
        return array_key_exists(Keywords::VALUE, $pattern) || array_key_exists(Keywords::LANGUAGE, $pattern);
    }

    /**
     * Whether the pattern constrains the referenced node; one with flags or
     * `@default` only does not.
     *
     * @param array<array-key, mixed> $pattern
     */
    private static function isNodePattern(array $pattern): bool
    {
        foreach (array_keys($pattern) as $key) {
            $key = strval($key);

            if ($key === Keywords::ID || $key === Keywords::TYPE || (!str_starts_with($key, '@') && $key !== ExpansionRun::EMPTY)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<mixed> $accepted
     */
    private static function accepts(array $accepted, mixed $actual, bool $required, bool $lowercase = false): bool
    {
        if ($accepted === []) {
            return !$required && $actual === null;
        }

        if (self::isWildcard($accepted[0])) {
            return $actual !== null;
        }

        if ($lowercase) {
            $accepted = array_map(static fn(mixed $item): mixed => is_string($item) ? strtolower($item) : $item, $accepted);
        }

        return in_array($actual, $accepted, strict: true);
    }

    /**
     * @return list<mixed>
     */
    private static function listOf(mixed $value): array
    {
        if ($value === null) {
            return [];
        }

        return is_array($value) && array_is_list($value) ? $value : [$value];
    }

    public static function isWildcard(mixed $value): bool
    {
        return is_array($value) && array_key_exists(ExpansionRun::EMPTY, $value);
    }
}
