<?php

declare(strict_types=1);

namespace Rasuvaeff\JsonLd;

use Rasuvaeff\JsonLd\Graph\Document;
use Rasuvaeff\JsonLd\Rdf\Dataset;
use Rasuvaeff\JsonLd\Rdf\FromRdf;
use Rasuvaeff\JsonLd\Rdf\NQuads;
use Rasuvaeff\JsonLd\Rdf\ToRdf;

/**
 * The JSON-LD 1.1 processor facade: expansion, compaction, framing, flattening, the
 * node API and RDF conversion.
 *
 * Every operation performs I/O only through the loader given in
 * {@see ProcessingOptions}; the default loader parses inline JSON and never
 * touches the network or the filesystem. Failures are
 * {@see Exception\JsonLdException}s; {@see Exception\JsonLdException::errorCode()}
 * tells them apart.
 *
 * @api
 */
final class JsonLd
{
    /**
     * Expands a JSON-LD document.
     *
     * @param string|array<mixed> $input decoded document or inline JSON string
     *
     * @return list<mixed> the expanded form
     */
    public static function expand(string|array $input, ?ProcessingOptions $options = null): array
    {
        return (new Expander())->expand($input, $options);
    }

    /**
     * Compacts a JSON-LD document against a context (JSON-LD 1.1 API
     * `compact()`): the document is expanded first, then shortened with the
     * terms, compact IRIs and containers the context defines.
     *
     * @param string|array<mixed> $input decoded document or inline JSON string
     * @param string|array<mixed>|null $context context: decoded JSON, an inline JSON string, a reference
     *                                          resolved by the loader, or a map with an `@context` entry
     *
     * @return array<string, mixed> the compacted form, `@context` first when the context is not empty
     */
    public static function compact(string|array $input, string|array|null $context, ?ProcessingOptions $options = null): array
    {
        return Compactor::run($input, $context, $options);
    }

    /**
     * Frames a JSON-LD document (JSON-LD 1.1 Framing `frame()`): the nodes
     * matching the frame are shaped after it, embedded per its `@embed`,
     * `@explicit`, `@omitDefault` and `@requireAll` flags, and compacted with
     * the frame's `@context`.
     *
     * An empty object in the frame (wildcard) and an empty array (match none)
     * differ: in a frame given as PHP arrays write the empty object as
     * `new \stdClass()`; inline JSON keeps the difference by itself.
     *
     * @param string|array<mixed> $input decoded document or inline JSON string
     * @param string|array<mixed> $frame decoded frame, an inline JSON string or a reference resolved by the loader
     *
     * @return array<string, mixed> the framed form, `@context` first when the frame has one
     */
    public static function frame(
        string|array $input,
        string|array $frame,
        ?ProcessingOptions $options = null,
        ?FrameOptions $frameOptions = null,
    ): array {
        return Framer::run($input, $frame, $options, $frameOptions);
    }

    /**
     * Flattens a JSON-LD document: every node of the default graph, embedded
     * nodes replaced by references; named graphs are `@graph` members of
     * their graph node.
     *
     * @param string|array<mixed> $input
     *
     * @return list<array<string, mixed>>
     */
    public static function flatten(string|array $input, ?ProcessingOptions $options = null): array
    {
        return (new Flattener())->flatten($input, $options);
    }

    /**
     * Exposes a document through the node API. Embedded nodes are nodes of
     * their graph; the ones without `@id` get blank node labels
     * (see {@see Document}).
     *
     * @param string|array<mixed> $input
     */
    public static function document(string|array $input, ?ProcessingOptions $options = null): Document
    {
        return Document::fromExpanded(DocumentExpansion::run($input, $options));
    }

    /**
     * Converts a JSON-LD document into an RDF dataset.
     *
     * @param string|array<mixed> $input
     */
    public static function toRdf(
        string|array $input,
        ?ProcessingOptions $options = null,
        bool $produceGeneralizedRdf = false,
        ?RdfDirection $rdfDirection = null,
    ): Dataset {
        return (new ToRdf(produceGeneralizedRdf: $produceGeneralizedRdf, rdfDirection: $rdfDirection, safe: $options->safe ?? false))->toRdf($input, $options);
    }

    /**
     * Converts an RDF dataset into an expanded JSON-LD document.
     *
     * @param bool $safe data JSON-LD in PHP arrays cannot hold is a {@see Exception\DataLossException}, see
     *                   {@see ProcessingOptions::$safe}
     *
     * @return list<mixed>
     */
    public static function fromRdf(
        Dataset $dataset,
        bool $useNativeTypes = false,
        bool $useRdfType = false,
        ?RdfDirection $rdfDirection = null,
        bool $safe = false,
    ): array {
        return (new FromRdf(useNativeTypes: $useNativeTypes, useRdfType: $useRdfType, rdfDirection: $rdfDirection, safe: $safe))->fromRdf($dataset);
    }

    public static function serializeNQuads(Dataset $dataset): string
    {
        return (new NQuads())->serialize($dataset);
    }

    public static function parseNQuads(string $nquads): Dataset
    {
        return (new NQuads())->parse($nquads);
    }
}
