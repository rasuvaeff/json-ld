<?php

declare(strict_types=1);

namespace Rasuvaeff\JsonLd\Compaction;

use Rasuvaeff\JsonLd\Keywords;

/**
 * Shape checks on expanded JSON-LD objects shared by the compaction steps.
 *
 * @internal
 *
 * @psalm-import-type JsonValue from \Rasuvaeff\JsonLd\Json
 */
final class Values
{
    /**
     * @psalm-assert-if-true array<array-key, mixed> $value
     */
    public static function isMap(mixed $value): bool
    {
        return is_array($value) && ($value === [] || !array_is_list($value));
    }

    public static function isGraphObject(mixed $value): bool
    {
        if (!is_array($value) || !array_key_exists(Keywords::GRAPH, $value)) {
            return false;
        }

        return array_diff(array_keys($value), [Keywords::GRAPH, Keywords::ID, Keywords::INDEX]) === [];
    }

    public static function isSimpleGraphObject(mixed $value): bool
    {
        return self::isGraphObject($value) && is_array($value) && !array_key_exists(Keywords::ID, $value);
    }

    public static function isListObject(mixed $value): bool
    {
        return is_array($value) && array_key_exists(Keywords::LIST, $value);
    }

    /**
     * @return list<JsonValue>
     */
    public static function asList(mixed $value): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            $value = [$value];
        }

        $list = [];

        /** @var JsonValue $item */
        foreach ($value as $item) {
            $list[] = $item;
        }

        return $list;
    }
}
