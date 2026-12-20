<?php

declare(strict_types=1);

namespace Rasuvaeff\JsonLd;

/**
 * When framing embeds a matched node object instead of a reference to it:
 * the `@embed` frame keyword and the `embed` option of JSON-LD 1.1 Framing.
 *
 * @api
 */
enum Embed: string
{
    /** Embed every time the node is referenced (cycles still become references). */
    case Always = '@always';

    /** Embed the first reference only; later ones stay node references. */
    case Once = '@once';

    /** Never embed: every reference stays a node reference. */
    case Never = '@never';
}
