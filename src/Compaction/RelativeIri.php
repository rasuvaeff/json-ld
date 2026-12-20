<?php

declare(strict_types=1);

namespace Rasuvaeff\JsonLd\Compaction;

use Rasuvaeff\JsonLd\Context\Syntax;

/**
 * Turns an absolute IRI into a reference relative to a base IRI, the
 * inverse of RFC 3986 section 5.2 resolution.
 *
 * @internal
 */
final class RelativeIri
{
    private const string PATTERN = '~^(?:([^:/?#]+):)?(?://([^/?#]*))?([^?#]*)(?:\?([^#]*))?(?:#(.*))?\z~s';

    public static function of(string $iri, string $base): string
    {
        if (preg_match(self::PATTERN, $base, $b) !== 1 || preg_match(self::PATTERN, $iri, $i) !== 1) {
            return $iri;
        }

        if ($b[1] === '' || $i[1] !== $b[1] || $i[2] !== $b[2]) {
            return $iri;
        }

        $hasQuery = str_contains($iri, '?');
        $hasFragment = str_contains($iri, '#');
        $iriPath = $i[3];
        $basePath = $b[3];

        if ($iriPath === $basePath) {
            if ($hasQuery) {
                return '?' . ($i[4] ?? '') . ($hasFragment ? '#' . ($i[5] ?? '') : '');
            }

            if ($hasFragment) {
                return '#' . ($i[5] ?? '');
            }
        }

        $baseSegments = explode('/', $basePath);
        array_pop($baseSegments);
        $iriSegments = explode('/', $iriPath);
        $last = array_pop($iriSegments);

        while ($baseSegments !== [] && $iriSegments !== [] && $baseSegments[0] === $iriSegments[0]) {
            array_shift($baseSegments);
            array_shift($iriSegments);
        }

        $relative = str_repeat('../', count($baseSegments)) . implode('', array_map(
            static fn(string $segment): string => $segment . '/',
            $iriSegments,
        )) . $last;

        if ($hasQuery) {
            $relative .= '?' . ($i[4] ?? '');
        }

        if ($hasFragment) {
            $relative .= '#' . ($i[5] ?? '');
        }

        if ($relative === '') {
            return './';
        }

        if (str_contains(explode('/', $relative)[0], ':') || Syntax::looksLikeKeyword($relative)) {
            return './' . $relative;
        }

        return $relative;
    }
}
