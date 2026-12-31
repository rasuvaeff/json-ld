<?php

declare(strict_types=1);

namespace Rasuvaeff\JsonLd;

use Rasuvaeff\JsonLd\Context\ActiveContext;
use Rasuvaeff\JsonLd\Context\ContextProcessor;
use Rasuvaeff\JsonLd\Context\Syntax;
use Rasuvaeff\JsonLd\Context\TermDefinition;
use Rasuvaeff\JsonLd\Exception\DataLossException;
use Rasuvaeff\JsonLd\Exception\ErrorCode;
use Rasuvaeff\JsonLd\Exception\InvalidInputException;

/**
 * The recursive Expansion Algorithm, JSON-LD 1.1 API section 5.1.2, for one
 * document.
 *
 * Results are `null` (dropped), a list, or a map. A node object that
 * expanded to nothing is the {@see self::EMPTY} marker so that it stays
 * distinguishable from an empty list until {@see self::strip()}.
 *
 * @internal
 *
 * @psalm-import-type JsonValue from \Rasuvaeff\JsonLd\Json
 */
final class ExpansionRun
{
    public const string EMPTY = "\0empty";

    /** Framing keywords kept by frame expansion (JSON-LD 1.1 Framing, section 4.1). */
    public const array FRAMING_KEYWORDS = ['@default', '@embed', '@explicit', '@omitDefault', '@requireAll'];

    private int $depth = 0;

    /** @var list<string> where the element being expanded sits in the document */
    private array $path = [];

    /** Whether the next list is one this class put around a single value of an index map. */
    private bool $wrapped = false;

    public function __construct(
        private readonly ContextProcessor $processor,
        private readonly ?string $baseUrl,
        private readonly int $maxDepth = ProcessingOptions::DEFAULT_MAX_DEPTH,
        private readonly bool $frameExpansion = false,
        private readonly bool $safe = false,
    ) {}

    public static function strip(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        if (array_key_exists(self::EMPTY, $value)) {
            return [];
        }

        return array_map(self::strip(...), $value);
    }

    /**
     * @return mixed null when dropped, a list, or a map
     */
    public function expand(ActiveContext $context, ?string $activeProperty, mixed $element, bool $fromMap = false): mixed
    {
        if (!is_array($element)) {
            return $this->expandElement($context, $activeProperty, $element, $fromMap);
        }

        // arrays and objects count, as in json_decode(): a document as deep as maxDepth expands
        if (++$this->depth > $this->maxDepth) {
            throw new InvalidInputException(ErrorCode::DocumentTooDeep);
        }

        try {
            return $this->expandElement($context, $activeProperty, $element, $fromMap);
        } finally {
            $this->depth--;
        }
    }

    private function expandElement(ActiveContext $context, ?string $activeProperty, mixed $element, bool $fromMap): mixed
    {
        if ($element === null) {
            return null;
        }

        $definition = $activeProperty !== null ? $context->term($activeProperty) : null;
        $propertyScoped = $definition instanceof \Rasuvaeff\JsonLd\Context\TermDefinition && $definition->hasContext;

        if (!is_array($element)) {
            if ($activeProperty === null || $activeProperty === Keywords::GRAPH) {
                $this->lose('a value that belongs to no node');

                return null;
            }

            if ($propertyScoped) {
                $context = $this->processor->process(
                    $context,
                    $definition->context,
                    $definition->baseUrl,
                    overrideProtected: true,
                );
            }

            return $this->expandValue($context, $activeProperty, $element);
        }

        if (array_is_list($element)) {
            $result = [];
            $listContainer = $definition instanceof \Rasuvaeff\JsonLd\Context\TermDefinition && in_array(Keywords::LIST, $definition->container, strict: true);

            $wrapped = $this->wrapped;
            $this->wrapped = false;
            $position = count($this->path);

            /** @var JsonValue $item */
            foreach ($element as $index => $item) {
                $this->moveTo($position, $wrapped ? null : strval($index));
                /** @var JsonValue $expanded */
                $expanded = $this->expand($context, $activeProperty, $item, $fromMap);

                if ($listContainer && is_array($expanded) && array_is_list($expanded)) {
                    $expanded = [Keywords::LIST => $expanded];
                }

                if ($expanded === null) {
                    continue;
                }

                if (is_array($expanded) && array_is_list($expanded)) {
                    array_push($result, ...$expanded);
                } else {
                    $result[] = $expanded;
                }
            }

            $this->moveTo($position);

            return $result;
        }

        return $this->expandObject($context, $activeProperty, $element, $definition, $fromMap);
    }

    /**
     * @param array<array-key, mixed> $element
     */
    private function expandObject(
        ActiveContext $context,
        ?string $activeProperty,
        array $element,
        ?TermDefinition $propertyDefinition,
        bool $fromMap,
    ): mixed {
        if ($this->frameExpansion && array_key_exists(self::EMPTY, $element)) {
            return [self::EMPTY => true];
        }

        if ($context->previous instanceof \Rasuvaeff\JsonLd\Context\ActiveContext && !$fromMap) {
            $hasValue = false;

            foreach (array_keys($element) as $key) {
                if ($this->keywordOf($context, strval($key)) === Keywords::VALUE) {
                    $hasValue = true;
                }
            }

            $onlyId = count($element) === 1 && $this->keywordOf($context, strval(array_key_first($element))) === Keywords::ID;

            if (!$hasValue && !$onlyId) {
                $context = $context->previous;
            }
        }

        if ($propertyDefinition instanceof \Rasuvaeff\JsonLd\Context\TermDefinition && $propertyDefinition->hasContext) {
            $context = $this->processor->process(
                $context,
                $propertyDefinition->context,
                $propertyDefinition->baseUrl,
                overrideProtected: true,
            );
        }

        if (array_key_exists(Keywords::CONTEXT, $element)) {
            $context = $this->processor->process($context, $element[Keywords::CONTEXT], $this->baseUrl);
        }

        $typeScoped = $context;
        $keys = array_map(strval(...), array_keys($element));
        sort($keys);

        foreach ($keys as $key) {
            if ($this->keywordOf($typeScoped, $key) !== Keywords::TYPE) {
                continue;
            }

            /** @var list<string> $terms */
            $terms = array_values(array_filter(self::asList($element[$key]), is_string(...)));
            sort($terms);

            foreach ($terms as $term) {
                $definition = $typeScoped->term($term);

                if ($definition instanceof \Rasuvaeff\JsonLd\Context\TermDefinition && $definition->hasContext) {
                    $context = $this->processor->process(
                        $context,
                        $definition->context,
                        $definition->baseUrl,
                        propagate: false,
                    );
                }
            }
        }

        $inputType = null;

        foreach ($keys as $key) {
            if ($this->keywordOf($context, $key) === Keywords::TYPE) {
                $types = self::asList($element[$key]);
                /** @var JsonValue $last */
                $last = $types === [] ? null : $types[array_key_last($types)];

                if (is_string($last)) {
                    $inputType = $this->processor->expandIri($context, $last, vocab: true);
                }

                break;
            }
        }

        $result = [];
        $this->expandEntries($context, $activeProperty, $element, $result, $inputType, $typeScoped);

        if ($this->frameExpansion) {
            return $result === [] ? [self::EMPTY => true] : $result;
        }

        if (array_key_exists(Keywords::VALUE, $result)) {
            foreach (array_keys($result) as $key) {
                if (!in_array($key, [Keywords::DIRECTION, Keywords::INDEX, Keywords::LANGUAGE, Keywords::TYPE, Keywords::VALUE], strict: true)) {
                    throw new InvalidInputException(ErrorCode::InvalidValueObject);
                }
            }

            if (array_key_exists(Keywords::TYPE, $result)
                && (array_key_exists(Keywords::LANGUAGE, $result) || array_key_exists(Keywords::DIRECTION, $result))
            ) {
                throw new InvalidInputException(ErrorCode::InvalidValueObject);
            }

            /** @var JsonValue $types */
            $types = $result[Keywords::TYPE] ?? null;

            if ($types === [Keywords::JSON]) {
                $result[Keywords::TYPE] = Keywords::JSON;
            } elseif ($result[Keywords::VALUE] === null) {
                return null;
            } elseif (!is_string($result[Keywords::VALUE]) && array_key_exists(Keywords::LANGUAGE, $result)) {
                throw new InvalidInputException(ErrorCode::InvalidLanguageTaggedValue);
            } elseif ($types !== null) {
                if (!is_array($types) || count($types) !== 1
                    || !is_string($types[0]) || !Syntax::isAbsoluteIri($types[0])
                ) {
                    throw new InvalidInputException(ErrorCode::InvalidTypedValue);
                }

                $result[Keywords::TYPE] = $types[0];
            }
        } elseif (array_key_exists(Keywords::SET, $result) || array_key_exists(Keywords::LIST, $result)) {
            foreach (array_keys($result) as $key) {
                if (!in_array($key, [Keywords::SET, Keywords::LIST, Keywords::INDEX], strict: true)) {
                    throw new InvalidInputException(ErrorCode::InvalidSetOrListObject);
                }
            }

            if (array_key_exists(Keywords::SET, $result)) {
                if (array_key_exists(Keywords::INDEX, $result)) {
                    $this->lose('the @index of a set');
                }

                return self::asList($result[Keywords::SET]);
            }
        }

        if (array_keys($result) === [Keywords::LANGUAGE]) {
            $this->lose('an object with nothing but @language');

            return null;
        }

        if ($activeProperty === null || $activeProperty === Keywords::GRAPH) {
            if ($result === []
                || array_key_exists(Keywords::VALUE, $result)
                || array_key_exists(Keywords::LIST, $result)
                || array_keys($result) === [Keywords::ID]
            ) {
                if ($result !== []) {
                    $this->lose(array_key_exists(Keywords::ID, $result) ? 'a node with nothing but @id' : 'a value that belongs to no node');
                }

                return null;
            }
        }

        return $result === [] ? [self::EMPTY => true] : $result;
    }

    /**
     * Steps 13 and 14 of the algorithm: the members of one (possibly nested)
     * map.
     *
     * @param array<array-key, mixed> $element
     * @param array<string, mixed> $result
     */
    private function expandEntries(
        ActiveContext $context,
        ?string $activeProperty,
        array $element,
        array &$result,
        ?string $inputType,
        ActiveContext $typeScoped,
    ): void {
        $nests = [];
        $position = count($this->path);

        /** @var JsonValue $value */
        foreach ($element as $key => $value) {
            $key = strval($key);
            $this->moveTo($position, $key);

            if ($key === Keywords::CONTEXT) {
                continue;
            }

            $expandedProperty = $this->processor->expandIri($context, $key, vocab: true);

            if ($this->frameExpansion && in_array($expandedProperty, self::FRAMING_KEYWORDS, strict: true)) {
                if (array_key_exists($expandedProperty, $result)) {
                    throw new InvalidInputException(ErrorCode::CollidingKeywords);
                }

                $result[$expandedProperty] = $expandedProperty === '@default' ? $this->expandDefault($context, $value) : $value;

                continue;
            }

            if ($expandedProperty === null
                || (!str_contains($expandedProperty, ':') && !Keywords::isKeyword($expandedProperty))
            ) {
                $this->lose(sprintf('"%s" does not expand to an IRI', $key));

                continue;
            }

            if (Keywords::isKeyword($expandedProperty)) {
                if ($activeProperty === Keywords::REVERSE) {
                    throw new InvalidInputException(ErrorCode::InvalidReversePropertyMap);
                }

                if (array_key_exists($expandedProperty, $result)
                    && $expandedProperty !== Keywords::INCLUDED
                    && $expandedProperty !== Keywords::TYPE
                ) {
                    throw new InvalidInputException(ErrorCode::CollidingKeywords);
                }

                if ($expandedProperty === Keywords::NEST) {
                    $nests[] = $key;

                    continue;
                }

                $this->expandKeywordEntry($context, $activeProperty, $expandedProperty, $value, $result, $inputType, $typeScoped);

                continue;
            }

            $definition = $context->term($key);
            $container = $definition->container ?? [];

            if ($definition instanceof \Rasuvaeff\JsonLd\Context\TermDefinition && $definition->type === Keywords::JSON) {
                $expandedValue = [Keywords::VALUE => $value, Keywords::TYPE => Keywords::JSON];
            } elseif (in_array(Keywords::LANGUAGE, $container, strict: true) && $this->isMap($value)) {
                $expandedValue = $this->expandLanguageMap($context, $definition, $value);
            } elseif ($this->isMap($value)
                && array_intersect($container, [Keywords::INDEX, Keywords::TYPE, Keywords::ID]) !== []
            ) {
                $expandedValue = $this->expandIndexMap($context, $key, $definition, $container, $value);
            } else {
                /** @var JsonValue $expandedValue */
                $expandedValue = $this->expand($context, $key, $value);
            }

            if ($expandedValue === null) {
                continue;
            }

            if (in_array(Keywords::LIST, $container, strict: true) && !$this->isListObject($expandedValue)) {
                $expandedValue = [Keywords::LIST => self::asList($expandedValue)];
            }

            if (in_array(Keywords::GRAPH, $container, strict: true)
                && !in_array(Keywords::ID, $container, strict: true)
                && !in_array(Keywords::INDEX, $container, strict: true)
            ) {
                $expandedValue = array_map(
                    static fn(mixed $item): array => [Keywords::GRAPH => self::asList($item)],
                    self::asList($expandedValue),
                );
            }

            if ($definition instanceof \Rasuvaeff\JsonLd\Context\TermDefinition && $definition->reverse) {
                /** @var array<string, mixed> $reverse */
                $reverse = $result[Keywords::REVERSE] ?? [];

                /** @var JsonValue $item */
                foreach (self::asList($expandedValue) as $item) {
                    if ($this->isValueObject($item) || $this->isListObject($item)) {
                        throw new InvalidInputException(ErrorCode::InvalidReversePropertyValue);
                    }
                }

                $this->append($reverse, $expandedProperty, $expandedValue);
                $result[Keywords::REVERSE] = $reverse;

                continue;
            }

            $this->append($result, $expandedProperty, $expandedValue);
        }

        foreach ($nests as $nestKey) {
            $this->moveTo($position, $nestKey);
            $list = is_array($element[$nestKey]) && array_is_list($element[$nestKey]);
            $nestContext = $context;
            $nestDefinition = $context->term($nestKey);

            if ($nestDefinition instanceof \Rasuvaeff\JsonLd\Context\TermDefinition && $nestDefinition->hasContext) {
                $nestContext = $this->processor->process(
                    $context,
                    $nestDefinition->context,
                    $nestDefinition->baseUrl,
                    overrideProtected: true,
                );
            }

            /** @var JsonValue $nested */
            foreach (self::asList($element[$nestKey]) as $index => $nested) {
                $this->moveTo($position + 1, $list ? strval($index) : null);

                if (!$this->isMap($nested)) {
                    throw new InvalidInputException(ErrorCode::InvalidNestValue);
                }

                foreach (array_keys($nested) as $nestedKey) {
                    if ($this->keywordOf($context, strval($nestedKey)) === Keywords::VALUE) {
                        throw new InvalidInputException(ErrorCode::InvalidNestValue);
                    }
                }

                $this->expandEntries($nestContext, $activeProperty, $nested, $result, $inputType, $typeScoped);
            }
        }

        $this->moveTo($position);
    }

    /**
     * @param JsonValue $value
     * @param array<string, mixed> $result
     */
    private function expandKeywordEntry(
        ActiveContext $context,
        ?string $activeProperty,
        string $keyword,
        mixed $value,
        array &$result,
        ?string $inputType,
        ActiveContext $typeScoped,
    ): void {
        switch ($keyword) {
            case Keywords::ID:
                if ($this->frameExpansion) {
                    $result[Keywords::ID] = $this->expandFrameIds($context, $value);

                    return;
                }

                if (!is_string($value)) {
                    throw new InvalidInputException(ErrorCode::InvalidIdValue);
                }

                $result[Keywords::ID] = $this->expandReference($context, $value);

                return;

            case Keywords::TYPE:
                if ($this->frameExpansion && $this->isMap($value)) {
                    $result[Keywords::TYPE] = [$this->expandFrameType($typeScoped, $value)];

                    return;
                }

                $types = [];

                foreach (self::asList($value) as $type) {
                    if (!is_string($type)) {
                        throw new InvalidInputException(ErrorCode::InvalidTypeValue);
                    }

                    $expanded = $this->processor->expandIri($typeScoped, $type, vocab: true, documentRelative: true);

                    if ($expanded === null) {
                        throw new InvalidInputException(ErrorCode::InvalidTypeValue);
                    }

                    $types[] = $expanded;
                }

                if (!is_string($value) && (!is_array($value) || !array_is_list($value))) {
                    throw new InvalidInputException(ErrorCode::InvalidTypeValue);
                }

                /** @var list<mixed> $knownTypes */
                $knownTypes = $result[Keywords::TYPE] ?? [];
                $result[Keywords::TYPE] = [...$knownTypes, ...$types];

                return;

            case Keywords::GRAPH:
                $result[Keywords::GRAPH] = self::asList($this->expand($context, Keywords::GRAPH, $value));

                return;

            case Keywords::INCLUDED:
                $included = self::asList($this->expand($context, Keywords::INCLUDED, $value));

                foreach ($included as $node) {
                    if (!$this->isMap($node) || $this->isValueObject($node) || $this->isListObject($node)) {
                        throw new InvalidInputException(ErrorCode::InvalidIncludedValue);
                    }
                }

                /** @var list<mixed> $knownIncluded */
                $knownIncluded = $result[Keywords::INCLUDED] ?? [];
                $result[Keywords::INCLUDED] = [...$knownIncluded, ...$included];

                return;

            case Keywords::VALUE:
                if ($this->frameExpansion) {
                    $result[Keywords::VALUE] = $this->framePattern($value);

                    return;
                }

                if ($inputType !== Keywords::JSON && is_array($value)) {
                    throw new InvalidInputException(ErrorCode::InvalidValueObjectValue);
                }

                $result[Keywords::VALUE] = $value;

                return;

            case Keywords::LANGUAGE:
                if ($this->frameExpansion) {
                    $result[Keywords::LANGUAGE] = $this->framePattern($value);

                    return;
                }

                if (!is_string($value)) {
                    throw new InvalidInputException(ErrorCode::InvalidLanguageTaggedString);
                }

                $result[Keywords::LANGUAGE] = $value;

                return;

            case Keywords::DIRECTION:
                if ($value !== 'ltr' && $value !== 'rtl') {
                    throw new InvalidInputException(ErrorCode::InvalidBaseDirection);
                }

                $result[Keywords::DIRECTION] = $value;

                return;

            case Keywords::INDEX:
                if (!is_string($value)) {
                    throw new InvalidInputException(ErrorCode::InvalidIndexValue);
                }

                $result[Keywords::INDEX] = $value;

                return;

            case Keywords::LIST:
                if ($activeProperty === null || $activeProperty === Keywords::GRAPH) {
                    $this->lose('a list that belongs to no node');

                    return;
                }

                $result[Keywords::LIST] = self::asList($this->expand($context, $activeProperty, $value));

                return;

            case Keywords::SET:
                /** @var JsonValue $expanded */
                $expanded = $this->expand($context, $activeProperty, $value);

                if ($expanded !== null) {
                    $result[Keywords::SET] = $expanded;
                }

                return;

            case Keywords::REVERSE:
                if (!$this->isMap($value)) {
                    throw new InvalidInputException(ErrorCode::InvalidReverseValue);
                }

                /** @var JsonValue $expanded */
                $expanded = $this->expand($context, Keywords::REVERSE, $value);

                if (!$this->isMap($expanded) || array_key_exists(self::EMPTY, $expanded)) {
                    return;
                }

                /** @var JsonValue $items */
                foreach ($expanded as $property => $items) {
                    if ($property === Keywords::REVERSE) {
                        foreach ($this->asMap($items) as $reverseProperty => $reverseItems) {
                            $this->append($result, strval($reverseProperty), $reverseItems);
                        }

                        continue;
                    }

                    /** @var JsonValue $item */
                    foreach (self::asList($items) as $item) {
                        if ($this->isValueObject($item) || $this->isListObject($item)) {
                            throw new InvalidInputException(ErrorCode::InvalidReversePropertyValue);
                        }
                    }

                    /** @var array<string, mixed> $reverse */
                    $reverse = $result[Keywords::REVERSE] ?? [];
                    $this->append($reverse, strval($property), $items);
                    $result[Keywords::REVERSE] = $reverse;
                }

                return;

            default:
                $this->lose(sprintf('%s has no meaning here', $keyword));

                return;
        }
    }

    /**
     * `@default` of a frame: the values an absent property gets; a `@null`
     * among them stays the bare keyword so that framing can turn it into `null`.
     *
     * @param JsonValue $value
     *
     * @return list<mixed>
     */
    private function expandDefault(ActiveContext $context, mixed $value): array
    {
        $plain = new self($this->processor, $this->baseUrl, $this->maxDepth);
        $defaults = [];

        foreach (self::asList($value) as $default) {
            if ($default === '@null') {
                $defaults[] = $default;

                continue;
            }

            array_push($defaults, ...self::asList(self::strip($plain->expand($context, '@default', self::strip($default)))));
        }

        return $defaults;
    }

    /**
     * `@id` of a frame: one IRI, a list of IRIs, `{}` (any node) or `[]`
     * (no node), always as a list.
     *
     * @param JsonValue $value
     *
     * @return list<mixed>
     */
    private function expandFrameIds(ActiveContext $context, mixed $value): array
    {
        $ids = [];

        foreach (self::asList($value) as $id) {
            if ($this->isMap($id)) {
                if (!array_key_exists(self::EMPTY, $id)) {
                    throw new InvalidInputException(ErrorCode::InvalidFrame, '@id in a frame must be an absolute IRI or a wildcard');
                }

                $ids[] = [self::EMPTY => true];

                continue;
            }

            if (!is_string($id)) {
                throw new InvalidInputException(ErrorCode::InvalidIdValue);
            }

            $ids[] = $this->processor->expandIri($context, $id, documentRelative: true);
        }

        return $ids;
    }

    /**
     * A map as `@type` of a frame: `{}` (any type) or a default object.
     *
     * @param array<string, mixed> $value
     *
     * @return array<string, mixed>
     */
    private function expandFrameType(ActiveContext $context, array $value): array
    {
        if (array_key_exists(self::EMPTY, $value)) {
            return $value;
        }

        $key = strval(array_key_first($value));
        $default = $value[$key] ?? null;

        if (count($value) !== 1 || $this->processor->expandIri($context, $key, vocab: true) !== '@default' || !is_string($default)) {
            throw new InvalidInputException(ErrorCode::InvalidTypeValue);
        }

        return ['@default' => $this->processor->expandIri($context, $default, vocab: true, documentRelative: true)];
    }

    /**
     * `@value` and `@language` of a value pattern: a list of accepted
     * values, `{}` meaning any value.
     *
     * @param JsonValue $value
     *
     * @return list<mixed>
     */
    private function framePattern(mixed $value): array
    {
        return self::asList($value);
    }

    /**
     * @param array<string, mixed> $value
     *
     * @return list<array<string, mixed>>
     */
    private function expandLanguageMap(ActiveContext $context, ?TermDefinition $definition, array $value): array
    {
        $direction = $definition instanceof \Rasuvaeff\JsonLd\Context\TermDefinition && $definition->hasDirection ? $definition->direction : $context->direction;
        $result = [];

        /** @var JsonValue $items */
        foreach ($value as $language => $items) {
            $language = strval($language);
            $none = $this->processor->expandIri($context, $language, vocab: true) === Keywords::NONE;

            /** @var JsonValue $item */
            foreach (self::asList($items) as $item) {
                if ($item === null) {
                    continue;
                }

                if (!is_string($item)) {
                    throw new InvalidInputException(ErrorCode::InvalidLanguageMapValue);
                }

                $entry = [Keywords::VALUE => $item];

                if (!$none) {
                    $entry[Keywords::LANGUAGE] = $language;
                }

                if ($direction !== null) {
                    $entry[Keywords::DIRECTION] = $direction;
                }

                $result[] = $entry;
            }
        }

        return $result;
    }

    /**
     * @param list<string> $container
     * @param array<string, mixed> $value
     *
     * @return list<mixed>
     */
    private function expandIndexMap(
        ActiveContext $context,
        string $key,
        ?TermDefinition $definition,
        array $container,
        array $value,
    ): array {
        $result = [];
        $indexKey = $definition->index ?? Keywords::INDEX;
        $position = count($this->path);

        /** @var JsonValue $indexValue */
        foreach ($value as $index => $indexValue) {
            $index = strval($index);
            $this->moveTo($position, $index);
            $mapContext = $context;

            if (in_array(Keywords::TYPE, $container, strict: true)) {
                $mapContext = $context->previous ?? $context;
                $indexDefinition = $mapContext->term($index);

                if ($indexDefinition instanceof \Rasuvaeff\JsonLd\Context\TermDefinition && $indexDefinition->hasContext) {
                    $mapContext = $this->processor->process(
                        $mapContext,
                        $indexDefinition->context,
                        $indexDefinition->baseUrl,
                    );
                }
            }

            $expandedIndex = $this->processor->expandIri($mapContext, $index, vocab: true);
            $this->wrapped = !is_array($indexValue) || !array_is_list($indexValue);
            $items = self::asList($this->expand($mapContext, $key, self::asList($indexValue), fromMap: true));

            /** @var JsonValue $item */
            foreach ($items as $item) {
                $this->assertKeyRepeated($mapContext, $container, $indexKey, $index, $expandedIndex, $item);

                if (!$this->isMap($item)) {
                    $result[] = $item;

                    continue;
                }

                unset($item[self::EMPTY]);

                if (in_array(Keywords::GRAPH, $container, strict: true) && !$this->isGraphObject($item)) {
                    $item = [Keywords::GRAPH => [$item]];
                }

                if (in_array(Keywords::INDEX, $container, strict: true) && $indexKey !== Keywords::INDEX && $expandedIndex !== Keywords::NONE) {
                    $reexpanded = $this->expandValue($context, $indexKey, $index);
                    $expandedKey = $this->processor->expandIri($context, $indexKey, vocab: true);

                    if ($expandedKey !== null) {
                        $item[$expandedKey] = [$reexpanded, ...self::asList($item[$expandedKey] ?? [])];
                    } else {
                        $this->lose(sprintf('"%s" does not expand to an IRI', $indexKey));
                    }

                    if ($this->isValueObject($item)) {
                        throw new InvalidInputException(ErrorCode::InvalidValueObject);
                    }
                } elseif (in_array(Keywords::INDEX, $container, strict: true)
                    && !array_key_exists(Keywords::INDEX, $item)
                    && $expandedIndex !== Keywords::NONE
                ) {
                    $item[Keywords::INDEX] = $index;
                } elseif (in_array(Keywords::ID, $container, strict: true)
                    && !array_key_exists(Keywords::ID, $item)
                    && $expandedIndex !== Keywords::NONE
                ) {
                    $item[Keywords::ID] = $this->expandReference($mapContext, $index);
                } elseif (in_array(Keywords::TYPE, $container, strict: true) && $expandedIndex !== Keywords::NONE) {
                    if ($expandedIndex === null) {
                        $this->lose(sprintf('"%s" does not expand to an IRI', $index));
                    }

                    $item[Keywords::TYPE] = [$expandedIndex, ...self::asList($item[Keywords::TYPE] ?? [])];
                }

                $result[] = $item === [] ? [self::EMPTY => true] : $item;
            }
        }

        $this->moveTo($position);

        return $result;
    }

    /**
     * Value Expansion, API section 5.3.
     *
     * @return array<string, mixed>
     */
    private function expandValue(ActiveContext $context, string $activeProperty, mixed $value): array
    {
        $definition = $context->term($activeProperty);
        $type = $definition?->type;

        if ($type === Keywords::ID && is_string($value)) {
            return [Keywords::ID => $this->expandReference($context, $value)];
        }

        if ($type === Keywords::VOCAB && is_string($value)) {
            return [Keywords::ID => $this->expandReference($context, $value, vocab: true)];
        }

        $result = [Keywords::VALUE => $value];

        if ($type !== null && !in_array($type, [Keywords::ID, Keywords::VOCAB, Keywords::NONE], strict: true)) {
            $result[Keywords::TYPE] = $type;
        } elseif (is_string($value)) {
            $language = $definition instanceof \Rasuvaeff\JsonLd\Context\TermDefinition && $definition->hasLanguage ? $definition->language : $context->language;
            $direction = $definition instanceof \Rasuvaeff\JsonLd\Context\TermDefinition && $definition->hasDirection ? $definition->direction : $context->direction;

            if ($language !== null) {
                $result[Keywords::LANGUAGE] = $language;
            }

            if ($direction !== null) {
                $result[Keywords::DIRECTION] = $direction;
            }
        }

        return $result;
    }

    /** The IRI of a node; null, which names nothing, for a string that looks like a keyword. */
    private function expandReference(ActiveContext $context, string $value, bool $vocab = false): ?string
    {
        $iri = $this->processor->expandIri($context, $value, vocab: $vocab, documentRelative: true);

        if ($iri === null) {
            $this->lose(sprintf('"%s" does not expand to an IRI', $value));
        }

        return $iri;
    }

    /**
     * The key of an index or id map gives way to an `@index` or `@id` the
     * item has itself; nothing is lost when both say the same.
     *
     * @param list<string> $container
     */
    private function assertKeyRepeated(ActiveContext $context, array $container, string $indexKey, string $index, ?string $expandedIndex, mixed $item): void
    {
        if (!$this->safe || !$this->isMap($item) || $expandedIndex === Keywords::NONE) {
            return;
        }

        if (in_array(Keywords::INDEX, $container, strict: true)) {
            $differs = $indexKey === Keywords::INDEX && ($item[Keywords::INDEX] ?? $index) !== $index;
        } else {
            $differs = in_array(Keywords::ID, $container, strict: true)
                && array_key_exists(Keywords::ID, $item)
                && $item[Keywords::ID] !== $this->expandReference($context, $index);
        }

        if ($differs) {
            $this->lose(sprintf('the map key "%s", because the item names itself differently', $index));
        }
    }

    /** Leaves `$position` segments of the path and steps into the next one. */
    private function moveTo(int $position, ?string $segment = null): void
    {
        array_splice($this->path, $position);

        if ($segment !== null) {
            $this->path[] = $segment;
        }
    }

    /** @throws DataLossException in safe mode; otherwise the caller drops the data, as the algorithm says */
    private function lose(string $reason): void
    {
        if ($this->safe) {
            throw new DataLossException(
                $reason,
                implode('', array_map(static fn(string $segment): string => '/' . Json::escapePointer($segment), $this->path)),
            );
        }
    }

    private function keywordOf(ActiveContext $context, string $key): ?string
    {
        $expanded = $this->processor->expandIri($context, $key, vocab: true);

        return $expanded !== null && Keywords::isKeyword($expanded) ? $expanded : null;
    }

    /**
     * @return list<JsonValue>
     */
    private static function asList(mixed $value): array
    {
        if ($value === null) {
            return [];
        }

        /** @var list<JsonValue> $list */
        $list = is_array($value) && array_is_list($value) ? $value : [$value];

        return $list;
    }

    /**
     * @param array<string, mixed> $map
     * @param JsonValue $value
     */
    private function append(array &$map, string $property, mixed $value): void
    {
        /** @var list<JsonValue> $values */
        $values = $map[$property] ?? [];

        foreach (self::asList($value) as $item) {
            $values[] = $item;
        }

        $map[$property] = $values;
    }

    /**
     * @return array<array-key, JsonValue>
     */
    private function asMap(mixed $value): array
    {
        /** @var array<array-key, JsonValue> $map */
        $map = is_array($value) ? $value : [];

        return $map;
    }

    /**
     * @psalm-assert-if-true array<string, mixed> $value
     */
    private function isMap(mixed $value): bool
    {
        return is_array($value) && !array_is_list($value);
    }

    private function isValueObject(mixed $value): bool
    {
        return $this->isMap($value) && array_key_exists(Keywords::VALUE, $value);
    }

    private function isListObject(mixed $value): bool
    {
        return $this->isMap($value) && array_key_exists(Keywords::LIST, $value);
    }

    private function isGraphObject(mixed $value): bool
    {
        return $this->isMap($value)
            && array_key_exists(Keywords::GRAPH, $value)
            && array_diff(array_keys($value), [Keywords::GRAPH, Keywords::ID, Keywords::INDEX]) === [];
    }
}
