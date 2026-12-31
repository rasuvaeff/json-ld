# rasuvaeff/json-ld

[![Latest Stable Version](https://poser.pugx.org/rasuvaeff/json-ld/v)](https://packagist.org/packages/rasuvaeff/json-ld)
[![Total Downloads](https://poser.pugx.org/rasuvaeff/json-ld/downloads)](https://packagist.org/packages/rasuvaeff/json-ld)
[![Build](https://github.com/rasuvaeff/json-ld/actions/workflows/build.yml/badge.svg)](https://github.com/rasuvaeff/json-ld/actions/workflows/build.yml)
[![Static analysis](https://github.com/rasuvaeff/json-ld/actions/workflows/static-analysis.yml/badge.svg)](https://github.com/rasuvaeff/json-ld/actions/workflows/static-analysis.yml)
[![Psalm level](https://img.shields.io/badge/psalm-level_1-blue.svg)](https://github.com/rasuvaeff/json-ld/actions/workflows/static-analysis.yml)
[![PHP](https://img.shields.io/packagist/dependency-v/rasuvaeff/json-ld/php)](https://packagist.org/packages/rasuvaeff/json-ld)
[![License](https://img.shields.io/badge/license-BSD--3--Clause-blue.svg)](LICENSE.md)

JSON-LD 1.1 processor for PHP: expansion, compaction, framing, flattening, a node API, RDF conversion,
N-Quads and W3C RDF Dataset Canonicalization (RDFC-1.0).

This package **reads** JSON-LD: it turns documents into their expanded/compacted/framed/flattened form,
a graph of nodes or RDF. It is not a schema.org markup emitter — to write
`<script type="application/ld+json">` for your pages use
[rasuvaeff/yii3-seo](https://github.com/rasuvaeff/yii3-seo).

> Using an AI coding assistant? [llms.txt](llms.txt) contains a compact API reference you can share with the model.

## Scope

| Supported | Not implemented |
|---|---|
| Expansion, flattening, the node API (`Graph\Document`) | JSON-LD 1.0 processing mode |
| Compaction (`JsonLd::compact`, since 1.1) | The `ordered` option: output is always in code-point order |
| Framing (`JsonLd::frame`, since 1.2) | |
| `toRdf` / `fromRdf`, N-Quads | |
| RDF Dataset Canonicalization RDFC-1.0 (`Rdf\Canonicalizer`) | |

## Requirements

- PHP 8.3–8.6
- `ext-json`, `ext-mbstring`
- `psr/http-client` ^1.0, `psr/http-factory` ^1.0, `psr/http-message` ^1.0 || ^2.0

## Installation

```bash
composer require rasuvaeff/json-ld
```

## Usage

```php
use Rasuvaeff\JsonLd\JsonLd;
use Rasuvaeff\JsonLd\Loader\MapContextLoader;
use Rasuvaeff\JsonLd\ProcessingOptions;

$options = new ProcessingOptions(
    base: 'https://example.com/page',
    loader: new MapContextLoader(['https://schema.org/' => ['@context' => ['@vocab' => 'https://schema.org/']]]),
);

$expanded = JsonLd::expand($document, $options);   // list of node/value objects
$compact  = JsonLd::compact($document, ['@vocab' => 'https://schema.org/'], $options); // shortened by a context
$framed   = JsonLd::frame($document, ['@context' => ['@vocab' => 'https://schema.org/'], '@type' => 'Article'], $options); // shaped as a tree
$flat     = JsonLd::flatten($document, $options);  // nodes keyed by @id, blank nodes relabeled _:b0, _:b1, ...
$graph    = JsonLd::document($document, $options)->defaultGraph();
$dataset  = JsonLd::toRdf($document, $options);    // Dataset of quads
$nquads   = JsonLd::serializeNQuads($dataset);
$back     = JsonLd::fromRdf(JsonLd::parseNQuads($nquads));
$hash     = $dataset->canonicalHash();             // SHA-256 of the RDFC-1.0 canonical N-Quads
```

`$document` is a decoded array or a JSON string: inline JSON (starting with `{` or `[`)
is decoded, any other string is a document URL handed to the loader.

### Classes

| Class | Purpose |
|---|---|
| `JsonLd` | Facade: `expand`, `compact`, `frame`, `flatten`, `document`, `toRdf`, `fromRdf`, `serializeNQuads`, `parseNQuads` |
| `ProcessingOptions` | `base`, `documentUrl`, `expandContext`, `loader`, `maxDepth` (default 512), `maxBytes` (default no limit), `compactArrays` (default true), `compactToRelative` (default true), `safe` (default false) |
| `FrameOptions` | Framing defaults: `embed` (default `Embed::Once`), `explicit`, `requireAll`, `omitDefault` (default false), `omitGraph` (default true), `pruneBlankNodeIdentifiers` (default true) |
| `Embed` | The `@embed` flag: `Always`, `Once`, `Never` |
| `RdfDirection` | `rdfDirection` of `toRdf`/`fromRdf`: `I18nDatatype`, `CompoundLiteral` |
| `Expander`, `Flattener` | The algorithms behind the facade |
| `Iri` | RFC 3986 parsing and relative reference resolution |
| `Loader\ContextLoaderInterface`, `LoadedContext` | How remote contexts and documents are fetched |
| `Loader\InlineContextLoader` | The default: parses inline JSON, refuses every URL, no I/O |
| `Loader\MapContextLoader` | Fixed map URL → decoded document, exact match, no I/O |
| `Loader\PsrContextLoader` | PSR-18 client, URL policy closure, body size limit |
| `Graph\Document`, `Graph`, `Node`, `Value` | Node API (below) |
| `Rdf\Dataset`, `Quad`, `Iri`, `BlankNode`, `Literal`, `NQuads` | RDF model and N-Quads |
| `Rdf\Vocabulary` | IRIs of the RDF/XSD terms (`RDF_TYPE`, `XSD_STRING`, `RDF_LANGSTRING`, ...) |
| `Rdf\Canonicalizer`, `CanonicalForm`, `HashAlgorithm` | RDFC-1.0 (below) |
| `Exception\JsonLdException`, `ErrorCode` | Errors (below) |

### Compaction

`JsonLd::compact($input, $context, $options)` expands the input, then shortens it with the
terms, compact IRIs, `@vocab`, keyword aliases and containers (`@list`, `@set`,
`@language`, `@index`, `@id`, `@type`, `@graph`, `@nest`) of the context, as the W3C
JSON-LD 1.1 API `compact()` does. Scoped contexts, `@reverse`, `@included` and
property-valued indexes are supported.

```php
$compact = JsonLd::compact(
    ['@id' => 'https://example.com/a', 'https://schema.org/name' => 'Alice'],
    ['@vocab' => 'https://schema.org/'],
);
// ['@context' => ['@vocab' => 'https://schema.org/'], '@id' => 'https://example.com/a', 'name' => 'Alice']
```

- `$context` is a decoded context, a map with an `@context` entry, an inline JSON string,
  or a URL that goes through the loader (no implicit I/O); `null` compacts without terms.
- The result starts with `@context` unless the context is empty; several top-level nodes
  become an `@graph` array.
- `ProcessingOptions(compactArrays: false)` keeps single values in arrays;
  `compactToRelative: false` keeps document-relative IRIs absolute instead of making them
  relative to the base IRI.
- `expand(compact(x))` equals `expand(x)` — compaction never changes the data.

### Framing

`JsonLd::frame($input, $frame, $options, $frameOptions)` implements W3C JSON-LD 1.1 Framing
`frame()`: the input is expanded and turned into a node map, the nodes matching the frame
are shaped after it — embedded nodes instead of references — and the result is compacted
with the frame's `@context`.

```php
$framed = JsonLd::frame($document, [
    '@context' => ['@vocab' => 'https://schema.org/'],
    '@type' => 'Library',
    'holds' => ['@type' => 'Book', '@explicit' => true, 'name' => new \stdClass()],
]);
```

- Matching by `@type`, `@id`, properties, the wildcard `{}`, match-none `[]`, value patterns
  (`@value`, `@type`, `@language`), node and list patterns, `@default` (also a default
  `@type`), `@requireAll`; `@graph` in the frame frames named graphs, `@reverse` embeds the
  nodes that refer to the matched one, `@included` is supported. A property takes one pattern.
- An `@id` or `@type` that does not match, or a match-none property the node has, rules the node
  out. A node pattern is tested against the referenced node: `'holds' => ['@type' => 'Book']`
  alone matches only nodes that hold a book.
- Flags per node in the frame (`@embed`: `@always`/`@once`/`@never`, `true`/`false`;
  `@explicit`; `@requireAll`) and `@omitDefault` in the frame of the property it is about; defaults
  in `FrameOptions`. Framing keywords may be aliased in the frame's `@context`. Cycles never
  embed: a node already being embedded becomes a reference.
- **`{}` and `[]` differ in frames.** Inline JSON keeps them apart by itself. A frame given as
  PHP arrays writes the wildcard as `new \stdClass()`; a bare `[]` is the empty array
  (match none) — except for the whole frame and a top-level `@graph`, where `[]` means `{}`.
  The result is PHP arrays, so an empty object in it is `[]`.
- Limits for untrusted input: nodes embed at most `ProcessingOptions::$maxDepth` deep
  (`document nested too deeply`), the output holds at most `FrameOptions::$maxNodes` nodes and
  references, 100 000 by default (`document too large`) — `@always` can repeat shared nodes
  exponentially.
- A frame given as a URL goes through the loader like any document, under the same URL policy;
  its relative `@context` resolves against the frame's URL.
- Without a top-level `@graph` in the frame, all graphs are merged before matching; with it,
  only the default graph is framed.
- `FrameOptions(omitGraph: false)` always returns `@graph`; `pruneBlankNodeIdentifiers`
  (default true) drops blank node identifiers used once; `@null` defaults become `null`.
- Subjects are visited in code-point order of their identifiers, so the output is
  deterministic (the specification's `ordered`; there is no option to turn it off).
- Errors: `invalid frame` (not one object, an `@id`/`@type` that is a blank node or still relative
  after resolving against the base),
  `invalid @embed value` (anything but the three 1.1 values; `@last`/`@link` of 1.0 included).

### Node API

`JsonLd::document()` builds the graphs from the node map — the structure flattening
uses — so every node object of the document is a node of its graph, embedded ones
included, and embedded objects become references:

```php
$article = $graph->node('https://example.com/articles/1');
$author  = $article?->reference('https://schema.org/author');   // embedded, no @id: still reachable
$author?->id();                                                 // "_:b0"
$author?->value('https://schema.org/name');                     // "Alice"

foreach ($node->valueObjects('https://schema.org/name') as $name) {
    $name->value; $name->language; $name->type; $name->direction;
}
```

- Nodes without `@id` get blank node labels `_:b0`, `_:b1`, … in the order the algorithm
  meets them; blank node labels of the input are relabeled the same way. Labels are
  stable for the same input, but they are not the labels the input used. IRIs are kept.
- Nodes come in document order. A bare reference (`{"@id": "…"}` that nothing describes)
  is a node without properties, so `reference()` resolves it.
- `Node`: `id()`, `types()`, `hasType()`, `properties()`, `values()` (scalars),
  `value()`, `valueObjects()` (`Graph\Value` with language, datatype and direction),
  `references()`, `reference()`, `toArray()` (the flattened node object).
- `Graph`: `nodes()`, `node($id)`, `byType($iri)`; `Document`: `defaultGraph()`,
  `graph($name)`, `graphs()`, `Document::fromExpanded($expanded)`.

### RDF Dataset Canonicalization

`Rdf\Canonicalizer` implements [RDFC-1.0](https://www.w3.org/TR/rdf-canon/): two
datasets have the same canonical N-Quads exactly when they are isomorphic.

```php
use Rasuvaeff\JsonLd\Rdf\Canonicalizer;
use Rasuvaeff\JsonLd\Rdf\HashAlgorithm;

$dataset->canonicalNQuads();   // sorted canonical N-Quads, blank nodes _:c14n0, _:c14n1, ...
$dataset->canonicalHash();     // hex SHA-256 of canonicalNQuads()
$dataset->equals($other);      // isomorphism: same canonical N-Quads

$form = (new Canonicalizer(hashAlgorithm: HashAlgorithm::Sha384, workFactor: 4))->canonicalize($dataset);
$form->nquads;                 // canonical N-Quads
$form->issuedIdentifiers;      // ['_:e0' => '_:c14n0', ...] input label => canonical label
$form->hash();                 // digest with the same algorithm
```

**Poison graphs.** Some datasets (cliques of blank nodes) need factorial work. With `n`
blank nodes that share their first-degree hash, Hash N-Degree Quads may run at most
`workFactor × n` times per blank node (default `workFactor` 4), which bounds a run to
`workFactor × n²` calls; past that `Exception\CanonicalizationLimitException` is thrown
(error code `canonicalization limit exceeded`). Legitimate symmetric shapes — a cycle,
a list of equal values — need about `n` runs per blank node. `canonicalNQuads()`,
`canonicalHash()` and `equals()` can throw it too.

**Known limitation of RDFC-1.0 as specified.** Hash Related Blank Node does not include
the graph name of a relation. When two blank nodes differ only in *which graph* their
relations live in (`_:a p _:x` in `<g>` and `_:a p _:y` in the default graph, `_:b` the
other way round), their hashes tie and the specification breaks the tie by input order:
the same dataset in another quad order can get another, equally valid canonical form, and
`equals()` then returns `false`. Blank node labels never matter, and datasets without
named graphs were not affected in any of 180 000 generated orderings.

### Safe mode

The algorithms of JSON-LD leave out what they cannot express: a key without a definition in
the context, a value outside a node, a node or a property whose name is no absolute IRI in
RDF. A signature or a hash then covers less than the document says. With `safe` that is an
error instead:

```php
use Rasuvaeff\JsonLd\Exception\DataLossException;
use Rasuvaeff\JsonLd\JsonLd;
use Rasuvaeff\JsonLd\ProcessingOptions;

try {
    $hash = JsonLd::toRdf($json, new ProcessingOptions(safe: true))->canonicalHash();
} catch (DataLossException $loss) {
    $loss->getMessage(); // data loss: "nmae" does not expand to an IRI at "/author/nmae"
    $loss->pointer;      // "/author/nmae", a JSON Pointer; null when RDF conversion found it
}
```

- Off by default; a document that passes gives the same result with and without it. It applies
  to every operation that takes `ProcessingOptions`; `fromRdf` has its own `safe` argument
  (list nodes and compound literals that say more than `@list` and `@value` can).
- `null` and empty lists say nothing and are not reported. `@index` is not part of RDF, so
  `toRdf` does not report it. Framing selects nodes, and what a frame leaves out is not a loss.
- **Give the document as a JSON string.** PHP arrays do not tell `{}` from `[]` nor
  `{"0": …}` from `[…]`; safe mode refuses such objects in an inline string, but in PHP arrays
  and in documents from a loader the difference is already gone.
  An object key that starts with U+0000 is refused as well.
- What PHP's JSON decoder changes is not seen: the last of duplicate keys wins, an integer
  beyond 64 bits becomes a float. `useNativeTypes` of `fromRdf` rewrites `"01"` to `1`, as asked.

### Errors

Every exception extends `Exception\JsonLdException`; `errorCode()` returns an
`Exception\ErrorCode` and is the contract to branch on. The message is for people: it
equals the error code unless the processor has details to add (a loader failure, a JSON
syntax error).

The list of codes is open: a minor release may add cases to `ErrorCode`, so keep a `default`
arm in a `match` over it.

| Exception | Error codes |
|---|---|
| `InvalidContextException` | W3C context codes: `invalid term definition`, `invalid remote context`, … |
| `InvalidInputException` | W3C document codes (`invalid @id value`, …); `document nested too deeply`, `document too large` |
| `ContextRecursionException` | `context overflow`, `recursive context inclusion` |
| `DocumentLoadingException` | `loading remote context failed`, `loading document failed` |
| `InvalidJsonException` | `loading document failed` (inline JSON that is not JSON or not an object/array) |
| `InvalidNQuadsException` | `invalid N-Quads` |
| `CanonicalizationLimitException` | `canonicalization limit exceeded` |
| `DataLossException` | `data loss` |

Five cases are this processor's own: `document nested too deeply`, `document too large`,
`invalid N-Quads`, `canonicalization limit exceeded`, `data loss`. `recursive context inclusion` is a
JSON-LD 1.0 code the W3C test suite still expects; every other case is a W3C JSON-LD 1.1
API error code.

**Whatever a loader throws** — a `DocumentLoadingException`, a PSR-18 exception, any
`Throwable` — reaches the caller as a `DocumentLoadingException`: `loading remote
context failed` for a context, `loading document failed` for the document itself, with
the loader's exception as `getPrevious()`. One exception, from the W3C algorithm itself:
a scoped context of a term definition that fails to load is reported as
`invalid scoped context` (`InvalidContextException`), with the `DocumentLoadingException`
as its previous one.

## Security

- **No implicit I/O.** The default loader never touches the network or the filesystem:
  a remote `@context` fails with `loading remote context failed` unless you inject a
  `ContextLoaderInterface`. Prefer `MapContextLoader` for the contexts you know.
- `PsrContextLoader` takes an optional URL policy (`Closure(string): bool`) and a body size
  limit (default 1 MiB). Treat documents as untrusted: allow-list hosts, refuse private
  ranges, set timeouts on the PSR-18 client.
- **Untrusted JSON strings.** `ProcessingOptions(maxBytes: …)` caps the length of an inline
  JSON string before it is decoded (`document too large`); `maxDepth` (default 512) caps
  nesting both when the string is decoded and during expansion
  (`document nested too deeply`). Remote context chains stop at 64 (`context overflow`).
- **Signing and hashing.** Turn on `ProcessingOptions(safe: true)`, or a key the context does
  not know is left out of what is signed (see [Safe mode](#safe-mode)).
- **RDFC-1.0** is bounded by the work factor (see above).

## Examples

Runnable scripts (no network) in [examples/](examples/):

| Script | Shows |
|---|---|
| [`expand_article.php`](examples/expand_article.php) | expanding a schema.org Article/VideoObject `@graph` |
| [`context_features.php`](examples/context_features.php) | prefixes, `@vocab`, keyword aliases, `@container` |
| [`loaders.php`](examples/loaders.php) | the default loader refuses URLs; `MapContextLoader`; error codes; input limits |
| [`frame.php`](examples/frame.php) | `frame`: embedding, `@explicit`, `@default`, `Embed::Never`, `omitGraph`, an invalid frame |
| [`flatten_node_api.php`](examples/flatten_node_api.php) | `flatten`, the node API, embedded nodes, language-tagged values |
| [`rdf.php`](examples/rdf.php) | `toRdf`, N-Quads, `fromRdf` round trip |
| [`canonicalize.php`](examples/canonicalize.php) | RDFC-1.0: canonical N-Quads, hashes, issued labels, the poison-graph limit |
| [`safe_mode.php`](examples/safe_mode.php) | `safe`: a misspelled key and a relative IRI refused before hashing |
| [`html_script.php`](examples/html_script.php) | extracting `application/ld+json` blocks from a page |

Examples are expected to execute without fatal errors and stay aligned with the
documented public API.

## AI agent skill

The package ships an agent skill: [`resources/skills/rasuvaeff-json-ld/SKILL.md`](resources/skills/rasuvaeff-json-ld/SKILL.md)
(distributed through `extra.skills`).

## Conformance

- The W3C JSON-LD Framing test suite is vendored under `tests/fixtures/w3c` (`frame/`, from
  w3c/json-ld-framing at the commit named in its `LICENSE.md`): framing passes 72 of the 73
  JSON-LD 1.1 cases; the one skipped case expects language tags lowercased, which this
  processor does not do (allowed by JSON-LD 1.1). The 19 cases of the 1.0 processing mode are
  listed in `W3cFrameTest`.
- The W3C JSON-LD API test suite (expand, compact, flatten, toRdf, fromRdf) is vendored under
  `tests/fixtures/w3c` and run in full, except tests of the 1.0 processing mode and one
  flatten case that needs compaction inside `flatten()`. Compaction passes 234 of 234
  JSON-LD 1.1 cases; the 13 cases of the 1.0 processing mode are listed in `W3cCompactTest`. The test data belongs to the W3C and is used under the
  [W3C Test Suite License and 3-clause BSD License](tests/fixtures/w3c/LICENSE.md)
  (Copyright W3C and the JSON-LD Working Group).
- The W3C RDF Dataset Canonicalization test suite is vendored under
  `tests/fixtures/rdf-canon` and passes in full: 64 evaluation tests (SHA-256 and SHA-384),
  21 issued-identifier map tests and the poison-graph negative test, 86 of 86, none skipped
  ([license](tests/fixtures/rdf-canon/LICENSE.md), Copyright W3C).

## Development

No PHP/Composer on the host — run in Docker via the `composer:2` image:

```bash
docker run --rm -v "$PWD":/app -w /app composer:2 composer install
docker run --rm -v "$PWD":/app -w /app composer:2 composer build
docker run --rm -v "$PWD":/app -w /app composer:2 composer cs:fix
docker run --rm -v "$PWD":/app -w /app composer:2 composer test
docker run --rm -v "$PWD":/app -w /app composer:2 composer release-check
```

Or with Make:

```bash
make install
make build
make cs-fix
make test
make test-coverage
make mutation
make release-check
```

`make test-coverage` and `make mutation` bootstrap `pcov` inside the
`composer:2` container because the base image has no coverage driver.

## License

[BSD-3-Clause](LICENSE.md)
