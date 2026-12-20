<?php

declare(strict_types=1);

namespace Rasuvaeff\JsonLd;

use InvalidArgumentException;

/**
 * Options of {@see JsonLd::frame()}, JSON-LD 1.1 Framing section 4.1
 * (`JsonLdOptions` framing members). The frame itself overrides the flags:
 * `@embed`, `@explicit` and `@requireAll` per node, `@omitDefault` in the
 * frame of the property it is about.
 *
 * @api
 */
final readonly class FrameOptions
{
    public const int DEFAULT_MAX_NODES = 100_000;

    /** Default `@embed` flag. */
    public Embed $embed;

    /**
     * @param Embed|null $embed default `@embed` flag; null means {@see Embed::Once}
     * @param bool $explicit default `@explicit` flag: output only the properties the frame names
     * @param bool $requireAll default `@requireAll` flag: a node matches only when every frame property matches
     * @param bool $omitDefault default `@omitDefault` flag: no `null`/`@default` entries for missing properties
     * @param bool $omitGraph a single top-level node is not wrapped in `@graph`
     * @param bool $pruneBlankNodeIdentifiers blank node identifiers used only once are removed from the output
     * @param int $maxNodes most node objects and references the framed output may hold: embedding repeats shared nodes,
     *                      with {@see Embed::Always} exponentially in the worst case
     *
     * @throws InvalidArgumentException when the limit is not positive
     */
    public function __construct(
        ?Embed $embed = null,
        public bool $explicit = false,
        public bool $requireAll = false,
        public bool $omitDefault = false,
        public bool $omitGraph = true,
        public bool $pruneBlankNodeIdentifiers = true,
        public int $maxNodes = self::DEFAULT_MAX_NODES,
    ) {
        if ($maxNodes < 1) {
            throw new InvalidArgumentException(sprintf('Maximum number of nodes must be positive, %d given', $maxNodes));
        }

        $this->embed = $embed ?? Embed::Once;
    }
}
