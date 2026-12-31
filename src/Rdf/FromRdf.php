<?php

declare(strict_types=1);

namespace Rasuvaeff\JsonLd\Rdf;

use ArrayObject;
use JsonException;
use Rasuvaeff\JsonLd\Context\Syntax;
use Rasuvaeff\JsonLd\Exception\DataLossException;
use Rasuvaeff\JsonLd\Exception\ErrorCode;
use Rasuvaeff\JsonLd\Exception\InvalidInputException;
use Rasuvaeff\JsonLd\Json;
use Rasuvaeff\JsonLd\Keywords;
use Rasuvaeff\JsonLd\RdfDirection;

/**
 * Serialization of RDF as JSON-LD, JSON-LD 1.1 API section 8.2: rebuilds
 * node objects from quads, restores well-formed rdf:first/rdf:rest chains
 * into `@list` and wraps named graphs.
 *
 * The result is a document in expanded form.
 *
 * @internal
 *
 * @psalm-import-type JsonValue from \Rasuvaeff\JsonLd\Json
 * @psalm-type NodeShape = array{id: string, types: list<string>, props: array<string, list<ArrayObject<string, mixed>>>}
 * @psalm-type Usage = array{subject: string, property: string, slot: ArrayObject<string, mixed>}
 */
final readonly class FromRdf
{
    /**
     * @param RdfDirection|null $rdfDirection null keeps i18n datatypes and compound literals as they are
     * @param bool $safe what would be left out is a {@see DataLossException}
     */
    public function __construct(
        private bool $useNativeTypes = false,
        private bool $useRdfType = false,
        private ?RdfDirection $rdfDirection = null,
        private bool $safe = false,
    ) {}

    /**
     * @return list<mixed> expanded JSON-LD document
     *
     * @throws InvalidInputException `invalid JSON literal` for an rdf:JSON literal that is not JSON
     */
    public function fromRdf(Dataset $dataset): array
    {
        /** @var array<string, array<string, NodeShape>> $graphMap graph => subject => node */
        $graphMap = [Keywords::DEFAULT_GRAPH => []];
        /** @var array<string, array<string, list<Usage>>> $usages */
        $usages = [];
        /** @var array<string, array<string, true>> $compoundSubjects */
        $compoundSubjects = [];

        foreach ($dataset->quads as $quad) {
            $name = $quad->graph === null ? Keywords::DEFAULT_GRAPH : $this->id($quad->graph);

            $graphMap[$name] ??= [];

            if ($name !== Keywords::DEFAULT_GRAPH) {
                $graphMap[Keywords::DEFAULT_GRAPH][$name] ??= $this->emptyNode($name);
            }

            $subject = $this->id($quad->subject);
            $graphMap[$name][$subject] ??= $this->emptyNode($subject);

            $object = $quad->object;

            if (!$object instanceof Literal) {
                $objectId = $this->id($object);
                $graphMap[$name][$objectId] ??= $this->emptyNode($objectId);
            }

            $property = $quad->predicate->value;

            if ($this->rdfDirection === RdfDirection::CompoundLiteral && $property === Vocabulary::RDF_DIRECTION) {
                $compoundSubjects[$name][$subject] = true;
            }

            if ($property === Vocabulary::RDF_TYPE && !$this->useRdfType && !$object instanceof Literal) {
                $objectId = $this->id($object);

                if (!in_array($objectId, $graphMap[$name][$subject]['types'], strict: true)) {
                    $graphMap[$name][$subject]['types'][] = $objectId;
                }

                continue;
            }

            $value = new ArrayObject($this->objectToValue($object));
            $values = $graphMap[$name][$subject]['props'][$property] ?? [];
            $isNew = true;

            foreach ($values as $existing) {
                if ($existing->getArrayCopy() === $value->getArrayCopy()) {
                    $value = $existing;
                    $isNew = false;

                    break;
                }
            }

            if ($isNew) {
                $values[] = $value;
            }

            $graphMap[$name][$subject]['props'][$property] = $values;

            if (!$object instanceof Literal) {
                $objectId = $this->id($object);

                if ($isNew && (Syntax::isBlankNodeId($objectId) || $objectId === Vocabulary::RDF_NIL)) {
                    $usages[$name][$objectId][] = ['subject' => $subject, 'property' => $property, 'slot' => $value];
                }
            }
        }

        /** @var array<string, int> $usageTotals */
        $usageTotals = [];

        foreach ($usages as $graphUsages) {
            foreach ($graphUsages as $id => $nodeUsages) {
                $usageTotals[$id] = ($usageTotals[$id] ?? 0) + count($nodeUsages);
            }
        }

        $shared = $this->safe ? $this->sharedNodes($graphMap) : [];

        foreach ($graphMap as $name => $graph) {
            $this->collapseLists($graph, $usages[$name] ?? [], $usageTotals, $shared);
            $this->collapseCompoundLiterals($graph, $usages[$name] ?? [], $compoundSubjects[$name] ?? [], $shared);
            $graphMap[$name] = $graph;
        }

        $default = $graphMap[Keywords::DEFAULT_GRAPH];
        unset($graphMap[Keywords::DEFAULT_GRAPH]);

        /** @var array<string, list<array<string, mixed>>> $named */
        $named = [];

        foreach ($graphMap as $name => $graph) {
            ksort($graph, SORT_STRING);
            $entries = [];

            foreach ($graph as $node) {
                if (!$this->isBare($node)) {
                    $entries[] = $this->render($node);
                }
            }

            $named[strval($name)] = $entries;
        }

        ksort($default, SORT_STRING);
        $result = [];

        foreach ($default as $id => $node) {
            $rendered = $this->render($node);

            if (isset($named[$id])) {
                $rendered[Keywords::GRAPH] = $named[$id];
            }

            if (count($rendered) > 1) {
                $result[] = $rendered;
            }
        }

        return $this->finish($result);
    }

    /**
     * Value objects are shared handles while the graph is being built, so
     * that a list head replaced later is seen by every list holding it.
     *
     * @return list<mixed>
     */
    private function finish(mixed $value): array
    {
        /** @var list<mixed> */
        return self::unwrap($value);
    }

    private static function unwrap(mixed $value): mixed
    {
        if ($value instanceof ArrayObject) {
            $value = $value->getArrayCopy();
        }

        return is_array($value) ? array_map(self::unwrap(...), $value) : $value;
    }

    /**
     * @return NodeShape
     */
    private function emptyNode(string $id): array
    {
        return ['id' => $id, 'types' => [], 'props' => []];
    }

    /**
     * @param NodeShape $node
     */
    private function isBare(array $node): bool
    {
        return $node['types'] === [] && $node['props'] === [];
    }

    /**
     * @param NodeShape $node
     *
     * @return array<string, mixed>
     */
    private function render(array $node): array
    {
        $result = [Keywords::ID => $node['id']];

        if ($node['types'] !== []) {
            $result[Keywords::TYPE] = $node['types'];
        }

        foreach ($node['props'] as $property => $values) {
            $result[$property] = $values;
        }

        return $result;
    }

    /**
     * Blank nodes that a list or value object cannot replace, because the
     * dataset mentions them somewhere else too: in several graphs, as the name
     * of a graph or as a type.
     *
     * @param array<string, array<string, NodeShape>> $graphMap
     *
     * @return array<string, true>
     */
    private function sharedNodes(array $graphMap): array
    {
        $seen = [];
        $shared = [];

        foreach ($graphMap as $name => $graph) {
            $shared[$name] = true;

            foreach ($graph as $id => $node) {
                if (isset($seen[$id])) {
                    $shared[$id] = true;
                }

                $seen[$id] = true;

                foreach ($node['types'] as $type) {
                    $shared[$type] = true;
                }
            }
        }

        return $shared;
    }

    /**
     * Replaces well-formed rdf:first/rdf:rest chains with list objects.
     *
     * @param array<string, NodeShape> $graph
     * @param array<string, list<Usage>> $usages
     * @param array<string, int> $usageTotals usages of every node across all graphs
     * @param array<string, true> $shared see {@see self::sharedNodes()}
     */
    private function collapseLists(array &$graph, array $usages, array $usageTotals, array $shared): void
    {
        foreach ($usages[Vocabulary::RDF_NIL] ?? [] as $usage) {
            $node = $usage['subject'];
            $property = $usage['property'];
            $head = $usage['slot'];

            /** @var list<ArrayObject<string, mixed>> $list */
            $list = [];
            $listNodes = [];

            while ($property === Vocabulary::RDF_REST
                && Syntax::isBlankNodeId($node)
                && isset($graph[$node], $usages[$node][0])
                && $this->isWellFormedListNode($graph[$node], count($usages[$node]), $usageTotals[$node] ?? 0)
            ) {
                array_unshift($list, $graph[$node]['props'][Vocabulary::RDF_FIRST][0]);
                array_unshift($listNodes, $node);

                $usage = $usages[$node][0];
                $node = $usage['subject'];
                $property = $usage['property'];
                $head = $usage['slot'];
            }

            $head->exchangeArray([Keywords::LIST => $list]);

            foreach ($listNodes as $listNodeId) {
                if ($this->safe && ($graph[$listNodeId]['types'] !== [] || isset($shared[$listNodeId]))) {
                    throw new DataLossException(sprintf('list node "%s" says more than a list object can', $listNodeId));
                }

                unset($graph[$listNodeId]);
            }
        }
    }

    /**
     * @param NodeShape $node
     */
    private function isWellFormedListNode(array $node, int $usages, int $total): bool
    {
        if ($usages !== 1 || $total !== 1) {
            return false;
        }

        $properties = array_keys($node['props']);
        sort($properties);

        return $properties === [Vocabulary::RDF_FIRST, Vocabulary::RDF_REST]
            && count($node['props'][Vocabulary::RDF_FIRST]) === 1
            && count($node['props'][Vocabulary::RDF_REST]) === 1
            && ($node['types'] === [] || $node['types'] === [Vocabulary::RDF_LIST]);
    }

    /**
     * Turns compound literal nodes (rdf:value, rdf:language, rdf:direction)
     * back into value objects.
     *
     * @param array<string, NodeShape> $graph
     * @param array<string, list<Usage>> $usages
     * @param array<string, true> $compoundSubjects
     * @param array<string, true> $shared see {@see self::sharedNodes()}
     */
    private function collapseCompoundLiterals(array &$graph, array $usages, array $compoundSubjects, array $shared): void
    {
        foreach (array_keys($compoundSubjects) as $id) {
            $nodeUsages = $usages[$id] ?? [];

            if (count($nodeUsages) !== 1 || !isset($graph[$id])) {
                continue;
            }

            if ($this->safe && (isset($shared[$id]) || !$this->isPlainCompoundLiteral($graph[$id]))) {
                throw new DataLossException(sprintf('compound literal "%s" says more than a value object can', $id));
            }

            $props = $graph[$id]['props'];
            /** @var array<string, JsonValue> $literal */
            $literal = [Keywords::VALUE => ($props[Vocabulary::RDF_VALUE][0] ?? null)?->offsetGet(Keywords::VALUE)];

            /** @var JsonValue $language */
            $language = ($props[Vocabulary::RDF_LANGUAGE][0] ?? null)?->offsetGet(Keywords::VALUE);

            if ($language !== null) {
                $literal[Keywords::LANGUAGE] = $language;
            }

            /** @var JsonValue $direction */
            $direction = ($props[Vocabulary::RDF_DIRECTION][0] ?? null)?->offsetGet(Keywords::VALUE);

            if ($direction !== null) {
                $literal[Keywords::DIRECTION] = $direction;
            }

            $nodeUsages[0]['slot']->exchangeArray($literal);
            unset($graph[$id]);
        }
    }

    /**
     * One plain string for rdf:value and rdf:direction, at most one for
     * rdf:language, and nothing else.
     *
     * @param NodeShape $node
     */
    private function isPlainCompoundLiteral(array $node): bool
    {
        if ($node['types'] !== [] || !isset($node['props'][Vocabulary::RDF_VALUE])) {
            return false;
        }

        foreach ($node['props'] as $property => $values) {
            if (!in_array($property, [Vocabulary::RDF_VALUE, Vocabulary::RDF_LANGUAGE, Vocabulary::RDF_DIRECTION], strict: true)
                || count($values) !== 1
                || array_keys($values[0]->getArrayCopy()) !== [Keywords::VALUE]
                || ($property === Vocabulary::RDF_DIRECTION && !in_array($values[0]->offsetGet(Keywords::VALUE), ['ltr', 'rtl'], strict: true))
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * RDF to Object conversion, API section 8.3.
     *
     * @return array<string, mixed>
     */
    private function objectToValue(Iri|BlankNode|Literal $term): array
    {
        if (!$term instanceof Literal) {
            return [Keywords::ID => $this->id($term)];
        }

        $datatype = $term->datatype ?? Vocabulary::XSD_STRING;
        $lexical = $term->value;
        $result = [];
        $converted = $lexical;
        $type = null;

        if ($this->useNativeTypes) {
            if ($datatype === Vocabulary::XSD_STRING) {
                $converted = $lexical;
            } elseif ($datatype === Vocabulary::XSD_BOOLEAN) {
                if (in_array($lexical, ['true', 'false', '1', '0'], strict: true)) {
                    $converted = $lexical === 'true' || $lexical === '1';
                } else {
                    $type = $datatype;
                }
            } elseif ($datatype === Vocabulary::XSD_INTEGER && $this->fitsInteger($lexical)) {
                $converted = (int) $lexical;
            } elseif ($datatype === Vocabulary::XSD_DOUBLE
                && preg_match('~^[+-]?(?:[0-9]+(?:\.[0-9]*)?|\.[0-9]+)(?:[eE][+-]?[0-9]+)?\z~', $lexical) === 1
                && is_finite((float) $lexical)
            ) {
                $converted = (float) $lexical;
            } else {
                $type = $datatype;
            }
        } elseif ($datatype === Vocabulary::RDF_LANGSTRING) {
            $result[Keywords::LANGUAGE] = $term->language;
        } elseif ($datatype === Vocabulary::RDF_JSON) {
            /** @var JsonValue $converted */
            $converted = $this->decodeJsonLiteral($lexical);

            $type = Keywords::JSON;
        } elseif ($this->rdfDirection === RdfDirection::I18nDatatype && str_starts_with($datatype, Vocabulary::I18N)) {
            $parts = explode('_', substr($datatype, strlen(Vocabulary::I18N)), 2);

            if ($parts[0] !== '') {
                $result[Keywords::LANGUAGE] = $parts[0];
            }

            $result[Keywords::DIRECTION] = $parts[1] ?? '';

            if ($this->safe && !in_array($result[Keywords::DIRECTION], ['ltr', 'rtl'], strict: true)) {
                throw new DataLossException(sprintf('datatype "%s" names no base direction', $datatype));
            }
        } elseif ($datatype !== Vocabulary::XSD_STRING) {
            $type = $datatype;
        }

        if ($this->useNativeTypes && $datatype === Vocabulary::RDF_LANGSTRING) {
            $result[Keywords::LANGUAGE] = $term->language;
            $type = null;
        }

        if ($this->useNativeTypes && $datatype === Vocabulary::RDF_JSON) {
            /** @var JsonValue $converted */
            $converted = $this->decodeJsonLiteral($lexical);

            $type = Keywords::JSON;
        }

        $result[Keywords::VALUE] = $converted;

        if ($type !== null) {
            $result[Keywords::TYPE] = $type;
        }

        return $result;
    }

    /** @throws InvalidInputException|DataLossException */
    private function decodeJsonLiteral(string $lexical): mixed
    {
        try {
            if ($this->safe && Json::objectReadAsList(json_decode($lexical, associative: false, depth: 512, flags: JSON_THROW_ON_ERROR)) !== null) {
                throw new DataLossException('an object in a JSON literal that PHP arrays cannot tell from a list');
            }

            return json_decode($lexical, associative: true, depth: 512, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            if ($exception->getCode() === JSON_ERROR_INVALID_PROPERTY_NAME) {
                throw new DataLossException(Json::UNREADABLE_KEY);
            }

            throw new InvalidInputException(ErrorCode::InvalidJsonLiteral);
        }
    }

    private function fitsInteger(string $lexical): bool
    {
        if (preg_match('~^([+-]?)0*([0-9]+)\z~', $lexical, $match) !== 1) {
            return false;
        }

        $normalized = ($match[1] === '-' && $match[2] !== '0' ? '-' : '') . $match[2];

        return (string) (int) $normalized === $normalized;
    }

    private function id(Iri|BlankNode $term): string
    {
        return $term instanceof BlankNode ? '_:' . $term->id : $term->value;
    }
}
