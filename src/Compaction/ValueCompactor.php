<?php

declare(strict_types=1);

namespace Rasuvaeff\JsonLd\Compaction;

use Rasuvaeff\JsonLd\Context\ActiveContext;
use Rasuvaeff\JsonLd\Keywords;

/**
 * Value Compaction, JSON-LD 1.1 API section 6.3: turns a value object or a
 * node reference into a scalar when the term definition of the active
 * property implies everything it carries.
 *
 * @internal
 *
 * @psalm-import-type JsonValue from \Rasuvaeff\JsonLd\Json
 */
final readonly class ValueCompactor
{
    public function __construct(private IriCompactor $iris) {}

    /**
     * @param array<array-key, mixed> $value
     *
     * @return JsonValue
     */
    public function compact(ActiveContext $context, ?string $activeProperty, array $value): mixed
    {
        $definition = $activeProperty !== null ? $context->term($activeProperty) : null;
        $language = ($definition->hasLanguage ?? false) ? $definition->language : $context->language;
        $direction = ($definition->hasDirection ?? false) ? $definition->direction : $context->direction;
        $typeMapping = $definition?->type;
        $indexContainer = in_array(Keywords::INDEX, $definition->container ?? [], strict: true);
        $indexAllowed = !array_key_exists(Keywords::INDEX, $value) || $indexContainer;
        $result = $value;
        $scalar = true;

        if (array_key_exists(Keywords::ID, $value) && array_diff(array_keys($value), [Keywords::ID, Keywords::INDEX]) === []) {
            /** @var JsonValue $id */
            $id = $value[Keywords::ID];

            $scalar = is_string($id) && ($typeMapping === Keywords::ID || $typeMapping === Keywords::VOCAB);

            if (is_string($id) && $typeMapping === Keywords::ID) {
                $result = $this->iris->compact($context, $id);
            } elseif (is_string($id) && $typeMapping === Keywords::VOCAB) {
                $result = $this->iris->compact($context, $id, vocab: true);
            }
        } elseif (array_key_exists(Keywords::TYPE, $value) && $value[Keywords::TYPE] === $typeMapping) {
            $result = $value[Keywords::VALUE] ?? null;
        } elseif ($typeMapping === Keywords::NONE || array_key_exists(Keywords::TYPE, $value)) {
            $scalar = false;
            if (is_string($value[Keywords::TYPE] ?? null)) {
                $result[Keywords::TYPE] = $this->iris->compact($context, $value[Keywords::TYPE], vocab: true);
            } elseif (is_array($value[Keywords::TYPE] ?? null)) {
                $result[Keywords::TYPE] = array_map(
                    fn(mixed $type): mixed => is_string($type) ? $this->iris->compact($context, $type, vocab: true) : $type,
                    $value[Keywords::TYPE],
                );
            }
        } elseif (array_key_exists(Keywords::VALUE, $value) && !is_string($value[Keywords::VALUE])) {
            $scalar = $indexAllowed;
            $result = $indexAllowed ? $value[Keywords::VALUE] : $value;
        } elseif (array_key_exists(Keywords::VALUE, $value)
            && self::same($value[Keywords::LANGUAGE] ?? null, $language)
            && self::same($value[Keywords::DIRECTION] ?? null, $direction)
            && $indexAllowed
        ) {
            $result = $value[Keywords::VALUE];
        } else {
            $scalar = false;
        }

        if ($scalar || !is_array($result)) {
            /** @var JsonValue $scalarResult */
            $scalarResult = $result;

            return $scalarResult;
        }

        $compacted = [];

        /** @var JsonValue $item */
        foreach ($result as $key => $item) {
            $compacted[$this->iris->compact($context, (string) $key, vocab: true)] = $item;
        }

        return $compacted;
    }

    private static function same(mixed $actual, ?string $expected): bool
    {
        if ($actual === null || $expected === null) {
            return $actual === $expected;
        }

        return is_string($actual) && strtolower($actual) === strtolower($expected);
    }
}
