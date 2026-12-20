<?php

declare(strict_types=1);

namespace Rasuvaeff\JsonLd\Framing;

use Rasuvaeff\JsonLd\Embed;
use Rasuvaeff\JsonLd\Exception\ErrorCode;
use Rasuvaeff\JsonLd\Exception\InvalidInputException;
use Rasuvaeff\JsonLd\ExpansionRun;
use Rasuvaeff\JsonLd\FrameOptions;
use Rasuvaeff\JsonLd\Keywords;

/**
 * The Framing Algorithm, JSON-LD 1.1 Framing section 4.1.2, over the node
 * map of one document: matches node objects against an expanded frame and
 * embeds them following the `@embed`, `@explicit`, `@omitDefault` and
 * `@requireAll` flags. The result is expanded JSON-LD, ready for compaction.
 *
 * Subjects are visited in code-point order of their identifiers, so the
 * output is deterministic (the `ordered` behaviour of the specification).
 *
 * @internal
 *
 * @psalm-import-type JsonValue from \Rasuvaeff\JsonLd\Json
 */
final class FramingRun
{
    private const string MERGED = '@merged';

    /** @var array<string, array<string, array<string, mixed>>> graph name => subject => node */
    private array $graphs;

    private readonly string $root;

    /** @var array<string, int> blank node identifier => output node objects carrying it */
    private array $blankNodeUses = [];

    private int $nodes = 0;

    /**
     * @param array<string, array<string, array<string, mixed>>> $graphs node map graphs
     * @param bool $merged frame the merge of every graph (the frame has no top-level `@graph`)
     * @param string $nullMarker stands for a `null` default in the result
     * @param int $maxDepth deepest embedding of nodes in nodes
     */
    public function __construct(array $graphs, bool $merged, private readonly FrameOptions $options, private readonly string $nullMarker, private readonly int $maxDepth)
    {
        ksort($graphs, SORT_STRING);

        foreach ($graphs as $name => $graph) {
            ksort($graph, SORT_STRING);
            $graphs[$name] = $graph;
        }

        if ($merged) {
            $graphs[self::MERGED] = self::merge($graphs);
        }

        $this->graphs = $graphs;
        $this->root = $merged ? self::MERGED : Keywords::DEFAULT_GRAPH;
    }

    /**
     * @param list<mixed> $frame the expanded frame: a list holding one map
     *
     * @return list<array<string, mixed>>
     */
    public function run(array $frame): array
    {
        $framed = $this->frame(array_map(strval(...), array_keys($this->graphs[$this->root] ?? [])), $frame, $this->root, embedded: false, topLevel: true, embeds: new EmbedSet(), stack: []);

        if (!$this->options->pruneBlankNodeIdentifiers) {
            return $framed;
        }

        /** @var list<array<string, mixed>> */
        return $this->prune($framed);
    }

    /**
     * @param list<string> $ids candidate subjects of the current graph
     * @param list<array{string, string}> $stack graph and identifier of every node being embedded
     *
     * @return list<array<string, mixed>>
     */
    private function frame(array $ids, mixed $frame, string $graph, bool $embedded, bool $topLevel, EmbedSet $embeds, array $stack): array
    {
        if ($frame === []) {
            return [];
        }

        $frame = self::validate($frame);
        $embed = $this->embedFlag($frame);
        $explicit = $this->flag($frame, '@explicit', $this->options->explicit);
        $requireAll = $this->flag($frame, '@requireAll', $this->options->requireAll);
        $outputs = [];
        $nodes = $this->graphs[$graph] ?? [];
        $matcher = new FrameMatcher($nodes);

        foreach ($ids as $id) {
            $subject = $nodes[$id] ?? null;

            if ($subject === null || !$matcher->matches($subject, $frame, $requireAll)) {
                continue;
            }

            $unique = $topLevel ? new EmbedSet() : $embeds;
            $output = [Keywords::ID => $id];

            if (!$embedded && $unique->has($graph, $id)) {
                continue;
            }

            $this->count($id);

            if (++$this->nodes > $this->options->maxNodes) {
                throw new InvalidInputException(ErrorCode::DocumentTooLarge, sprintf('framed output exceeds %d nodes', $this->options->maxNodes));
            }

            if ($embedded && ($embed === Embed::Never || in_array([$graph, $id], $stack, strict: true)
                || ($embed === Embed::Once && $unique->has($graph, $id)))
            ) {
                $outputs[] = $output;

                continue;
            }

            if (count($stack) >= $this->maxDepth) {
                throw new InvalidInputException(ErrorCode::DocumentTooDeep);
            }

            $unique->add($graph, $id);
            $inner = [...$stack, [$graph, $id]];

            if (isset($this->graphs[$id])) {
                $output = $this->frameGraph($output, $id, $frame, $graph, $unique, $inner);
            }

            if (array_key_exists(Keywords::INCLUDED, $frame)) {
                $included = $this->frame($ids, $frame[Keywords::INCLUDED], $graph, embedded: false, topLevel: false, embeds: $unique, stack: $inner);

                if ($included !== []) {
                    $output[Keywords::INCLUDED] = $included;
                }
            }

            $output = $this->frameProperties($output, $subject, $frame, $graph, $embed, $explicit, $requireAll, $unique, $inner);
            $output = $this->addDefaults($output, $frame);
            $output = $this->frameReverse($output, $id, $frame, $graph, $unique, $inner);

            $outputs[] = $output;
        }

        return $outputs;
    }

    /**
     * @param array<string, mixed> $output
     * @param array<array-key, mixed> $frame
     * @param list<array{string, string}> $stack
     *
     * @return array<string, mixed>
     */
    private function frameGraph(array $output, string $id, array $frame, string $graph, EmbedSet $embeds, array $stack): array
    {
        if (array_key_exists(Keywords::GRAPH, $frame)) {
            $graphFrame = is_array($frame[Keywords::GRAPH]) ? $frame[Keywords::GRAPH] : [];
            /** @var JsonValue $subframe */
            $subframe = $graphFrame[0] ?? null;
            $recurse = true;
        } else {
            $subframe = null;
            $recurse = $graph !== self::MERGED;
        }

        if (!$recurse) {
            return $output;
        }

        $members = $this->frame(
            array_map(strval(...), array_keys($this->graphs[$id] ?? [])),
            [is_array($subframe) ? $subframe : [ExpansionRun::EMPTY => true]],
            $id,
            embedded: false,
            topLevel: false,
            embeds: $embeds,
            stack: $stack,
        );

        if ($members !== []) {
            $output[Keywords::GRAPH] = $members;
        }

        return $output;
    }

    /**
     * @param array<string, mixed> $output
     * @param array<string, mixed> $subject
     * @param array<array-key, mixed> $frame
     * @param list<array{string, string}> $stack
     *
     * @return array<string, mixed>
     */
    private function frameProperties(
        array $output,
        array $subject,
        array $frame,
        string $graph,
        Embed $embed,
        bool $explicit,
        bool $requireAll,
        EmbedSet $embeds,
        array $stack,
    ): array {
        $implicit = [['@embed' => $embed->value, '@explicit' => $explicit, '@requireAll' => $requireAll]];

        /** @var JsonValue $values */
        foreach ($subject as $property => $values) {
            $property = strval($property);

            if (str_starts_with($property, '@')) {
                $output[$property] = $values;

                if ($property === Keywords::TYPE) {
                    /** @var JsonValue $type */
                    foreach (is_array($values) ? $values : [] as $type) {
                        if (is_string($type)) {
                            $this->count($type);
                        }
                    }
                }

                continue;
            }

            if ($explicit && !array_key_exists($property, $frame)) {
                continue;
            }

            /** @var JsonValue $subframe */
            $subframe = array_key_exists($property, $frame) ? $frame[$property] : $implicit;
            $items = [];

            /** @var JsonValue $value */
            foreach (is_array($values) ? $values : [] as $value) {
                if (!is_array($value)) {
                    continue;
                }

                if (array_key_exists(Keywords::LIST, $value)) {
                    $items[] = [Keywords::LIST => $this->frameList($value[Keywords::LIST], $subframe, $implicit, $graph, $embeds, $stack)];
                } elseif (($reference = self::referenceId($value)) !== null) {
                    array_push($items, ...$this->frame([$reference], $subframe, $graph, embedded: true, topLevel: false, embeds: $embeds, stack: $stack));
                } elseif (FrameMatcher::valueMatches(self::first($subframe), $value)) {
                    $items[] = $value;
                }
            }

            if ($items !== []) {
                $output[$property] = $items;
            }
        }

        return $output;
    }

    /**
     * @param list<array<string, mixed>> $implicit
     * @param list<array{string, string}> $stack
     *
     * @return list<mixed>
     */
    private function frameList(mixed $list, mixed $subframe, array $implicit, string $graph, EmbedSet $embeds, array $stack): array
    {
        $first = self::first($subframe);
        /** @var JsonValue $listFrame */
        $listFrame = array_key_exists(Keywords::LIST, $first) ? $first[Keywords::LIST] : $implicit;
        $items = [];

        /** @var JsonValue $item */
        foreach (is_array($list) ? $list : [] as $item) {
            $reference = is_array($item) ? self::referenceId($item) : null;

            if ($reference !== null) {
                array_push($items, ...$this->frame([$reference], $listFrame, $graph, embedded: true, topLevel: false, embeds: $embeds, stack: $stack));
            } else {
                $items[] = $item;
            }
        }

        return $items;
    }

    /**
     * Properties of the frame the node does not have get their `@default`,
     * or `@null`, unless `@omitDefault` is on.
     *
     * @param array<string, mixed> $output
     * @param array<array-key, mixed> $frame
     *
     * @return array<string, mixed>
     */
    private function addDefaults(array $output, array $frame): array
    {
        $properties = array_map(strval(...), array_keys($frame));
        sort($properties, SORT_STRING);

        foreach ($properties as $property) {
            $next = self::first($frame[$property]);

            if ($property === Keywords::TYPE) {
                if (!array_key_exists('@default', $next)) {
                    continue;
                }
            } elseif (str_starts_with($property, '@') || $property === ExpansionRun::EMPTY) {
                continue;
            }

            if (array_key_exists($property, $output) || $this->flag($next, '@omitDefault', $this->options->omitDefault)) {
                continue;
            }

            /** @var JsonValue $default */
            $default = $next['@default'] ?? '@null';
            $output[$property] = array_map(
                fn(mixed $item): mixed => $item === '@null' ? $this->nullMarker : $item,
                is_array($default) && array_is_list($default) ? $default : [$default],
            );
        }

        return $output;
    }

    /**
     * @param array<string, mixed> $output
     * @param array<array-key, mixed> $frame
     * @param list<array{string, string}> $stack
     *
     * @return array<string, mixed>
     */
    private function frameReverse(array $output, string $id, array $frame, string $graph, EmbedSet $embeds, array $stack): array
    {
        $reverseFrame = $frame[Keywords::REVERSE] ?? null;

        if (!is_array($reverseFrame)) {
            return $output;
        }

        ksort($reverseFrame, SORT_STRING);
        $reverse = [];

        /** @var JsonValue $subframe */
        foreach ($reverseFrame as $property => $subframe) {
            $property = strval($property);

            foreach ($this->graphs[$graph] ?? [] as $subjectId => $node) {
                if (!self::references($node[$property] ?? null, $id)) {
                    continue;
                }

                $referring = $this->frame([strval($subjectId)], $subframe, $graph, embedded: true, topLevel: false, embeds: $embeds, stack: $stack);

                if ($referring !== []) {
                    $reverse[$property] = [...$reverse[$property] ?? [], ...$referring];
                }
            }
        }

        if ($reverse !== []) {
            $output[Keywords::REVERSE] = $reverse;
        }

        return $output;
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function validate(mixed $frame): array
    {
        if (!is_array($frame) || !array_is_list($frame) || count($frame) !== 1) {
            throw new InvalidInputException(ErrorCode::InvalidFrame, 'a frame must be a single object');
        }

        /** @var JsonValue $map */
        $map = $frame[0];

        if ($map === []) {
            return [ExpansionRun::EMPTY => true];
        }

        if (!is_array($map) || array_is_list($map)) {
            throw new InvalidInputException(ErrorCode::InvalidFrame, 'a frame must be a single object');
        }

        foreach ([Keywords::ID, Keywords::TYPE] as $keyword) {
            /** @var JsonValue $value */
            foreach (is_array($map[$keyword] ?? null) ? $map[$keyword] : [] as $value) {
                if (is_array($value)) {
                    continue;
                }

                if (!is_string($value) || str_starts_with($value, '_:')
                    || (!\Rasuvaeff\JsonLd\Context\Syntax::isAbsoluteIri($value) && ($keyword !== Keywords::TYPE || $value !== Keywords::JSON))
                ) {
                    throw new InvalidInputException(ErrorCode::InvalidFrame, sprintf('%s in a frame must be an absolute IRI or a wildcard', $keyword));
                }
            }
        }

        /** @var JsonValue $patterns */
        foreach ($map as $property => $patterns) {
            if (!str_starts_with(strval($property), '@') && is_array($patterns) && array_is_list($patterns) && count($patterns) > 1) {
                throw new InvalidInputException(ErrorCode::InvalidFrame, sprintf('property "%s" of a frame must hold a single object', $property));
            }
        }

        return $map;
    }

    /**
     * @param array<array-key, mixed> $frame
     */
    private function embedFlag(array $frame): Embed
    {
        if (!array_key_exists('@embed', $frame)) {
            return $this->options->embed;
        }

        /** @var JsonValue $value */
        $value = $frame['@embed'];

        if (is_bool($value)) {
            return $value ? Embed::Once : Embed::Never;
        }

        $embed = is_string($value) ? Embed::tryFrom($value) : null;

        if ($embed === null) {
            throw new InvalidInputException(ErrorCode::InvalidEmbedValue);
        }

        return $embed;
    }

    /**
     * @param array<array-key, mixed> $frame
     */
    private function flag(array $frame, string $name, bool $default): bool
    {
        if (!array_key_exists($name, $frame)) {
            return $default;
        }

        return $frame[$name] === true || $frame[$name] === 'true';
    }

    private function count(string $id): void
    {
        if (str_starts_with($id, '_:')) {
            $this->blankNodeUses[$id] = ($this->blankNodeUses[$id] ?? 0) + 1;
        }
    }

    /**
     * Removes the identifier of blank nodes that appear in the output once.
     */
    private function prune(mixed $value): mixed
    {
        if (!is_array($value) || array_key_exists(Keywords::VALUE, $value)) {
            return $value;
        }

        /** @var JsonValue $id */
        $id = $value[Keywords::ID] ?? null;

        if (is_string($id) && ($this->blankNodeUses[$id] ?? 0) === 1) {
            unset($value[Keywords::ID]);
        }

        return array_map($this->prune(...), $value);
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function first(mixed $frame): array
    {
        /** @var JsonValue $first */
        $first = is_array($frame) && array_is_list($frame) ? ($frame[0] ?? null) : $frame;

        return is_array($first) ? $first : [];
    }

    /**
     * @param array<array-key, mixed> $value
     */
    private static function referenceId(array $value): ?string
    {
        return array_keys($value) === [Keywords::ID] && is_string($value[Keywords::ID]) ? $value[Keywords::ID] : null;
    }

    private static function references(mixed $values, string $id): bool
    {
        /** @var JsonValue $value */
        foreach (is_array($values) ? $values : [] as $value) {
            if (is_array($value) && ($value[Keywords::ID] ?? null) === $id) {
                return true;
            }
        }

        return false;
    }

    /**
     * Merges the nodes of every graph into one map (Merge Node Maps).
     *
     * @param array<string, array<string, array<string, mixed>>> $graphs
     *
     * @return array<string, array<string, mixed>>
     */
    private static function merge(array $graphs): array
    {
        $merged = [];

        foreach ($graphs as $graph) {
            foreach ($graph as $id => $node) {
                $id = strval($id);
                $target = $merged[$id] ?? [Keywords::ID => $id];
                ksort($node, SORT_STRING);

                /** @var JsonValue $values */
                foreach ($node as $property => $values) {
                    $property = strval($property);

                    if (str_starts_with($property, '@') && $property !== Keywords::TYPE) {
                        $target[$property] = $values;

                        continue;
                    }

                    /** @var list<mixed> $known */
                    $known = $target[$property] ?? [];

                    /** @var JsonValue $value */
                    foreach (is_array($values) ? $values : [] as $value) {
                        if (!in_array($value, $known, strict: true)) {
                            $known[] = $value;
                        }
                    }

                    $target[$property] = $known;
                }

                $merged[$id] = $target;
            }
        }

        ksort($merged, SORT_STRING);

        return $merged;
    }
}
