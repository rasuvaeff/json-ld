<?php

declare(strict_types=1);

namespace Rasuvaeff\JsonLd\Rdf;

use Rasuvaeff\JsonLd\Context\Syntax;
use Rasuvaeff\JsonLd\DocumentExpansion;
use Rasuvaeff\JsonLd\Exception\DataLossException;
use Rasuvaeff\JsonLd\Keywords;
use Rasuvaeff\JsonLd\NodeMap;
use Rasuvaeff\JsonLd\ProcessingOptions;
use Rasuvaeff\JsonLd\RdfDirection;

/**
 * RDF serialization of JSON-LD, JSON-LD 1.1 API section 8.1 ("Deserialize
 * JSON-LD to RDF"): the node map of the expanded document is turned into
 * quads; lists become rdf:first/rdf:rest chains.
 *
 * Nodes, properties and values that are not well-formed IRIs or blank node
 * identifiers are skipped, as the algorithm requires.
 *
 * @internal
 *
 * @psalm-import-type JsonValue from \Rasuvaeff\JsonLd\Json
 */
final readonly class ToRdf
{
    /**
     * @param RdfDirection|null $rdfDirection null drops the base direction
     * @param bool $safe what would be skipped is a {@see DataLossException}
     */
    public function __construct(
        private bool $produceGeneralizedRdf = false,
        private ?RdfDirection $rdfDirection = null,
        private bool $safe = false,
    ) {}

    /**
     * @param string|array<mixed> $input
     */
    public function toRdf(string|array $input, ?ProcessingOptions $options = null): Dataset
    {
        $map = NodeMap::of(DocumentExpansion::run($input, $options));
        $graphs = $map->graphs;
        ksort($graphs, SORT_STRING);

        $quads = [];

        foreach ($graphs as $name => $graph) {
            $name = strval($name);

            if ($name === Keywords::DEFAULT_GRAPH) {
                $graphTerm = null;
            } elseif ($this->wellFormed($name)) {
                $graphTerm = $this->node($name);
            } else {
                if (array_filter($graph, self::says(...)) !== []) {
                    $this->lose(sprintf('graph "%s" is not named by an absolute IRI', $name));
                }

                continue;
            }

            ksort($graph, SORT_STRING);

            foreach ($graph as $subject => $node) {
                $subject = strval($subject);

                if (!$this->wellFormed($subject)) {
                    if (self::says($node)) {
                        $this->lose(sprintf('node "%s" is not named by an absolute IRI', $subject));
                    }

                    continue;
                }

                $subjectTerm = $this->node($subject);
                $properties = array_map(strval(...), array_keys($node));
                sort($properties, SORT_STRING);

                foreach ($properties as $property) {
                    /** @var JsonValue $values */
                    $values = $node[$property];
                    $values = is_array($values) ? $values : [];

                    if ($property === Keywords::ID || $property === Keywords::INDEX) {
                        continue;
                    }

                    if ($property === Keywords::TYPE) {
                        /** @var JsonValue $type */
                        foreach ($values as $type) {
                            if (is_string($type) && $this->wellFormed($type)) {
                                $quads[] = new Quad($subjectTerm, new Iri(Vocabulary::RDF_TYPE), $this->node($type), $graphTerm);
                            } else {
                                $this->lose(sprintf('type "%s" of "%s" is not an absolute IRI', is_string($type) ? $type : '', $subject));
                            }
                        }

                        continue;
                    }

                    if (Keywords::isKeyword($property) || str_starts_with($property, '@')) {
                        $this->lose(sprintf('%s of "%s" has no RDF form', $property, $subject));

                        continue;
                    }

                    if ($values === []) {
                        continue;
                    }

                    if (Syntax::isBlankNode($property) && !$this->produceGeneralizedRdf) {
                        $this->lose(sprintf('property "%s" of "%s" is a blank node, which only generalized RDF allows', $property, $subject));

                        continue;
                    }

                    if (!$this->wellFormed($property)) {
                        $this->lose(sprintf('property "%s" of "%s" is not an absolute IRI', $property, $subject));

                        continue;
                    }

                    $predicate = new Iri($property);

                    /** @var JsonValue $item */
                    foreach ($values as $item) {
                        $object = $this->objectToRdf($item, $quads, $graphTerm, $map);

                        if ($object !== null) {
                            $quads[] = new Quad($subjectTerm, $predicate, $object, $graphTerm);
                        }
                    }
                }
            }
        }

        return new Dataset($quads);
    }

    /**
     * @param list<Quad> $quads receives the quads of lists and compound literals
     */
    private function objectToRdf(mixed $item, array &$quads, Iri|BlankNode|null $graph, NodeMap $map): Iri|BlankNode|Literal|null
    {
        if (!is_array($item)) {
            return null;
        }

        /** @var array<string, mixed> $item */
        if (array_key_exists(Keywords::LIST, $item)) {
            /** @var JsonValue $list */
            $list = $item[Keywords::LIST];

            return $this->listToRdf(is_array($list) ? array_values($list) : [], $quads, $graph, $map);
        }

        if (array_key_exists(Keywords::VALUE, $item)) {
            return $this->valueToRdf($item, $quads, $graph, $map);
        }

        $id = $item[Keywords::ID] ?? null;

        if (!is_string($id) || !$this->wellFormed($id)) {
            $this->lose(sprintf('reference "%s" is not an absolute IRI', is_string($id) ? $id : ''));

            return null;
        }

        return $this->node($id);
    }

    /**
     * @param list<mixed> $list
     * @param list<Quad> $quads
     */
    private function listToRdf(array $list, array &$quads, Iri|BlankNode|null $graph, NodeMap $map): Iri|BlankNode
    {
        if ($list === []) {
            return new Iri(Vocabulary::RDF_NIL);
        }

        $cells = [];

        foreach ($list as $_) {
            $cells[] = new BlankNode(substr($map->issue(), 2));
        }

        /** @var JsonValue $item */
        foreach ($list as $index => $item) {
            $embedded = [];
            $object = $this->objectToRdf($item, $embedded, $graph, $map);

            if ($object !== null) {
                $quads[] = new Quad($cells[$index], new Iri(Vocabulary::RDF_FIRST), $object, $graph);
            }

            array_push($quads, ...$embedded);

            $quads[] = new Quad(
                $cells[$index],
                new Iri(Vocabulary::RDF_REST),
                $cells[$index + 1] ?? new Iri(Vocabulary::RDF_NIL),
                $graph,
            );
        }

        return $cells[0];
    }

    /**
     * @param array<string, mixed> $item
     * @param list<Quad> $quads
     */
    private function valueToRdf(array $item, array &$quads, Iri|BlankNode|null $graph, NodeMap $map): \Rasuvaeff\JsonLd\Rdf\BlankNode|\Rasuvaeff\JsonLd\Rdf\Literal|null
    {
        /** @var JsonValue $value */
        $value = $item[Keywords::VALUE];
        $datatype = $item[Keywords::TYPE] ?? null;
        $language = $item[Keywords::LANGUAGE] ?? null;

        if ($datatype !== null && (!is_string($datatype) || ($datatype !== Keywords::JSON && !$this->wellFormed($datatype)))) {
            $this->lose(sprintf('datatype "%s" is not an absolute IRI', is_string($datatype) ? $datatype : ''));

            return null;
        }

        if ($language !== null && (!is_string($language) || preg_match('~^[A-Za-z]{1,8}(?:-[A-Za-z0-9]{1,8})*\z~', $language) !== 1)) {
            $this->lose(sprintf('language tag "%s" is not well-formed', is_string($language) ? $language : ''));

            return null;
        }

        if ($datatype === Keywords::JSON) {
            return Literal::typed(JsonCanonicalizer::serialize($value), Vocabulary::RDF_JSON);
        }

        if (is_bool($value)) {
            $lexical = $value ? 'true' : 'false';
            $datatype ??= Vocabulary::XSD_BOOLEAN;
        } elseif ((is_float($value) && (fmod($value, 1.0) !== 0.0 || abs($value) >= 1e21)) || (is_int($value) || is_float($value)) && $datatype === Vocabulary::XSD_DOUBLE) {
            $lexical = $this->doubleCanonical((float) $value);
            $datatype ??= Vocabulary::XSD_DOUBLE;
        } elseif (is_int($value) || is_float($value)) {
            $lexical = is_int($value) ? (string) $value : sprintf('%.0f', $value);
            $datatype ??= Vocabulary::XSD_INTEGER;
        } else {
            $lexical = is_string($value) ? $value : '';
        }

        /** @var JsonValue $direction */
        $direction = $item[Keywords::DIRECTION] ?? null;

        if ($direction !== null && $this->rdfDirection === RdfDirection::I18nDatatype) {
            return Literal::typed($lexical, Vocabulary::I18N . strtolower(is_string($language) ? $language : '') . '_' . (is_string($direction) ? $direction : ''));
        }

        if ($direction !== null && $this->rdfDirection === RdfDirection::CompoundLiteral) {
            $node = new BlankNode(substr($map->issue(), 2));
            $quads[] = new Quad($node, new Iri(Vocabulary::RDF_VALUE), Literal::string($lexical), $graph);

            if ($language !== null) {
                $quads[] = new Quad($node, new Iri(Vocabulary::RDF_LANGUAGE), Literal::string(strtolower($language)), $graph);
            }

            $quads[] = new Quad($node, new Iri(Vocabulary::RDF_DIRECTION), Literal::string(is_string($direction) ? $direction : ''), $graph);

            return $node;
        }

        if ($direction !== null) {
            $this->lose('a base direction needs the rdfDirection option');
        }

        if ($language !== null) {
            return Literal::langString($lexical, $language);
        }

        return Literal::typed($lexical, $datatype ?? Vocabulary::XSD_STRING);
    }

    /**
     * Whether a node carries statements; `@index` never becomes RDF.
     *
     * @param array<string, mixed> $node
     */
    private static function says(array $node): bool
    {
        unset($node[Keywords::ID], $node[Keywords::INDEX]);

        return array_filter($node, static fn(mixed $values): bool => $values !== []) !== [];
    }

    /** @throws DataLossException in safe mode; otherwise the caller skips the data, as the algorithm says */
    private function lose(string $reason): void
    {
        if ($this->safe) {
            throw new DataLossException($reason);
        }
    }

    private function wellFormed(string $id): bool
    {
        return Syntax::isBlankNode($id) || Syntax::isAbsoluteIri($id);
    }

    private function node(string $id): Iri|BlankNode
    {
        return Syntax::isBlankNode($id) ? new BlankNode(substr($id, 2)) : new Iri($id);
    }

    /**
     * XSD double canonical form: mantissa with at least one decimal digit,
     * exponent without leading zeros (`1.0E0`, `4.5E0`, `1.0E20`).
     */
    private function doubleCanonical(float $value): string
    {
        if ($value === 0.0) {
            return '0.0E0';
        }

        [$mantissa, $exponent] = explode('E', sprintf('%.15E', $value));

        $mantissa = rtrim($mantissa, '0');

        if (str_ends_with($mantissa, '.')) {
            $mantissa .= '0';
        }

        return $mantissa . 'E' . (int) $exponent;
    }
}
