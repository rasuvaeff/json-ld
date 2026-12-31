<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Rasuvaeff\JsonLd\Exception\DataLossException;
use Rasuvaeff\JsonLd\JsonLd;
use Rasuvaeff\JsonLd\ProcessingOptions;

$documents = [
    'complete' => '{"@context": {"name": "https://schema.org/name"}, "@id": "https://example.com/a", "name": "A"}',
    'misspelled key' => '{"@context": {"name": "https://schema.org/name"}, "@id": "https://example.com/a", "name": "A", "nmae": "B"}',
    'relative IRI' => '{"@context": {"name": "https://schema.org/name"}, "@id": "a", "name": "A"}',
];

foreach ($documents as $title => $json) {
    echo $title, "\n";
    echo '  default: ', count(JsonLd::toRdf($json)->quads), " quads\n";

    try {
        $outcome = JsonLd::toRdf($json, new ProcessingOptions(safe: true))->canonicalHash();
    } catch (DataLossException $loss) {
        $outcome = $loss->getMessage();
    }

    echo '  safe:    ', $outcome, "\n";
}
