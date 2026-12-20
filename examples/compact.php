<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Rasuvaeff\JsonLd\Json;
use Rasuvaeff\JsonLd\JsonLd;
use Rasuvaeff\JsonLd\ProcessingOptions;

$expanded = [
    [
        '@id' => 'https://example.com/people/alice',
        '@type' => ['https://schema.org/Person'],
        'https://schema.org/name' => [['@value' => 'Alice']],
        'https://schema.org/knows' => [['@id' => 'https://example.com/people/bob']],
        'https://schema.org/alternateName' => [
            ['@value' => 'Alicia', '@language' => 'es'],
            ['@value' => 'Алиса', '@language' => 'ru'],
        ],
    ],
];

$context = [
    '@vocab' => 'https://schema.org/',
    'knows' => ['@type' => '@id'],
    'alternateName' => ['@container' => '@language'],
];

$compacted = JsonLd::compact($expanded, $context, new ProcessingOptions(base: 'https://example.com/people/'));

echo "Compacted (relative to the base IRI):\n", Json::encode($compacted), "\n\n";

$arrays = JsonLd::compact($expanded, $context, new ProcessingOptions(compactArrays: false));

echo "compactArrays: false:\n", Json::encode($arrays), "\n\n";

$same = JsonLd::expand($compacted, new ProcessingOptions(base: 'https://example.com/people/')) == JsonLd::expand($expanded);

echo 'expand(compact(x)) equals expand(x): ', $same ? 'yes' : 'no', "\n";
