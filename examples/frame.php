<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Rasuvaeff\JsonLd\Embed;
use Rasuvaeff\JsonLd\Exception\JsonLdException;
use Rasuvaeff\JsonLd\FrameOptions;
use Rasuvaeff\JsonLd\Json;
use Rasuvaeff\JsonLd\JsonLd;

// A flat graph: a library, two books, a chapter that cites one of them.
$library = [
    '@context' => ['@vocab' => 'https://schema.org/', 'ex' => 'https://example.com/'],
    '@graph' => [
        ['@id' => 'ex:library', '@type' => 'Library', 'name' => 'City library', 'holds' => [['@id' => 'ex:book1'], ['@id' => 'ex:book2']]],
        ['@id' => 'ex:book1', '@type' => 'Book', 'name' => 'Book one', 'hasPart' => ['@id' => 'ex:chapter']],
        ['@id' => 'ex:book2', '@type' => 'Book', 'name' => 'Book two'],
        ['@id' => 'ex:chapter', '@type' => 'Chapter', 'name' => 'Chapter one', 'citation' => ['@id' => 'ex:book2']],
    ],
];

// Tree shaped after the frame: the library on top, books embedded in it.
$tree = JsonLd::frame($library, [
    '@context' => ['@vocab' => 'https://schema.org/', 'ex' => 'https://example.com/'],
    '@type' => 'Library',
    'holds' => ['@type' => 'Book'],
]);

echo "Library with embedded books:\n", Json::encode($tree), "\n\n";

// @explicit: only the properties the frame names; @default for missing ones.
$books = JsonLd::frame($library, [
    '@context' => ['@vocab' => 'https://schema.org/'],
    '@type' => 'Book',
    '@explicit' => true,
    'name' => new stdClass(), // {} — any value
    'author' => ['@default' => 'unknown'],
]);

echo "Books, explicit, with a default author:\n", Json::encode($books), "\n\n";

// Embed::Never keeps every reference as a reference; omitGraph: false always gives @graph.
$references = JsonLd::frame(
    $library,
    '{"@context": {"@vocab": "https://schema.org/"}, "@type": "Chapter"}',
    frameOptions: new FrameOptions(embed: Embed::Never, omitGraph: false),
);

echo "Chapter, references only, always @graph:\n", Json::encode($references), "\n\n";

try {
    JsonLd::frame($library, ['@embed' => '@sometimes']);
} catch (JsonLdException $exception) {
    echo 'Invalid frame: ', $exception->errorCode()->value, "\n";
}
