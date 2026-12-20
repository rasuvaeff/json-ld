<?php

declare(strict_types=1);

namespace Rasuvaeff\JsonLd;

use Rasuvaeff\JsonLd\Compaction\IriCompactor;
use Rasuvaeff\JsonLd\Compaction\ValueCompactor;
use Rasuvaeff\JsonLd\Compaction\Values;
use Rasuvaeff\JsonLd\Context\ActiveContext;
use Rasuvaeff\JsonLd\Context\ContextProcessor;
use Rasuvaeff\JsonLd\Exception\ErrorCode;
use Rasuvaeff\JsonLd\Exception\InvalidContextException;
use Rasuvaeff\JsonLd\Exception\JsonLdException;

/**
 * Compaction, JSON-LD 1.1 API sections 6.1 and 9.2 (`compact()`): shortens
 * an expanded document with the terms, compact IRIs and containers of a
 * context.
 *
 * Recursion follows the expanded document, whose depth the expansion already
 * limits with `ProcessingOptions::$maxDepth`.
 *
 * @internal
 *
 * @psalm-import-type JsonValue from \Rasuvaeff\JsonLd\Json
 */
final readonly class Compactor
{
    private const array CONTAINER_KEYWORDS = [Keywords::LANGUAGE, Keywords::INDEX, Keywords::ID, Keywords::TYPE];

    private function __construct(
        private ContextProcessor $processor,
        private IriCompactor $iris,
        private ValueCompactor $values,
        private bool $compactArrays,
    ) {}

    /**
     * @param string|array<mixed> $input
     * @param string|array<mixed>|null $context
     *
     * @return array<string, mixed>
     *
     * @throws JsonLdException
     */
    public static function run(string|array $input, string|array|null $context, ?ProcessingOptions $options = null): array
    {
        $options ??= new ProcessingOptions();

        return self::compactExpanded((new Expander())->expand($input, $options), $context, $options);
    }

    /**
     * Compacts an already expanded document.
     *
     * @param list<mixed> $expanded
     * @param string|array<mixed>|null $context
     * @param bool $graph the top level is always a `@graph` array, even for one node (framing without `omitGraph`)
     * @param string|null $contextUrl where the context was found, when not in the document of the options
     *
     * @return array<string, mixed>
     *
     * @throws JsonLdException
     */
    public static function compactExpanded(array $expanded, string|array|null $context, ProcessingOptions $options, bool $graph = false, ?string $contextUrl = null): array
    {
        if (is_string($context)) {
            $trimmed = ltrim($context);

            if ($trimmed !== '' && ($trimmed[0] === '{' || $trimmed[0] === '[')) {
                $context = Json::decode($context, $options->maxDepth, $options->maxBytes);
            }
        }

        if (is_array($context) && !array_is_list($context) && array_key_exists(Keywords::CONTEXT, $context)) {
            /** @var string|array<mixed>|null $context */
            $context = $context[Keywords::CONTEXT];
        }

        $base = $options->base ?? $options->documentUrl;
        $processor = new ContextProcessor($options->loader);
        $active = $processor->process(new ActiveContext(base: $base, originalBase: $base), $context, $contextUrl ?? $options->documentUrl ?? $base);
        $iris = new IriCompactor($options->compactToRelative);
        $compactor = new self($processor, $iris, new ValueCompactor($iris), $options->compactArrays);

        $compacted = $compactor->compact($active, null, $expanded);

        if ($graph && is_array($compacted) && !array_is_list($compacted)) {
            $compacted = [$compacted];
        }

        if (is_array($compacted) && array_is_list($compacted)) {
            $compacted = $compacted === [] && !$graph ? [] : [$iris->compact($active, Keywords::GRAPH, vocab: true) => $compacted];
        }

        /** @var array<string, mixed> $result */
        $result = is_array($compacted) ? $compacted : [];

        if ($context !== null && $context !== []) {
            $result = [Keywords::CONTEXT => $context] + $result;
        }

        return $result;
    }

    /**
     * @return JsonValue
     */
    private function compact(ActiveContext $context, ?string $activeProperty, mixed $element): mixed
    {
        if (!is_array($element)) {
            /** @var JsonValue $scalar */
            $scalar = $element;

            return $scalar;
        }

        return array_is_list($element) && $element !== []
            ? $this->compactList($context, $activeProperty, $element)
            : $this->compactMap($context, $activeProperty, $element);
    }

    /**
     * @param list<mixed> $element
     *
     * @return array<array-key, mixed>|scalar
     */
    private function compactList(ActiveContext $context, ?string $activeProperty, array $element): mixed
    {
        $result = [];

        /** @var JsonValue $item */
        foreach ($element as $item) {
            $compacted = $this->compact($context, $activeProperty, $item);

            if ($compacted !== null) {
                $result[] = $compacted;
            }
        }

        $container = $activeProperty !== null ? ($context->term($activeProperty)->container ?? []) : [];

        if (count($result) !== 1 || !$this->compactArrays
            || $activeProperty === Keywords::GRAPH || $activeProperty === Keywords::SET
            || in_array(Keywords::LIST, $container, strict: true) || in_array(Keywords::SET, $container, strict: true)
        ) {
            return $result;
        }

        return $result[0];
    }

    /**
     * @param array<array-key, mixed> $element
     *
     * @return JsonValue
     */
    private function compactMap(ActiveContext $context, ?string $activeProperty, array $element): mixed
    {
        $typeScoped = $context;

        if ($context->previous instanceof ActiveContext && !array_key_exists(Keywords::VALUE, $element)
            && (count($element) !== 1 || !array_key_exists(Keywords::ID, $element))
        ) {
            $context = $context->previous;
        }

        $propertyDefinition = $activeProperty !== null ? $typeScoped->term($activeProperty) : null;

        if ($propertyDefinition instanceof \Rasuvaeff\JsonLd\Context\TermDefinition && $propertyDefinition->hasContext) {
            $context = $this->processor->process($context, $propertyDefinition->context, $propertyDefinition->baseUrl, overrideProtected: true);
        }

        if (array_key_exists(Keywords::VALUE, $element) || array_key_exists(Keywords::ID, $element)) {
            $value = $this->values->compact($context, $activeProperty, $element);

            if (!is_array($value) || $context->term((string) $activeProperty)?->type === Keywords::JSON) {
                return $value;
            }
        }

        $container = $activeProperty !== null ? ($context->term($activeProperty)->container ?? []) : [];

        if (Values::isListObject($element) && in_array(Keywords::LIST, $container, strict: true)) {
            return $this->compact($context, $activeProperty, $element[Keywords::LIST]);
        }

        $insideReverse = $activeProperty === Keywords::REVERSE;
        $result = [];

        if (array_key_exists(Keywords::TYPE, $element)) {
            $types = [];

            foreach (Values::asList($element[Keywords::TYPE]) as $type) {
                if (is_string($type)) {
                    $types[] = $this->iris->compact($context, $type, vocab: true);
                }
            }

            sort($types, SORT_STRING);

            foreach ($types as $term) {
                $definition = $typeScoped->term($term);

                if ($definition instanceof \Rasuvaeff\JsonLd\Context\TermDefinition && $definition->hasContext) {
                    $context = $this->processor->process($context, $definition->context, $definition->baseUrl, propagate: false);
                }
            }
        }

        /** @var JsonValue $expandedValue */
        foreach ($element as $expandedProperty => $expandedValue) {
            $expandedProperty = (string) $expandedProperty;

            if ($expandedProperty === Keywords::ID) {
                $compactedValue = is_string($expandedValue) ? $this->iris->compact($context, $expandedValue) : $expandedValue;
                $result[$this->alias($context, Keywords::ID)] = $compactedValue;

                continue;
            }

            if ($expandedProperty === Keywords::TYPE) {
                $compactedTypes = [];

                foreach (Values::asList($expandedValue) as $type) {
                    $compactedTypes[] = is_string($type) ? $this->iris->compact($typeScoped, $type, vocab: true) : $type;
                }

                $alias = $this->alias($context, Keywords::TYPE);
                $asArray = in_array(Keywords::SET, $context->term($alias)->container ?? [], strict: true) || !$this->compactArrays;
                self::addValue($result, $alias, count($compactedTypes) === 1 ? $compactedTypes[0] : $compactedTypes, $asArray);

                continue;
            }

            if ($expandedProperty === Keywords::REVERSE) {
                $compactedValue = $this->compact($context, Keywords::REVERSE, $expandedValue);
                $compactedValue = is_array($compactedValue) ? $compactedValue : [];

                /** @var JsonValue $value */
                foreach ($compactedValue as $property => $value) {
                    $property = (string) $property;
                    $definition = $context->term($property);

                    if ($definition instanceof \Rasuvaeff\JsonLd\Context\TermDefinition && $definition->reverse) {
                        $asArray = in_array(Keywords::SET, $definition->container, strict: true) || !$this->compactArrays;
                        self::addValue($result, $property, $value, $asArray);
                        unset($compactedValue[$property]);
                    }
                }

                if ($compactedValue !== []) {
                    $result[$this->alias($context, Keywords::REVERSE)] = $compactedValue;
                }

                continue;
            }

            if ($expandedProperty === Keywords::INDEX && in_array(Keywords::INDEX, $container, strict: true)) {
                continue;
            }

            if (in_array($expandedProperty, [Keywords::DIRECTION, Keywords::INDEX, Keywords::LANGUAGE, Keywords::VALUE], strict: true)) {
                $result[$this->alias($context, $expandedProperty)] = $expandedValue;

                continue;
            }

            $items = Values::asList($expandedValue);

            if ($items === []) {
                $itemProperty = $this->iris->compact($context, $expandedProperty, $expandedValue, vocab: true, reverse: $insideReverse);
                $nest = $this->nestTerm($context, $itemProperty);

                if ($nest !== null) {
                    $nested = self::mapAt($result, $nest);
                    self::addValue($nested, $itemProperty, [], asArray: true);
                    $result[$nest] = $nested;
                } else {
                    self::addValue($result, $itemProperty, [], asArray: true);
                }

                continue;
            }

            foreach ($items as $expandedItem) {
                $itemProperty = $this->iris->compact($context, $expandedProperty, $expandedItem, vocab: true, reverse: $insideReverse);
                $nest = $this->nestTerm($context, $itemProperty);

                if ($nest !== null) {
                    $nested = self::mapAt($result, $nest);
                    $this->compactItem($context, $itemProperty, $expandedItem, $nested);
                    $result[$nest] = $nested;
                } else {
                    $this->compactItem($context, $itemProperty, $expandedItem, $result);
                }
            }
        }

        return $result;
    }

    /**
     * Step 12.8 of the Compaction Algorithm for one item of an expanded property.
     *
     * @param array<array-key, mixed> $result
     */
    private function compactItem(ActiveContext $context, string $itemProperty, mixed $expandedItem, array &$result): void
    {
        $definition = $context->term($itemProperty);
        $container = $definition->container ?? [];
        $asArray = in_array(Keywords::SET, $container, strict: true)
            || $itemProperty === Keywords::GRAPH || $itemProperty === Keywords::LIST
            || !$this->compactArrays;
        $isList = Values::isListObject($expandedItem);
        $isGraph = Values::isGraphObject($expandedItem);
        $item = is_array($expandedItem) ? $expandedItem : [];

        $compactedItem = $this->compact(
            $context,
            $itemProperty,
            match (true) {
                $isList => $item[Keywords::LIST],
                $isGraph => $item[Keywords::GRAPH],
                default => $expandedItem,
            },
        );

        if ($isList) {
            $compactedItem = Values::asList($compactedItem);

            if (!in_array(Keywords::LIST, $container, strict: true)) {
                $compactedItem = [$this->alias($context, Keywords::LIST) => $compactedItem];

                if (array_key_exists(Keywords::INDEX, $item)) {
                    /** @var JsonValue $index */
                    $index = $item[Keywords::INDEX];
                    $compactedItem[$this->alias($context, Keywords::INDEX)] = $index;
                }

                self::addValue($result, $itemProperty, $compactedItem, $asArray);
            } else {
                $result[$itemProperty] = $compactedItem;
            }

            return;
        }

        $hasGraph = in_array(Keywords::GRAPH, $container, strict: true);

        if ($isGraph) {
            if ($hasGraph && in_array(Keywords::ID, $container, strict: true)) {
                $map = self::mapAt($result, $itemProperty);
                /** @var JsonValue $id */
                $id = $item[Keywords::ID] ?? null;
                $key = is_string($id)
                    ? $this->iris->compact($context, $id)
                    : $this->alias($context, Keywords::NONE);
                self::addValue($map, $key, $compactedItem, $asArray);
                $result[$itemProperty] = $map;
            } elseif ($hasGraph && in_array(Keywords::INDEX, $container, strict: true) && Values::isSimpleGraphObject($item)) {
                $map = self::mapAt($result, $itemProperty);
                /** @var JsonValue $index */
                $index = $item[Keywords::INDEX] ?? null;
                self::addValue($map, is_string($index) ? $index : Keywords::NONE, $compactedItem, $asArray);
                $result[$itemProperty] = $map;
            } elseif ($hasGraph && Values::isSimpleGraphObject($item)) {
                if (is_array($compactedItem) && array_is_list($compactedItem) && count($compactedItem) > 1) {
                    $compactedItem = [$this->alias($context, Keywords::INCLUDED) => $compactedItem];
                }

                self::addValue($result, $itemProperty, $compactedItem, $asArray);
            } else {
                $graph = [$this->alias($context, Keywords::GRAPH) => $compactedItem];

                $graphId = self::stringAt($item, Keywords::ID);

                if ($graphId !== null) {
                    $graph[$this->alias($context, Keywords::ID)] = $this->iris->compact($context, $graphId);
                }

                if (array_key_exists(Keywords::INDEX, $item)) {
                    /** @var JsonValue $index */
                    $index = $item[Keywords::INDEX];
                    $graph[$this->alias($context, Keywords::INDEX)] = $index;
                }

                self::addValue($result, $itemProperty, $graph, $asArray);
            }

            return;
        }

        $mapContainer = array_values(array_intersect(self::CONTAINER_KEYWORDS, $container));

        if ($mapContainer === [] || $hasGraph) {
            self::addValue($result, $itemProperty, $compactedItem, $asArray);

            return;
        }

        $kind = $mapContainer[0];
        $map = self::mapAt($result, $itemProperty);
        $containerKey = $this->alias($context, $kind);
        $indexKey = $definition->index ?? Keywords::INDEX;
        $mapKey = null;

        if ($kind === Keywords::LANGUAGE) {
            if (array_key_exists(Keywords::VALUE, $item)) {
                /** @var JsonValue $compactedItem */
                $compactedItem = $item[Keywords::VALUE];
            }

            $mapKey = self::stringAt($item, Keywords::LANGUAGE);
        } elseif ($kind === Keywords::INDEX && $indexKey === Keywords::INDEX) {
            $mapKey = self::stringAt($item, Keywords::INDEX);
        } elseif ($kind === Keywords::INDEX) {
            if (!is_array($compactedItem) || !array_key_exists($indexKey, $compactedItem)) {
                $containerKey = $this->iris->compact($context, (string) $this->processor->expandIri($context, $indexKey, vocab: true), vocab: true);
            } else {
                $containerKey = $indexKey;
            }
            [$mapKey, $compactedItem] = self::takeFirst($compactedItem, $containerKey);
        } elseif ($kind === Keywords::ID) {
            $mapKey = is_array($compactedItem) ? self::stringAt($compactedItem, $containerKey) : null;

            if ($mapKey !== null && is_array($compactedItem)) {
                unset($compactedItem[$containerKey]);
            }
        } else {
            [$mapKey, $compactedItem] = self::takeFirst($compactedItem, $containerKey);

            if (is_array($compactedItem) && count($compactedItem) === 1
                && array_key_exists($this->alias($context, Keywords::ID), $compactedItem)
            ) {
                $compactedItem = $this->compact($context, $itemProperty, [Keywords::ID => $item[Keywords::ID] ?? null]);
            }
        }

        $mapKey ??= $this->alias($context, Keywords::NONE);
        self::addValue($map, $mapKey, $compactedItem, $asArray);
        $result[$itemProperty] = $map;
    }

    /**
     * @param JsonValue $compactedItem
     *
     * @return array{0: string|null, 1: JsonValue}
     */
    private static function takeFirst(mixed $compactedItem, string $key): array
    {
        if (!is_array($compactedItem) || !array_key_exists($key, $compactedItem)) {
            return [null, $compactedItem];
        }

        $values = Values::asList($compactedItem[$key]);
        $first = $values[0] ?? null;

        if (!is_string($first)) {
            return [null, $compactedItem];
        }

        $rest = array_slice($values, 1);
        unset($compactedItem[$key]);

        if ($rest !== []) {
            self::addValue($compactedItem, $key, $rest, asArray: false);
        }

        return [$first, $compactedItem];
    }

    /**
     * @param array<array-key, mixed> $object
     *
     * @return array<array-key, mixed>
     */
    private static function mapAt(array $object, string $key): array
    {
        /** @var JsonValue $value */
        $value = $object[$key] ?? null;

        return is_array($value) ? $value : [];
    }

    /**
     * @param array<array-key, mixed> $object
     */
    private static function stringAt(array $object, string $key): ?string
    {
        /** @var JsonValue $value */
        $value = $object[$key] ?? null;

        return is_string($value) ? $value : null;
    }

    private function nestTerm(ActiveContext $context, string $itemProperty): ?string
    {
        $nest = $context->term($itemProperty)?->nest;

        if ($nest === null) {
            return null;
        }

        if ($nest !== Keywords::NEST && $this->processor->expandIri($context, $nest, vocab: true) !== Keywords::NEST) {
            throw new InvalidContextException(ErrorCode::InvalidNestValue, sprintf('invalid @nest value: "%s"', $nest));
        }

        return $nest;
    }

    private function alias(ActiveContext $context, string $keyword): string
    {
        return $this->iris->compact($context, $keyword, vocab: true);
    }

    /**
     * @param array<array-key, mixed> $object
     * @param JsonValue $value
     */
    private static function addValue(array &$object, string $key, mixed $value, bool $asArray): void
    {
        if ($asArray && (!array_key_exists($key, $object) || !is_array($object[$key]) || !array_is_list($object[$key]))) {
            $object[$key] = array_key_exists($key, $object) ? [$object[$key]] : [];
        }

        if (is_array($value) && array_is_list($value) && ($value !== [] || $asArray)) {
            /** @var JsonValue $item */
            foreach ($value as $item) {
                self::addValue($object, $key, $item, $asArray);
            }

            return;
        }

        if (!array_key_exists($key, $object)) {
            $object[$key] = $value;

            return;
        }

        if (!is_array($object[$key]) || !array_is_list($object[$key])) {
            $object[$key] = [$object[$key]];
        }

        $object[$key][] = $value;
    }
}
