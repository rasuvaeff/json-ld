<?php

declare(strict_types=1);

namespace Rasuvaeff\JsonLd;

/**
 * Options of {@see JsonLd::frame()}, JSON-LD 1.1 Framing section 4.1
 * (`JsonLdOptions` framing members). The frame itself overrides the flags
 * per node with `@embed`, `@explicit`, `@requireAll` and `@omitDefault`.
 *
 * @api
 */
final readonly class FrameOptions
{
    /** Default `@embed` flag. */
    public Embed $embed;

    /**
     * @param Embed|null $embed default `@embed` flag; null means {@see Embed::Once}
     * @param bool $explicit default `@explicit` flag: output only the properties the frame names
     * @param bool $requireAll default `@requireAll` flag: a node matches only when every frame property matches
     * @param bool $omitDefault default `@omitDefault` flag: no `null`/`@default` entries for missing properties
     * @param bool $omitGraph a single top-level node is not wrapped in `@graph`
     * @param bool $pruneBlankNodeIdentifiers blank node identifiers used only once are removed from the output
     */
    public function __construct(
        ?Embed $embed = null,
        public bool $explicit = false,
        public bool $requireAll = false,
        public bool $omitDefault = false,
        public bool $omitGraph = true,
        public bool $pruneBlankNodeIdentifiers = true,
    ) {
        $this->embed = $embed ?? Embed::Once;
    }
}
