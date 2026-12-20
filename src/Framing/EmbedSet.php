<?php

declare(strict_types=1);

namespace Rasuvaeff\JsonLd\Framing;

/**
 * The node objects already embedded while framing one top-level match,
 * per graph: `@once` embeds a node the first time only.
 *
 * @internal
 */
final class EmbedSet
{
    /** @var array<string, true> */
    private array $embedded = [];

    public function has(string $graph, string $id): bool
    {
        return isset($this->embedded[$graph . "\n" . $id]);
    }

    public function add(string $graph, string $id): void
    {
        $this->embedded[$graph . "\n" . $id] = true;
    }
}
